<?php

namespace Tests\Feature;

use App\Http\Middleware\LogActivity;
use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class AdminLoginRecaptchaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(LogActivity::class);
        config(['services.recaptcha.site_key' => 'test-site-key', 'services.recaptcha.secret_key' => 'test-secret']);
        Http::preventStrayRequests();
    }

    public function test_login_page_shows_recaptcha(): void
    {
        $this->get(route('admin.login'))->assertOk()
            ->assertSee('class="g-recaptcha" data-sitekey="test-site-key"', false);
    }

    public function test_login_logo_changes_only_during_december(): void
    {
        foreach ([
            ['2026-11-30 23:59:59', 'admin-wordmark.svg'],
            ['2026-12-01 00:00:00', 'main-logo.png'],
            ['2026-12-31 23:59:59', 'main-logo.png'],
            ['2027-01-01 00:00:00', 'admin-wordmark.svg'],
        ] as [$date, $logo]) {
            $this->travelTo(\Illuminate\Support\Carbon::parse($date, config('app.timezone')));
            $logoPath = 'images/logo/'.$logo;
            $logoUrl = asset($logoPath).'?v='.filemtime(public_path($logoPath));
            $this->get(route('admin.login'))->assertOk()
                ->assertSee('src="'.$logoUrl.'"', false);
            $this->get(route('admin.reset'))->assertOk()
                ->assertSee('src="'.$logoUrl.'"', false)
                ->assertSee('action="'.route('admin.reset.post').'"', false);
        }
        $this->travelBack();
    }

    public function test_missing_or_rejected_challenge_cannot_authenticate_or_lock_the_account(): void
    {
        Http::fake(['www.google.com/recaptcha/api/siteverify' => Http::response(['success' => false])]);
        $admin = Admin::firstOrFail();
        $admin->update(['status' => 'active', 'password' => Hash::make('test-password')]);
        $credentials = ['email' => $admin->email, 'password' => 'test-password'];

        $this->post(route('admin.login.post'), $credentials)->assertSessionHasErrors('g-recaptcha-response');
        $this->post(route('admin.login.post'), $credentials + ['g-recaptcha-response' => 'invalid-token'])
            ->assertSessionHasErrors('captcha');
        $this->assertGuest('admin');
        $this->assertSame(0, RateLimiter::attempts('admin-auth:login:account:'.hash('sha256', strtolower($admin->email))));
    }

    public function test_verified_challenge_allows_normal_login(): void
    {
        Http::fake(['www.google.com/recaptcha/api/siteverify' => Http::response(['success' => true])]);
        $admin = Admin::firstOrFail();
        $admin->update(['status' => 'active', 'password' => Hash::make('test-password')]);

        $this->post(route('admin.login.post'), [
            'email' => $admin->email, 'password' => 'test-password', 'g-recaptcha-response' => 'test-token',
        ])->assertRedirect('/admin/dashboard');
        $this->assertAuthenticatedAs($admin, 'admin');
        Http::assertSent(fn ($request) => $request->url() === 'https://www.google.com/recaptcha/api/siteverify'
            && $request['response'] === 'test-token');
    }

    public function test_missing_configuration_and_provider_errors_fail_closed(): void
    {
        Http::fake(['www.google.com/recaptcha/api/siteverify' => Http::response([], 500)]);
        $payload = ['email' => 'test@example.test', 'password' => 'password', 'g-recaptcha-response' => 'test-token'];

        config(['services.recaptcha.secret_key' => '']);
        $this->post(route('admin.login.post'), $payload)->assertStatus(503);
        Http::assertNothingSent();

        config(['services.recaptcha.secret_key' => 'test-secret']);
        $this->post(route('admin.login.post'), $payload)->assertStatus(503);
        $this->assertGuest('admin');
    }

    public function test_password_reset_request_requires_a_verified_challenge(): void
    {
        Http::fake(['www.google.com/recaptcha/api/siteverify' => Http::sequence()
            ->push(['success' => false])
            ->push(['success' => true])]);
        $payload = ['email' => 'not-an-email'];

        $this->get(route('admin.reset'))->assertOk()
            ->assertSee('class="g-recaptcha" data-sitekey="test-site-key"', false);
        $this->post(route('admin.reset.post'), $payload)->assertSessionHasErrors('g-recaptcha-response');
        $this->post(route('admin.reset.post'), $payload + ['g-recaptcha-response' => 'invalid-token'])
            ->assertSessionHasErrors('captcha');
        $this->post(route('admin.reset.post'), $payload + ['g-recaptcha-response' => 'valid-token'])
            ->assertSessionHasErrors('email');
        Http::assertSentCount(2);
        $this->assertDatabaseCount('password_reset_tokens', 0);
    }
}
