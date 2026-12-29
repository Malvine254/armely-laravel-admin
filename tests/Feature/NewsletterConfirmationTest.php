<?php

namespace Tests\Feature;

use App\Http\Middleware\LogActivity;
use App\Services\AzureMailService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class NewsletterConfirmationTest extends TestCase
{
    private object $mailer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareSecurityEventSchema();
        $this->withoutMiddleware(LogActivity::class);
        config([
            'mail.from.address' => 'sender@example.com',
            'app.url' => 'https://corporate.example.com',
            'services.azure_mail.verify_dns' => false,
            'newsletter.source_per_minute' => 10,
            'newsletter.email_per_hour' => 3,
            'newsletter.confirmation_minutes' => 60,
            'security.public_forms.source_per_minute' => 100,
            'security.public_forms.recipient_per_hour' => 100,
        ]);
        foreach ([
            '2026_12_29_000001_create_security_domain_policies.php',
            '2026_06_03_000005_create_newsletter_subscribers_table.php',
            '2026_06_29_000001_create_newsletter_notification_unsubscribes_table.php',
            '2026_12_28_000004_create_newsletter_subscription_confirmations_table.php',
        ] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }

        $this->mailer = new class extends AzureMailService {
            public array $sent = [];
            public bool $succeed = true;

            public function __construct() {}

            public function sendEmail(string $fromEmail, string $toEmail, string $subject, string $htmlBody, bool $saveToSent = true, bool $validateRecipient = true, array $internetMessageHeaders = []): bool
            {
                $this->sent[] = compact('toEmail', 'subject', 'htmlBody');
                return $this->succeed;
            }
        };
        $this->app->instance(AzureMailService::class, $this->mailer);
    }

    public function test_new_subscriptions_require_explicit_confirmation_and_cannot_be_replayed(): void
    {
        $this->withHeader('Host', 'untrusted.example.com')
            ->postJson(route('newsletter.subscribe'), ['email' => 'NewUser@example.com', 'name' => 'New User'])
            ->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseCount('newsletter_subscribers', 0);
        $token = $this->confirmationToken();
        $this->assertStringContainsString('https://corporate.example.com/newsletter/confirm#', $this->mailer->sent[0]['htmlBody']);
        $this->assertStringNotContainsString('untrusted.example.com', $this->mailer->sent[0]['htmlBody']);
        $pending = DB::table('newsletter_subscription_confirmations')->first();
        $this->assertNotSame($token, $pending->token_hash);
        $this->assertSame(hash('sha256', $token), $pending->token_hash);

        $this->get(route('newsletter.confirm'))->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('action="/newsletter/confirm"', false);
        $this->assertDatabaseCount('newsletter_subscribers', 0);
        $this->post(route('newsletter.confirm.submit'), ['token' => $token])
            ->assertRedirect(route('newsletter.confirm'))->assertSessionHas('status');
        $this->assertDatabaseHas('newsletter_subscribers', ['email' => 'newuser@example.com', 'status' => 'active']);
        $this->assertDatabaseCount('newsletter_subscription_confirmations', 0);
        $this->post(route('newsletter.confirm.submit'), ['token' => $token])->assertSessionHasErrors('token');
        $this->assertDatabaseCount('newsletter_subscribers', 1);
    }

    public function test_existing_preferences_are_unchanged_until_a_valid_confirmation(): void
    {
        DB::table('newsletter_subscribers')->insert([
            ['email' => 'active@example.com', 'name' => 'Original', 'status' => 'active', 'unsubscribe_token' => 'active-token'],
            ['email' => 'unsubscribed@example.com', 'name' => 'Previous', 'status' => 'unsubscribed', 'unsubscribe_token' => 'old-token'],
        ]);
        DB::table('newsletter_notification_unsubscribes')->insert([
            'email' => 'unsubscribed@example.com', 'source' => 'newsletter', 'unsubscribed_at' => now(),
        ]);

        $this->postJson(route('newsletter.subscribe'), ['email' => 'active@example.com', 'name' => 'Changed'])->assertOk();
        $this->assertCount(0, $this->mailer->sent);
        $this->assertDatabaseHas('newsletter_subscribers', ['email' => 'active@example.com', 'name' => 'Original', 'status' => 'active']);

        $this->postJson(route('newsletter.subscribe'), ['email' => 'unsubscribed@example.com', 'name' => 'Returning'])->assertOk();
        $token = $this->confirmationToken();
        $this->assertDatabaseHas('newsletter_subscribers', ['email' => 'unsubscribed@example.com', 'status' => 'unsubscribed']);
        $this->assertDatabaseHas('newsletter_notification_unsubscribes', ['email' => 'unsubscribed@example.com']);
        $this->post(route('newsletter.confirm.submit'), ['token' => $token])->assertSessionHas('status');
        $this->assertDatabaseHas('newsletter_subscribers', ['email' => 'unsubscribed@example.com', 'name' => 'Returning', 'status' => 'active']);
        $this->assertDatabaseMissing('newsletter_notification_unsubscribes', ['email' => 'unsubscribed@example.com']);
    }

    public function test_resends_do_not_invalidate_unexpired_tokens_and_confirmation_consumes_them(): void
    {
        $this->postJson(route('newsletter.subscribe'), ['email' => 'person@example.com'])->assertOk();
        $old = $this->confirmationToken();
        $this->postJson(route('newsletter.subscribe'), ['email' => 'person@example.com'])->assertOk();
        $current = $this->confirmationToken();
        $this->assertNotSame($old, $current);
        $this->post(route('newsletter.confirm.submit'), ['token' => $old])->assertSessionHas('status');
        $this->post(route('newsletter.confirm.submit'), ['token' => $current])->assertSessionHasErrors('token');
        $this->assertDatabaseCount('newsletter_subscribers', 1);
        $this->assertDatabaseCount('newsletter_subscription_confirmations', 0);
    }

    public function test_expired_and_invalid_tokens_cannot_subscribe(): void
    {
        $this->postJson(route('newsletter.subscribe'), ['email' => 'person@example.com'])->assertOk();
        $current = $this->confirmationToken();
        $this->post(route('newsletter.confirm.submit'), ['token' => 'invalid'])->assertSessionHasErrors('token');
        DB::table('newsletter_subscription_confirmations')->update(['expires_at' => now()->subSecond()]);
        $this->post(route('newsletter.confirm.submit'), ['token' => $current])->assertSessionHasErrors('token');
        $this->assertDatabaseCount('newsletter_subscribers', 0);
    }

    public function test_honeypot_rate_limits_and_mail_failure_do_not_activate_subscriptions(): void
    {
        config(['newsletter.source_per_minute' => 20, 'newsletter.email_per_hour' => 2]);
        $this->postJson(route('newsletter.subscribe'), ['email' => 'bot@example.com', 'website' => 'spam'])->assertUnprocessable();
        $this->assertCount(0, $this->mailer->sent);
        $this->postJson(route('newsletter.subscribe'), ['email' => 'target@example.com'])->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])
            ->postJson(route('newsletter.subscribe'), ['email' => 'target@example.com'])->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8::10'])
            ->postJson(route('newsletter.subscribe'), ['email' => 'target@example.com'])->assertTooManyRequests();

        $this->mailer->succeed = false;
        $this->postJson(route('newsletter.subscribe'), ['email' => 'different@example.com'])->assertStatus(503);
        $this->assertDatabaseCount('newsletter_subscribers', 0);
    }

    public function test_unsubscribe_links_require_post_and_revoke_pending_confirmation(): void
    {
        Log::spy();
        DB::table('newsletter_subscribers')->insert([
            'email' => 'user@example.com', 'status' => 'active', 'unsubscribe_token' => 'unsubscribe-token',
        ]);
        DB::table('newsletter_subscription_confirmations')->insert([
            'email' => 'user@example.com', 'token_hash' => hash('sha256', str_repeat('a', 64)),
            'expires_at' => now()->addHour(),
        ]);
        $url = route('newsletter.unsubscribe', ['token' => 'unsubscribe-token']);
        $this->get($url)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('action="/newsletter/unsubscribe/unsubscribe-token"', false);
        $this->assertDatabaseHas('newsletter_subscribers', ['email' => 'user@example.com', 'status' => 'active']);
        $this->assertDatabaseCount('newsletter_subscription_confirmations', 1);
        $this->post($url, ['List-Unsubscribe' => 'One-Click'])->assertRedirect();
        $this->assertDatabaseHas('newsletter_subscribers', ['email' => 'user@example.com', 'status' => 'unsubscribed']);
        $this->assertDatabaseHas('newsletter_notification_unsubscribes', ['email' => 'user@example.com']);
        $this->assertDatabaseCount('newsletter_subscription_confirmations', 0);
        $this->post(route('newsletter.confirm.submit'), ['token' => str_repeat('a', 64)])->assertSessionHasErrors('token');
        Log::shouldHaveReceived('notice')->with('Newsletter unsubscribe processed.', [
            'event' => 'newsletter.unsubscribe', 'ip' => '127.0.0.1', 'outcome' => 'success',
        ])->once();
    }

    public function test_signed_admin_unsubscribe_requires_post(): void
    {
        $url = URL::signedRoute('newsletter.admin.unsubscribe', ['email' => 'admin@example.com']);
        $this->get($url)->assertOk();
        $this->assertDatabaseCount('newsletter_notification_unsubscribes', 0);
        $this->post($url)->assertRedirect();
        $this->assertDatabaseHas('newsletter_notification_unsubscribes', ['email' => 'admin@example.com']);
        $this->post(route('newsletter.admin.unsubscribe'))->assertForbidden();
        $disposable = URL::signedRoute('newsletter.admin.unsubscribe', ['email' => 'user@mailinator.com']);
        $this->post($disposable)->assertRedirect();
        $this->assertDatabaseHas('newsletter_notification_unsubscribes', ['email' => 'user@mailinator.com']);
    }

    public function test_source_limit_applies_across_different_recipients(): void
    {
        config(['newsletter.source_per_minute' => 2]);
        Log::spy();
        $this->postJson(route('newsletter.subscribe'), ['email' => 'first@example.com'])->assertOk();
        $this->postJson(route('newsletter.subscribe'), ['email' => 'second@example.com'])->assertOk();
        $this->postJson(route('newsletter.subscribe'), ['email' => 'third@example.com'])->assertTooManyRequests();
        $this->assertCount(2, $this->mailer->sent);
        Log::shouldHaveReceived('notice')->with(
            'Newsletter signup rate limited.',
            ['event' => 'newsletter.rate_limited', 'ip' => '127.0.0.1']
        )->once();
    }

    public function test_pruning_removes_only_expired_confirmations(): void
    {
        DB::table('newsletter_subscription_confirmations')->insert([
            ['email' => 'expired@example.com', 'token_hash' => hash('sha256', 'expired'), 'expires_at' => now()->subSecond()],
            ['email' => 'valid@example.com', 'token_hash' => hash('sha256', 'valid'), 'expires_at' => now()->addHour()],
        ]);
        $this->artisan('newsletter:prune-confirmations')
            ->expectsOutput('Removed 1 expired newsletter confirmations.')->assertSuccessful();
        $this->assertDatabaseMissing('newsletter_subscription_confirmations', ['email' => 'expired@example.com']);
        $this->assertDatabaseHas('newsletter_subscription_confirmations', ['email' => 'valid@example.com']);
    }

    public function test_csrf_is_required_except_for_token_authorized_one_click_unsubscribe(): void
    {
        DB::table('newsletter_subscribers')->insert([
            'email' => 'user@example.com', 'status' => 'active', 'unsubscribe_token' => 'unsubscribe-token',
        ]);
        $environment = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            $this->postJson(route('newsletter.subscribe'), ['email' => 'new@example.com'])->assertStatus(419);
            $this->post(route('newsletter.confirm.submit'), ['token' => str_repeat('a', 64)])->assertStatus(419);
            $this->post(route('newsletter.unsubscribe', ['token' => 'unsubscribe-token']))
                ->assertRedirect();
            $this->assertDatabaseHas('newsletter_subscribers', ['email' => 'user@example.com', 'status' => 'unsubscribed']);
            $this->assertCount(0, $this->mailer->sent);
        } finally {
            $this->app['env'] = $environment;
        }
    }

    public function test_insecure_production_confirmation_url_is_rejected(): void
    {
        config(['app.env' => 'production', 'app.url' => 'http://corporate.example.com']);
        $this->postJson(route('newsletter.subscribe'), ['email' => 'new@example.com'])->assertStatus(503);
        $this->assertDatabaseCount('newsletter_subscription_confirmations', 0);
        $this->assertCount(0, $this->mailer->sent);
    }

    private function confirmationToken(): string
    {
        $message = end($this->mailer->sent);
        $this->assertSame(1, preg_match('/#([a-f0-9]{64})/', $message['htmlBody'], $matches));

        return $matches[1];
    }
}
