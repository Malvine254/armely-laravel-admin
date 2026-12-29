<?php

namespace Tests\Feature;

use App\Http\Middleware\KickOffDuePriceSync;
use App\Models\User;
use App\Services\AzureGraphMailService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LoginRecaptchaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(KickOffDuePriceSync::class);
        config([
            'services.recaptcha.site_key' => 'test-site-key',
            'services.recaptcha.secret_key' => 'test-secret',
            'services.recaptcha.bypass' => true,
        ]);
        Http::preventStrayRequests();

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('domain')->nullable();
            $table->string('status');
            $table->timestamps();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->foreignId('company_id')->nullable();
            $table->string('role');
            $table->string('status');
            $table->timestamp('email_verified_at')->nullable();
            $table->boolean('force_password_change')->default(false);
            $table->timestamp('temp_password_expires_at')->nullable();
            $table->string('profile_picture')->nullable();
            $table->timestamps();
        });
        $migration = require database_path('migrations/2026_12_28_000001_create_company_membership_requests_table.php');
        $migration->up();
        $migration = require database_path('migrations/2026_12_28_000003_create_security_events_table.php');
        $migration->up();
        $migration = require database_path('migrations/2026_12_28_000004_add_security_event_subject_fields.php');
        $migration->up();
        $migration = require database_path('migrations/2026_12_28_000006_create_security_domain_policies.php');
        $migration->up();
        $migration = require database_path('migrations/2026_12_28_000009_add_disposable_domain_feed_support.php');
        $migration->up();
        $migration = require database_path('migrations/2026_12_28_000007_create_security_ip_restrictions.php');
        $migration->up();
        Schema::create('addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id');
            $table->boolean('is_active');
            $table->boolean('is_default');
            $table->string('type');
        });
        Schema::create('personal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->morphs('tokenable');
            $table->string('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
        Schema::create('email_activation_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->string('type');
            $table->string('action');
            $table->text('description');
            $table->json('metadata')->nullable();
            $table->timestamps();
        });
        DB::table('companies')->insert(['id' => 1, 'name' => 'Test Company', 'domain' => 'example.test', 'status' => 'approved']);
        User::create([
            'name' => 'Test User', 'email' => 'test@example.test', 'password' => 'test-password',
            'company_id' => 1, 'role' => 'buyer', 'status' => 'active', 'email_verified_at' => now(),
        ]);
    }

    public function test_missing_or_invalid_challenge_cannot_issue_a_token_even_when_bypass_is_enabled(): void
    {
        Http::fake(['www.google.com/recaptcha/api/siteverify' => Http::response(['success' => false])]);
        $payload = ['email' => 'test@example.test', 'password' => 'test-password'];

        $this->postJson('/api/v1/auth/login', $payload)->assertUnprocessable()
            ->assertJsonValidationErrors('g-recaptcha-response');
        $this->postJson('/api/v1/auth/login', $payload + ['g-recaptcha-response' => 'invalid-token'])
            ->assertUnprocessable();
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_verified_challenge_allows_login(): void
    {
        Http::fake(['www.google.com/recaptcha/api/siteverify' => Http::sequence()
            ->push(['success' => true])
            ->push(['success' => false, 'error-codes' => ['timeout-or-duplicate']])]);
        $payload = [
            'email' => 'test@example.test', 'password' => 'test-password', 'g-recaptcha-response' => 'test-token',
        ];
        $this->postJson('/api/v1/auth/login', $payload)
            ->assertOk()->assertJsonPath('success', true)->assertJsonStructure(['data' => ['token']]);
        $this->postJson('/api/v1/auth/login', $payload)->assertUnprocessable();
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_security_history_records_authentication_without_secrets_and_requires_super_admin(): void
    {
        Http::fake(['www.google.com/recaptcha/api/siteverify' => Http::response(['success' => true])]);
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8::123'])
            ->withHeader('User-Agent', 'Chrome/123 secret-user-agent-data')
            ->withHeader('X-Forwarded-For', '203.0.113.8');
        $payload = ['email' => 'test@example.test', 'password' => 'incorrect-password', 'g-recaptcha-response' => 'secret-captcha-token'];
        $this->postJson('/api/v1/auth/login', $payload)->assertUnprocessable();
        $payload['password'] = 'test-password';
        $this->postJson('/api/v1/auth/login', $payload)->assertOk();

        $events = DB::table('security_events')->orderBy('id')->get();
        $this->assertSame(['authentication.failed', 'authentication.succeeded'], $events->pluck('event_type')->all());
        $this->assertSame('2001:db8::123', $events[0]->source_ip);
        $this->assertSame('Chrome', $events[0]->browser);
        $this->assertNull($events[0]->actor_id);
        $this->assertSame((int) User::where('email', 'test@example.test')->value('id'), (int) $events[1]->actor_id);
        $encoded = json_encode($events, JSON_THROW_ON_ERROR);
        foreach (['incorrect-password', 'test-password', 'secret-captcha-token', 'secret-user-agent-data', 'test@example.test'] as $secret) {
            $this->assertStringNotContainsString($secret, $encoded);
        }

        $this->postJson('/api/v1/admin/security/events/search')->assertUnauthorized();
        $user = User::where('email', 'test@example.test')->firstOrFail();
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/admin/security/events/search')->assertForbidden();
        $user->update(['role' => 'admin']);
        $this->actingAs($user->fresh(), 'sanctum')->postJson('/api/v1/admin/security/events/search')->assertForbidden();
        $user->update(['role' => 'super_admin']);
        $this->actingAs($user->fresh(), 'sanctum')
            ->postJson('/api/v1/admin/security/events/search', ['event_type' => 'authentication.failed', 'email' => 'test@example.test'])
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.event_type', 'authentication.failed')
            ->assertJsonMissingPath('data.0.account_hash');
        $this->assertDatabaseHas('security_events', ['event_type' => 'security.history_viewed', 'actor_id' => $user->id]);
        $this->deleteJson('/api/v1/admin/security/events/1')->assertNotFound();
    }

    public function test_security_overview_requires_super_admin_and_summarizes_recorded_events(): void
    {
        $user = User::where('email', 'test@example.test')->firstOrFail();
        $this->getJson('/api/v1/admin/security/overview')->assertUnauthorized();
        $this->actingAs($user, 'sanctum')->getJson('/api/v1/admin/security/overview')->assertForbidden();
        $user->update(['role' => 'admin']);
        $this->actingAs($user->fresh(), 'sanctum')->getJson('/api/v1/admin/security/overview')->assertForbidden();
        $user->update(['role' => 'super_admin']);
        DB::table('company_membership_requests')->insert([
            'user_id' => $user->id, 'company_name' => 'Example', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $recorder = app(\App\Services\SecurityEventRecorder::class);
        $eventRequest = \Illuminate\Http\Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '2001:db8::1']);
        $recorder->record($eventRequest, 'authentication.failed', null, 'test@example.test');
        $recorder->record($eventRequest, 'throttle.login');
        $recorder->record($eventRequest, 'registration.attempted');
        $recorder->record($eventRequest, 'authentication.succeeded', $user->id);
        DB::table('security_events')->where('event_type', 'authentication.succeeded')->update(['created_at' => now()->subHours(25)]);
        $recorder->record($eventRequest, 'authentication.failed');
        DB::table('security_events')->where('id', DB::table('security_events')->max('id'))->update(['application' => 'corporate']);

        $response = $this->actingAs($user->fresh(), 'sanctum')->getJson('/api/v1/admin/security/overview');
        $response->assertOk()
            ->assertJsonPath('pending_membership_requests', 1)
            ->assertJsonCount(1, 'sources')
            ->assertJsonPath('sources.0.source_ip', '2001:db8::1')
            ->assertJsonPath('sources.0.total', 2);
        $this->assertSame(1, $response->json('counts')['authentication.failed']);
        $this->assertSame(0, $response->json('counts')['authentication.succeeded']);
        $this->assertSame(1, $response->json('counts')['registration.attempted']);
        $this->assertStringNotContainsString('test@example.test', $response->getContent());
        $this->assertDatabaseHas('security_events', ['event_type' => 'security.overview_viewed', 'actor_id' => $user->id]);
    }

    public function test_only_super_admin_can_list_and_revoke_store_api_tokens_with_audit_evidence(): void
    {
        $buyer = User::where('email', 'test@example.test')->firstOrFail();
        $secret = $buyer->createToken('test-device')->plainTextToken;
        $tokenId = (int) explode('|', $secret, 2)[0];
        $expired = $buyer->createToken('expired-device')->accessToken;
        $expired->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->postJson('/api/v1/admin/security/sessions/search')->assertUnauthorized();
        $this->actingAs($buyer, 'sanctum')->postJson('/api/v1/admin/security/sessions/search')->assertForbidden();
        $this->deleteJson('/api/v1/admin/security/sessions/'.$tokenId)->assertForbidden();
        $buyer->update(['role' => 'admin']);
        $this->actingAs($buyer->fresh(), 'sanctum')->postJson('/api/v1/admin/security/sessions/search')->assertForbidden();
        $this->deleteJson('/api/v1/admin/security/sessions/'.$tokenId)->assertForbidden();
        $buyer->update(['role' => 'super_admin']);
        $this->actingAs($buyer->fresh(), 'sanctum');

        $response = $this->postJson('/api/v1/admin/security/sessions/search', ['email' => 'test@example.test']);
        $response->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $tokenId)->assertJsonMissingPath('data.0.token');
        $this->assertStringNotContainsString($secret, $response->getContent());
        $this->assertDatabaseHas('security_events', ['event_type' => 'security.sessions_viewed', 'actor_id' => $buyer->id]);
        config(['sanctum.expiration' => 0]);
        $this->postJson('/api/v1/admin/security/sessions/search')->assertOk()->assertJsonCount(1, 'data');
        DB::table('personal_access_tokens')->where('id', $tokenId)->update(['created_at' => now()->subMinutes(5)]);
        config(['sanctum.expiration' => 1]);
        $this->postJson('/api/v1/admin/security/sessions/search')->assertOk()->assertJsonCount(0, 'data');
        config(['sanctum.expiration' => null]);
        $this->deleteJson('/api/v1/admin/security/sessions/'.$tokenId)->assertOk();
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $tokenId]);
        $this->assertDatabaseHas('security_events', [
            'event_type' => 'security.session_revoked', 'actor_id' => $buyer->id,
            'subject_id' => $buyer->id, 'session_id' => $tokenId,
        ]);
        $this->deleteJson('/api/v1/admin/security/sessions/'.$tokenId)->assertNotFound();
    }

    public function test_security_incident_lifecycle_requires_super_admin_and_preserves_history(): void
    {
        $migration = require database_path('migrations/2026_12_28_000005_create_security_incidents_tables.php');
        $migration->up();
        $user = User::where('email', 'test@example.test')->firstOrFail();
        $recorder = app(\App\Services\SecurityEventRecorder::class);
        $recorder->record(\Illuminate\Http\Request::create('/'), 'authentication.failed', null, 'test@example.test');
        $eventId = DB::table('security_events')->value('id');
        $payload = ['event_id' => $eventId, 'note' => 'Review repeated failures'];
        $this->postJson('/api/v1/admin/security/incidents', $payload)->assertUnauthorized();
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/admin/security/incidents', $payload)->assertForbidden();
        $user->update(['role' => 'admin']);
        $this->actingAs($user->fresh(), 'sanctum')->getJson('/api/v1/admin/security/incidents')->assertForbidden();
        $this->postJson('/api/v1/admin/security/incidents', $payload)->assertForbidden();
        $user->update(['role' => 'super_admin']);
        $this->actingAs($user->fresh(), 'sanctum');
        $this->postJson('/api/v1/admin/security/incidents', ['event_id' => $eventId, 'note' => ''])->assertUnprocessable();
        $this->postJson('/api/v1/admin/security/incidents', ['event_id' => 99999, 'note' => 'Review missing event'])->assertNotFound();
        $id = $this->postJson('/api/v1/admin/security/incidents', $payload)->assertCreated()->json('id');
        $this->postJson('/api/v1/admin/security/incidents', $payload)->assertStatus(409);
        $this->postJson("/api/v1/admin/security/incidents/{$id}/entries", ['status' => 'invalid', 'note' => 'Review'])->assertUnprocessable();
        $this->postJson("/api/v1/admin/security/incidents/{$id}/entries", ['status' => 'open', 'note' => 'Assign', 'assigned_to' => 99999])->assertUnprocessable();
        $this->postJson("/api/v1/admin/security/incidents/{$id}/entries", ['status' => 'investigating', 'note' => 'Checking evidence', 'assigned_to' => null])->assertOk();
        $this->postJson("/api/v1/admin/security/incidents/{$id}/entries", ['status' => 'resolved', 'note' => 'Review completed'])->assertOk();
        $this->getJson('/api/v1/admin/security/incidents?status=resolved')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.event_id', $eventId)->assertJsonPath('data.0.assigned_to', null);
        $this->getJson('/api/v1/admin/security/incidents?status=open')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/admin/security/incidents/{$id}/entries")->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.note', 'Review completed')->assertJsonPath('data.2.note', 'Review repeated failures')
            ->assertJsonPath('data.2.assigned_to', $user->id);
        $this->deleteJson("/api/v1/admin/security/incidents/{$id}")->assertNotFound();
        $this->assertDatabaseHas('security_events', ['event_type' => 'security.incident_opened', 'actor_id' => $user->id]);
        $this->assertDatabaseHas('security_events', ['event_type' => 'security.incident_updated', 'actor_id' => $user->id]);
        $requestId = DB::table('security_incident_entries')->where('incident_id', $id)->where('status', 'resolved')->value('request_id');
        $this->assertDatabaseHas('security_events', ['event_type' => 'security.incident_updated', 'request_id' => $requestId]);
        $user->update(['role' => 'admin']);
        $this->actingAs($user->fresh(), 'sanctum')->getJson("/api/v1/admin/security/incidents/{$id}/entries")->assertForbidden();
        $this->postJson("/api/v1/admin/security/incidents/{$id}/entries", ['status' => 'open', 'note' => 'Reopen'])->assertForbidden();
    }

    public function test_incident_creation_rolls_back_if_history_cannot_be_recorded(): void
    {
        $migration = require database_path('migrations/2026_12_28_000005_create_security_incidents_tables.php');
        $migration->up();
        $user = User::where('email', 'test@example.test')->firstOrFail();
        $user->update(['role' => 'super_admin']);
        app(\App\Services\SecurityEventRecorder::class)->record(\Illuminate\Http\Request::create('/'), 'authentication.failed');
        $eventId = DB::table('security_events')->value('id');
        Schema::drop('security_incident_entries');
        $this->actingAs($user->fresh(), 'sanctum')->postJson('/api/v1/admin/security/incidents', [
            'event_id' => $eventId, 'note' => 'Investigate event',
        ])->assertStatus(500);
        $this->assertDatabaseCount('security_incidents', 0);
        $this->assertDatabaseMissing('security_events', ['event_type' => 'security.incident_opened']);
    }

    public function test_domain_policies_require_super_admin_and_apply_to_registration_with_exceptions(): void
    {
        $user = User::where('email', 'test@example.test')->firstOrFail();
        $payload = ['domain' => 'Disposable.Example', 'action' => 'block'];
        $this->putJson('/api/v1/admin/security/domain-policies', $payload)->assertUnauthorized();
        $this->actingAs($user, 'sanctum')->putJson('/api/v1/admin/security/domain-policies', $payload)->assertForbidden();
        $user->update(['role' => 'admin']);
        $this->actingAs($user->fresh(), 'sanctum')->getJson('/api/v1/admin/security/domain-policies')->assertForbidden();
        $this->getJson('/api/v1/admin/security/domain-policy-history')->assertForbidden();
        $user->update(['role' => 'super_admin']);
        $this->actingAs($user->fresh(), 'sanctum');
        $this->putJson('/api/v1/admin/security/domain-policies', ['domain' => 'bad..example', 'action' => 'block'])->assertUnprocessable();
        $this->putJson('/api/v1/admin/security/domain-policies', $payload)->assertOk();
        $this->putJson('/api/v1/admin/security/domain-policies', ['domain' => 'safe.disposable.example', 'action' => 'allow'])->assertOk();
        $this->putJson('/api/v1/admin/security/domain-policies', ['domain' => 'xn--bcher-kva.example', 'action' => 'block'])->assertOk();
        $this->getJson('/api/v1/admin/security/domain-policies?domain=DISPOSABLE.EXAMPLE')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.domain', 'disposable.example');
        $policy = app(\App\Services\SecurityDomainPolicy::class);
        $this->assertTrue($policy->isBlocked('user@sub.disposable.example'));
        $this->assertFalse($policy->isBlocked('user@safe.disposable.example'));
        $this->assertFalse($policy->isBlocked('user@gmail.com'));
        $this->assertFalse($policy->isBlocked('user@notdisposable.example'));
        $this->assertTrue($policy->isBlocked("user@b\u{00FC}cher.example"));
        $this->assertDatabaseHas('security_domain_policy_history', ['domain' => 'disposable.example', 'action' => 'block', 'actor_id' => $user->id]);
        $requestId = DB::table('security_domain_policy_history')->where('domain', 'disposable.example')->value('request_id');
        $this->assertDatabaseHas('security_events', ['event_type' => 'security.domain_policy_changed', 'request_id' => $requestId]);
        $this->getJson('/api/v1/admin/security/domain-policy-history?domain=DISPOSABLE.EXAMPLE')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.request_id', $requestId)
            ->assertJsonPath('data.0.action', 'block');

        $this->mock(\Illuminate\Contracts\Validation\UncompromisedVerifier::class,
            fn ($mock) => $mock->shouldReceive('verify')->andReturn(true));
        $this->mock(AzureGraphMailService::class, function ($mock) {
            $mock->shouldReceive('sendActivationEmail')->once()->andReturn(true);
            $mock->shouldReceive('sendNewUserRegistrationAdminEmails')->once()->andReturn(true);
        });
        Http::fake(['www.google.com/recaptcha/api/siteverify' => Http::response(['success' => true])]);
        $this->postJson('/api/v1/auth/register', [
            'company_name' => 'Example', 'full_name' => 'Applicant', 'email' => 'applicant@sub.disposable.example',
            'password' => 'Test-password-123!', 'password_confirmation' => 'Test-password-123!',
            'terms_accepted' => true, 'g-recaptcha-response' => 'test-token',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('security_events', ['event_type' => 'registration.domain_blocked', 'outcome' => 'blocked']);
        Http::assertNothingSent();

        $this->postJson('/api/v1/auth/register', [
            'company_name' => 'Example', 'full_name' => 'Applicant', 'email' => 'applicant@safe.disposable.example',
            'password' => 'Test-password-123!', 'password_confirmation' => 'Test-password-123!',
            'terms_accepted' => true, 'g-recaptcha-response' => 'test-token',
        ])->assertCreated();
        $this->assertDatabaseHas('users', ['email' => 'applicant@safe.disposable.example', 'status' => 'pending', 'role' => 'buyer']);
    }

    public function test_domain_policy_update_rolls_back_when_history_cannot_be_recorded(): void
    {
        $user = User::where('email', 'test@example.test')->firstOrFail();
        $user->update(['role' => 'super_admin']);
        Schema::drop('security_domain_policy_history');
        $this->actingAs($user->fresh(), 'sanctum')->putJson('/api/v1/admin/security/domain-policies', [
            'domain' => 'disposable.example', 'action' => 'block',
        ])->assertStatus(500);
        $this->assertDatabaseCount('security_domain_policies', 0);
        $this->assertDatabaseMissing('security_events', ['event_type' => 'security.domain_policy_changed']);
    }

    public function test_disposable_domain_feed_refresh_preserves_manual_policies_and_consumer_exceptions(): void
    {
        $user = User::where('email', 'test@example.test')->firstOrFail();
        DB::table('security_domain_policies')->insert([
            [
                'domain' => 'manual.example', 'action' => 'block', 'source' => 'manual',
                'updated_by' => $user->id, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'domain' => 'allowed.feed.example', 'action' => 'allow', 'source' => 'manual',
                'updated_by' => $user->id, 'created_at' => now(), 'updated_at' => now(),
            ],
        ]);
        $url = 'https://raw.githubusercontent.com/disposable-email-domains/disposable-email-domains/master/disposable_email_blocklist.conf';
        config(['security.disposable_domain_feed.url' => $url]);
        Http::fake([
            $url => Http::response("# maintained test fixture\nthrowaway.example\nallowed.feed.example\nmail.gmail.com\ngmail.com\n", 200),
            'www.google.com/recaptcha/api/siteverify' => Http::response(['success' => true], 200),
        ]);

        $this->artisan('security:refresh-disposable-domains')->assertExitCode(0);

        $policy = app(\App\Services\SecurityDomainPolicy::class);
        $this->assertTrue($policy->isBlocked('user@throwaway.example'));
        $this->assertTrue($policy->isBlocked('user@manual.example'));
        $this->assertFalse($policy->isBlocked('user@allowed.feed.example'));
        $this->assertFalse($policy->isBlocked('user@mail.gmail.com'));
        $this->assertFalse($policy->isBlocked('user@gmail.com'));
        $this->assertDatabaseHas('security_domain_policies', ['domain' => 'throwaway.example', 'source' => 'feed', 'action' => 'block']);
        $this->assertDatabaseHas('security_domain_policies', ['domain' => 'allowed.feed.example', 'source' => 'manual', 'action' => 'allow']);
        $this->assertDatabaseHas('security_domain_feed_status', ['id' => 1, 'domain_count' => 1]);
        Http::assertSent(fn ($request) => $request->url() === $url);
        $this->getJson('/api/v1/admin/security/domain-feed-status')->assertUnauthorized();
        $this->actingAs($user, 'sanctum')->getJson('/api/v1/admin/security/domain-feed-status')->assertForbidden();
        $user->update(['role' => 'super_admin']);
        $this->actingAs($user->fresh(), 'sanctum')
            ->getJson('/api/v1/admin/security/domain-feed-status')
            ->assertOk()->assertJsonPath('domain_count', 1)->assertJsonPath('content_hash', hash('sha256', "# maintained test fixture\nthrowaway.example\nallowed.feed.example\nmail.gmail.com\ngmail.com\n"));

        $this->mock(AzureGraphMailService::class, function ($mock) {
            $mock->shouldNotReceive('sendActivationEmail');
            $mock->shouldNotReceive('sendNewUserRegistrationAdminEmails');
        });
        $this->postJson('/api/v1/auth/register', [
            'company_name' => 'Blocked Example',
            'full_name' => 'Blocked Applicant',
            'email' => 'blocked@throwaway.example',
            'password' => 'Test-password-123!',
            'password_confirmation' => 'Test-password-123!',
            'terms_accepted' => true,
            'g-recaptcha-response' => 'test-token',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertDatabaseMissing('users', ['email' => 'blocked@throwaway.example']);
        $this->assertDatabaseHas('security_events', ['event_type' => 'registration.domain_blocked', 'outcome' => 'blocked']);
    }

    public function test_invalid_disposable_domain_feed_does_not_replace_the_last_good_list(): void
    {
        DB::table('security_domain_policies')->insert([
            'domain' => 'last-good.example', 'action' => 'block', 'source' => 'feed',
            'updated_by' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $url = 'https://raw.githubusercontent.com/disposable-email-domains/disposable-email-domains/master/disposable_email_blocklist.conf';
        config(['security.disposable_domain_feed.url' => 'https://example.invalid/feed']);
        try {
            app(\App\Services\DisposableDomainFeedUpdater::class)->refresh();
            $this->fail('An unapproved feed host should be rejected.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('approved HTTPS source', $exception->getMessage());
        }

        config(['security.disposable_domain_feed.url' => $url]);
        config(['security.disposable_domain_feed.max_bytes' => 8]);
        Http::fakeSequence($url)
            ->push("oversized.example\n", 200)
            ->push("valid.example\ninvalid domain\n", 200);
        try {
            app(\App\Services\DisposableDomainFeedUpdater::class)->refresh();
            $this->fail('Oversized feed content should be rejected.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('size limit', $exception->getMessage());
        }
        $this->assertDatabaseHas('security_domain_policies', ['domain' => 'last-good.example', 'source' => 'feed']);

        config(['security.disposable_domain_feed.max_bytes' => 5 * 1024 * 1024]);
        try {
            app(\App\Services\DisposableDomainFeedUpdater::class)->refresh();
            $this->fail('Invalid feed content should be rejected.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('invalid domain', $exception->getMessage());
        }

        $this->assertDatabaseHas('security_domain_policies', ['domain' => 'last-good.example', 'source' => 'feed']);
        $this->assertDatabaseMissing('security_domain_policies', ['domain' => 'valid.example', 'source' => 'feed']);
    }

    public function test_ip_restrictions_require_super_admin_are_temporary_and_protect_auth_routes(): void
    {
        $user = User::where('email', 'test@example.test')->firstOrFail();
        $payload = ['network' => '198.51.100.0/24', 'hours' => 2, 'reason' => 'Repeated abusive sign-in attempts'];
        $this->postJson('/api/v1/admin/security/ip-restrictions', $payload)->assertUnauthorized();
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/admin/security/ip-restrictions', $payload)->assertForbidden();
        $user->update(['role' => 'super_admin']);
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])->actingAs($user->fresh(), 'sanctum');
        $this->postJson('/api/v1/admin/security/ip-restrictions', ['network' => '192.0.2.0/24', 'hours' => 1, 'reason' => 'Test'])->assertUnprocessable();
        $this->postJson('/api/v1/admin/security/ip-restrictions', ['network' => '198.51.100.0/33', 'hours' => 1, 'reason' => 'Test'])->assertUnprocessable();
        $this->postJson('/api/v1/admin/security/ip-restrictions', ['network' => '198.51.100.0/24', 'hours' => 169, 'reason' => 'Test'])->assertUnprocessable();
        $id = $this->postJson('/api/v1/admin/security/ip-restrictions', $payload)->assertCreated()->json('id');
        $this->getJson('/api/v1/admin/security/ip-restrictions?status=active')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.network', '198.51.100.0/24');
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.24'])->postJson('/api/v1/auth/login', [])->assertForbidden();
        $this->postJson('/api/v1/auth/login', [])->assertForbidden();
        $this->assertSame(1, DB::table('security_events')->where('event_type', 'security.ip_request_blocked')->count());
        $this->withServerVariables(['REMOTE_ADDR' => '::ffff:198.51.100.25'])->postJson('/api/v1/auth/forgot-password', [])->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])->withHeader('X-Forwarded-For', '198.51.100.24')
            ->postJson('/api/v1/auth/login', [])->assertUnprocessable();
        $this->postJson("/api/v1/admin/security/ip-restrictions/{$id}/revoke")->assertOk();
        $this->postJson("/api/v1/admin/security/ip-restrictions/{$id}/revoke")->assertStatus(409);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.24'])->postJson('/api/v1/auth/login', [])->assertUnprocessable();
        $restriction = DB::table('security_ip_restrictions')->where('id', $id)->first();
        $this->assertDatabaseHas('security_events', ['event_type' => 'security.ip_restriction_created', 'request_id' => $restriction->created_request_id]);
        $this->assertDatabaseHas('security_events', ['event_type' => 'security.ip_restriction_revoked', 'request_id' => $restriction->revoked_request_id]);
    }

    public function test_ipv6_restrictions_expire_and_do_not_block_other_networks(): void
    {
        $user = User::where('email', 'test@example.test')->firstOrFail();
        $user->update(['role' => 'super_admin']);
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1::1'])->actingAs($user->fresh(), 'sanctum');
        $id = $this->postJson('/api/v1/admin/security/ip-restrictions', [
            'network' => '2001:db8:2::/64', 'hours' => 1, 'reason' => 'Investigate traffic',
        ])->assertCreated()->json('id');
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:2::10'])->postJson('/api/v1/auth/reset-password', [])->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:3::10'])->postJson('/api/v1/auth/login', [])->assertUnprocessable();
        DB::table('security_ip_restrictions')->where('id', $id)->update(['expires_at' => now()->subSecond()]);
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:2::10'])->postJson('/api/v1/auth/login', [])->assertUnprocessable();
    }

    public function test_ip_restriction_creation_fails_when_audit_storage_is_unavailable(): void
    {
        $user = User::where('email', 'test@example.test')->firstOrFail();
        $user->update(['role' => 'super_admin']);
        Schema::drop('security_events');
        $this->actingAs($user->fresh(), 'sanctum')->postJson('/api/v1/admin/security/ip-restrictions', [
            'network' => '198.51.100.1', 'hours' => 1, 'reason' => 'Investigate traffic',
        ])->assertStatus(500);
        $this->assertDatabaseCount('security_ip_restrictions', 0);
    }

    public function test_alert_detection_combines_signals_deduplicates_and_requires_super_admin(): void
    {
        $migration = require database_path('migrations/2026_12_28_000008_create_security_alerts.php');
        $migration->up();
        $this->travelTo(now()->startOfHour()->addMinute());
        $user = User::where('email', 'test@example.test')->firstOrFail();
        $this->getJson('/api/v1/admin/security/alerts')->assertUnauthorized();
        $this->actingAs($user, 'sanctum')->getJson('/api/v1/admin/security/alerts')->assertForbidden();
        $user->update(['role' => 'admin']);
        $this->actingAs($user->fresh(), 'sanctum')->getJson('/api/v1/admin/security/alerts')->assertForbidden();
        $user->update(['role' => 'super_admin']);
        $recorder = app(\App\Services\SecurityEventRecorder::class);
        $source = \Illuminate\Http\Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '2001:db8::10']);
        $other = \Illuminate\Http\Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '192.0.2.4']);
        for ($i = 0; $i < 5; $i++) {
            $recorder->record($source, 'authentication.failed', null, 'test@example.test');
            $recorder->record($other, 'authentication.failed');
        }
        $detector = app(\App\Services\SecurityAlertDetector::class);
        $this->assertSame(0, $detector->detect());
        $recorder->record($source, 'authentication.captcha_failed');
        $this->assertSame(1, $detector->detect());
        $this->assertSame(1, $detector->detect());
        $this->artisan('security:detect-suspicious-activity')->assertSuccessful();
        $this->assertDatabaseCount('security_alerts', 1);
        $this->actingAs($user->fresh(), 'sanctum');
        $response = $this->getJson('/api/v1/admin/security/alerts?status=unacknowledged');
        $response->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.source_ip', '2001:db8::10')
            ->assertJsonPath('data.0.failed_logins', 5)->assertJsonPath('data.0.blocked_events', 1);
        $this->assertStringNotContainsString('test@example.test', $response->getContent());
        $id = $response->json('data.0.id');
        $this->postJson("/api/v1/admin/security/alerts/{$id}/acknowledge")->assertOk();
        $this->postJson("/api/v1/admin/security/alerts/{$id}/acknowledge")->assertStatus(409);
        $this->assertSame(1, $detector->detect());
        $this->getJson('/api/v1/admin/security/alerts?status=unacknowledged')->assertOk()->assertJsonCount(0, 'data');
        $recorder->record($source, 'authentication.failed');
        $this->assertSame(1, $detector->detect());
        $this->getJson('/api/v1/admin/security/alerts?status=unacknowledged')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.needs_attention', true);
        $this->postJson("/api/v1/admin/security/alerts/{$id}/acknowledge")->assertOk();
        $this->getJson("/api/v1/admin/security/alerts/{$id}/acknowledgements")->assertOk()->assertJsonCount(2, 'data');
        $alert = DB::table('security_alerts')->where('id', $id)->first();
        $this->assertSame($user->id, $alert->acknowledged_by);
        $this->assertDatabaseHas('security_events', ['event_type' => 'security.alert_acknowledged', 'request_id' => $alert->acknowledged_request_id]);
        $user->update(['role' => 'admin']);
        $this->actingAs($user->fresh(), 'sanctum')->postJson("/api/v1/admin/security/alerts/{$id}/acknowledge")->assertForbidden();
    }

    public function test_alert_acknowledgement_rolls_back_if_event_storage_is_unavailable(): void
    {
        $migration = require database_path('migrations/2026_12_28_000008_create_security_alerts.php');
        $migration->up();
        $user = User::where('email', 'test@example.test')->firstOrFail();
        $user->update(['role' => 'super_admin']);
        $id = DB::table('security_alerts')->insertGetId([
            'rule' => 'repeated_login_failures_and_blocks', 'source_ip' => '192.0.2.1', 'bucket_start' => now(),
            'failed_logins' => 5, 'blocked_events' => 1, 'last_event_id' => 1, 'detected_at' => now(), 'last_detected_at' => now(),
        ]);
        Schema::drop('security_events');
        $this->actingAs($user->fresh(), 'sanctum')->postJson("/api/v1/admin/security/alerts/{$id}/acknowledge")->assertStatus(500);
        $this->assertNull(DB::table('security_alerts')->where('id', $id)->value('acknowledged_at'));
    }

    public function test_security_events_and_alerts_normalize_equivalent_ip_addresses(): void
    {
        $migration = require database_path('migrations/2026_12_28_000008_create_security_alerts.php');
        $migration->up();
        $user = User::where('email', 'test@example.test')->firstOrFail();
        $user->update(['role' => 'super_admin']);
        $recorder = app(\App\Services\SecurityEventRecorder::class);
        foreach ([
            ['2001:0DB8:0000:0000:0000:0000:0000:0010', '2001:db8::10'],
            ['::ffff:192.0.2.15', '192.0.2.15'],
        ] as [$alternate, $canonical]) {
            $first = \Illuminate\Http\Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => $alternate]);
            $second = \Illuminate\Http\Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => $canonical]);
            for ($i = 0; $i < 3; $i++) {
                $recorder->record($first, 'authentication.failed');
            }
            for ($i = 0; $i < 2; $i++) {
                $recorder->record($second, 'authentication.failed');
            }
            $recorder->record($second, 'authentication.captcha_failed');
        }
        $this->assertSame(2, app(\App\Services\SecurityAlertDetector::class)->detect());
        $this->assertDatabaseHas('security_alerts', ['source_ip' => '2001:db8::10', 'failed_logins' => 5]);
        $this->assertDatabaseHas('security_alerts', ['source_ip' => '192.0.2.15', 'failed_logins' => 5]);
        $this->actingAs($user->fresh(), 'sanctum');
        $this->getJson('/api/v1/admin/security/alerts?'.http_build_query(['ip' => '2001:0db8:0:0:0:0:0:10']))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.source_ip', '2001:db8::10');
        $this->postJson('/api/v1/admin/security/events/search', ['ip' => '::ffff:192.0.2.15', 'event_type' => 'authentication.failed'])
            ->assertOk()->assertJsonCount(5, 'data');
    }

    public function test_alert_settings_are_authorized_validated_and_used_by_detector(): void
    {
        $migration = require database_path('migrations/2026_12_28_000008_create_security_alerts.php');
        $migration->up();
        $user = User::where('email', 'test@example.test')->firstOrFail();
        $settings = ['window_minutes' => 20, 'failed_logins' => 3, 'blocked_events' => 2];
        $this->getJson('/api/v1/admin/security/alert-settings')->assertUnauthorized();
        $this->actingAs($user, 'sanctum')->putJson('/api/v1/admin/security/alert-settings', $settings)->assertForbidden();
        $user->update(['role' => 'admin']);
        $this->actingAs($user->fresh(), 'sanctum')->getJson('/api/v1/admin/security/alert-settings/history')->assertForbidden();
        $user->update(['role' => 'super_admin']);
        $this->actingAs($user->fresh(), 'sanctum')->getJson('/api/v1/admin/security/alert-settings')
            ->assertOk()->assertJsonPath('window_minutes', 15)->assertJsonPath('failed_logins', 5)->assertJsonPath('blocked_events', 1);
        $this->putJson('/api/v1/admin/security/alert-settings', ['window_minutes' => 0, 'failed_logins' => 3, 'blocked_events' => 2])->assertUnprocessable();
        $this->putJson('/api/v1/admin/security/alert-settings', $settings)->assertOk();
        $detector = app(\App\Services\SecurityAlertDetector::class);
        $this->assertSame($settings, $detector->settings());
        $recorder = app(\App\Services\SecurityEventRecorder::class);
        $source = \Illuminate\Http\Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '192.0.2.15']);
        $reference = now();
        $this->travelTo($reference->copy()->subMinutes(21));
        $recorder->record($source, 'authentication.failed');
        $this->travelTo($reference->copy()->subMinutes(19));
        $recorder->record($source, 'authentication.failed');
        $this->travelTo($reference);
        $recorder->record($source, 'authentication.failed');
        $recorder->record($source, 'authentication.captcha_failed');
        $this->assertSame(0, $detector->detect());
        $recorder->record($source, 'authentication.failed');
        $this->assertSame(0, $detector->detect());
        $recorder->record($source, 'authentication.captcha_failed');
        $this->assertSame(1, $detector->detect());
        $this->assertDatabaseHas('security_alerts', ['source_ip' => '192.0.2.15', 'failed_logins' => 3, 'blocked_events' => 2]);
        $response = $this->getJson('/api/v1/admin/security/alert-settings/history')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.actor_id', $user->id)->assertJsonPath('data.0.window_minutes', 20);
        $this->assertDatabaseHas('security_events', ['event_type' => 'security.alert_settings_updated', 'request_id' => $response->json('data.0.request_id')]);
    }

    public function test_alert_settings_update_rolls_back_if_history_is_unavailable(): void
    {
        $migration = require database_path('migrations/2026_12_28_000008_create_security_alerts.php');
        $migration->up();
        $user = User::where('email', 'test@example.test')->firstOrFail();
        $user->update(['role' => 'super_admin']);
        Schema::drop('security_alert_settings_history');
        $this->actingAs($user->fresh(), 'sanctum')->putJson('/api/v1/admin/security/alert-settings', [
            'window_minutes' => 20, 'failed_logins' => 3, 'blocked_events' => 2,
        ])->assertStatus(500);
        $this->assertDatabaseCount('security_alert_settings', 0);
        $this->assertDatabaseMissing('security_events', ['event_type' => 'security.alert_settings_updated']);
    }

    public function test_token_revocation_rolls_back_if_audit_storage_is_unavailable(): void
    {
        $user = User::where('email', 'test@example.test')->firstOrFail();
        $user->update(['role' => 'super_admin']);
        $tokenId = $user->createToken('test-device')->accessToken->id;
        Schema::drop('security_events');
        $this->actingAs($user->fresh(), 'sanctum')
            ->deleteJson('/api/v1/admin/security/sessions/'.$tokenId)->assertStatus(500);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $tokenId]);
    }

    public function test_super_admin_can_revoke_only_a_selected_accounts_current_api_tokens(): void
    {
        $buyer = User::where('email', 'test@example.test')->firstOrFail();
        $buyer->createToken('first');
        $buyer->createToken('second');
        $other = User::create([
            'name' => 'Other buyer', 'email' => 'other@example.test', 'password' => 'test-password',
            'company_id' => 1, 'role' => 'buyer', 'status' => 'active', 'email_verified_at' => now(),
        ]);
        $otherTokenId = $other->createToken('other')->accessToken->id;
        $this->postJson("/api/v1/admin/security/accounts/{$buyer->id}/revoke-tokens")->assertUnauthorized();
        $this->actingAs($buyer, 'sanctum')->postJson("/api/v1/admin/security/accounts/{$buyer->id}/revoke-tokens")->assertForbidden();
        $other->update(['role' => 'admin']);
        $this->actingAs($other->fresh(), 'sanctum')->postJson("/api/v1/admin/security/accounts/{$buyer->id}/revoke-tokens")->assertForbidden();
        $other->update(['role' => 'super_admin']);
        $this->actingAs($other->fresh(), 'sanctum')->postJson("/api/v1/admin/security/accounts/{$buyer->id}/revoke-tokens")
            ->assertOk()->assertJsonPath('revoked_count', 2);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $buyer->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $otherTokenId]);
        $this->assertDatabaseHas('security_events', [
            'event_type' => 'security.account_tokens_revoked', 'actor_id' => $other->id, 'subject_id' => $buyer->id,
        ]);
        $this->postJson('/api/v1/admin/security/accounts/99999/revoke-tokens')->assertNotFound();
    }

    public function test_account_token_revocation_rolls_back_when_audit_storage_is_unavailable(): void
    {
        $user = User::where('email', 'test@example.test')->firstOrFail();
        $user->update(['role' => 'super_admin']);
        $tokenId = $user->createToken('device')->accessToken->id;
        Schema::drop('security_events');
        $this->actingAs($user->fresh(), 'sanctum')->postJson("/api/v1/admin/security/accounts/{$user->id}/revoke-tokens")->assertStatus(500);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $tokenId]);
    }

    public function test_revoked_token_cannot_authenticate_subsequent_requests(): void
    {
        $buyer = User::where('email', 'test@example.test')->firstOrFail();
        $buyerToken = $buyer->createToken('buyer-device')->plainTextToken;
        $tokenId = (int) explode('|', $buyerToken, 2)[0];
        $admin = User::create([
            'name' => 'Security admin', 'email' => 'security@example.test', 'password' => 'test-password',
            'company_id' => 1, 'role' => 'super_admin', 'status' => 'active', 'email_verified_at' => now(),
        ]);
        $adminToken = $admin->createToken('admin-device')->plainTextToken;

        $this->withToken($adminToken)->deleteJson('/api/v1/admin/security/sessions/'.$tokenId)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($buyerToken)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->assertDatabaseHas('security_events', [
            'event_type' => 'security.session_revoked', 'actor_id' => $admin->id,
            'subject_id' => $buyer->id, 'session_id' => $tokenId,
        ]);
    }

    public function test_missing_configuration_and_provider_errors_fail_closed(): void
    {
        Http::fake(['www.google.com/recaptcha/api/siteverify' => Http::response([], 500)]);
        $payload = ['email' => 'test@example.test', 'password' => 'test-password', 'g-recaptcha-response' => 'test-token'];

        config(['services.recaptcha.secret_key' => '']);
        $this->postJson('/api/v1/auth/login', $payload)->assertStatus(503);
        Http::assertNothingSent();

        config(['services.recaptcha.secret_key' => 'test-secret']);
        $this->postJson('/api/v1/auth/login', $payload)->assertUnprocessable();
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_registration_rejects_missing_or_invalid_challenges_even_with_bypass_enabled(): void
    {
        $this->mock(\Illuminate\Contracts\Validation\UncompromisedVerifier::class,
            fn ($mock) => $mock->shouldReceive('verify')->andReturn(true));
        Http::fake(['www.google.com/recaptcha/api/siteverify' => Http::response(['success' => false])]);
        $payload = [
            'company_name' => 'New Company',
            'full_name' => 'New User',
            'email' => 'new@gmail.com',
            'password' => 'Test-password-123!',
            'password_confirmation' => 'Test-password-123!',
            'terms_accepted' => true,
        ];

        $this->postJson('/api/v1/auth/register', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('g-recaptcha-response');
        $this->postJson('/api/v1/auth/register', $payload + ['g-recaptcha-response' => 'invalid-token'])
            ->assertUnprocessable()->assertJsonPath('errors.captcha.0', 'reCAPTCHA verification failed. Please try again.');
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('security_events', ['event_type' => 'registration.captcha_failed', 'outcome' => 'blocked']);
    }

    public function test_login_rolls_back_the_token_when_security_event_storage_is_unavailable(): void
    {
        Http::fake(['www.google.com/recaptcha/api/siteverify' => Http::response(['success' => true])]);
        Schema::drop('security_events');
        $this->postJson('/api/v1/auth/login', [
            'email' => 'test@example.test',
            'password' => 'test-password',
            'g-recaptcha-response' => 'test-token',
        ])->assertStatus(500);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertDatabaseCount('activities', 0);
    }

    public function test_security_event_migration_refuses_to_delete_evidence_on_rollback(): void
    {
        app(\App\Services\SecurityEventRecorder::class)->record(
            \Illuminate\Http\Request::create('/'),
            'authentication.failed'
        );
        $migration = require database_path('migrations/2026_12_28_000003_create_security_events_table.php');
        try {
            $migration->down();
            $this->fail('Security event migration rollback must not delete evidence.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('must be preserved', $exception->getMessage());
        }
        $this->assertDatabaseHas('security_events', ['event_type' => 'authentication.failed']);
    }

    public function test_security_history_filters_and_paginates_real_events(): void
    {
        $user = User::where('email', 'test@example.test')->firstOrFail();
        $user->update(['role' => 'super_admin']);
        $recorder = app(\App\Services\SecurityEventRecorder::class);
        $eventRequest = \Illuminate\Http\Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '192.0.2.7']);
        for ($i = 0; $i < 27; $i++) {
            $recorder->record($eventRequest, 'authentication.failed', null, 'test@example.test');
        }
        $this->actingAs($user->fresh(), 'sanctum');
        $filters = ['ip' => '192.0.2.7', 'outcome' => 'failure', 'email' => 'TEST@example.test'];
        $this->postJson('/api/v1/admin/security/events/search', $filters)
            ->assertOk()->assertJsonCount(25, 'data')->assertJsonPath('total', 27)->assertJsonPath('last_page', 2);
        $this->postJson('/api/v1/admin/security/events/search', $filters + ['page' => 2])
            ->assertOk()->assertJsonCount(2, 'data');
        $this->postJson('/api/v1/admin/security/events/search', ['ip' => 'invalid'])->assertUnprocessable();
    }

    public function test_email_verification_does_not_approve_a_pending_user(): void
    {
        User::where('email', 'test@example.test')->update(['status' => 'pending', 'email_verified_at' => null]);
        $this->createActivationToken();

        $this->activateEmail()->assertOk()->assertJsonPath('success', true);

        $user = User::where('email', 'test@example.test')->firstOrFail();
        $this->assertSame('pending', $user->status);
        $this->assertNotNull($user->email_verified_at);
        $this->assertDatabaseCount('email_activation_tokens', 0);

        Http::fake(['www.google.com/recaptcha/api/siteverify' => Http::response(['success' => true])]);
        $login = $this->postJson('/api/v1/auth/login', [
            'email' => 'test@example.test',
            'password' => 'New-Test-password-123!',
            'g-recaptcha-response' => 'test-token',
        ])->assertOk()->assertJsonPath('data.restricted', true)
            ->assertJsonPath('data.restriction_reason', 'user_not_active');
        $this->withToken($login->json('data.token'))->getJson('/api/v1/quotes')->assertForbidden();
    }

    public function test_registration_for_an_approved_company_explains_that_the_account_needs_approval(): void
    {
        $this->mock(\Illuminate\Contracts\Validation\UncompromisedVerifier::class,
            fn ($mock) => $mock->shouldReceive('verify')->andReturn(true));
        $this->mock(AzureGraphMailService::class, function ($mock) {
            $mock->shouldReceive('sendActivationEmail')->once()->andReturn(true);
            $mock->shouldReceive('sendNewUserRegistrationAdminEmails')->once()->andReturn(true);
        });
        Http::fake(['www.google.com/recaptcha/api/siteverify' => Http::response(['success' => true])]);

        $this->postJson('/api/v1/auth/register', [
            'company_name' => 'Test Company',
            'full_name' => 'New User',
            'email' => 'new@example.test',
            'password' => 'Test-password-123!',
            'password_confirmation' => 'Test-password-123!',
            'terms_accepted' => true,
            'g-recaptcha-response' => 'test-token',
        ])->assertCreated()
            ->assertJsonPath('message', 'Registration successful. Please activate your email. Your account is pending admin approval.');

        $user = User::where('email', 'new@example.test')->firstOrFail();
        $this->assertDatabaseHas('security_events', ['event_type' => 'registration.created', 'actor_id' => $user->id]);
        $registrationEvents = DB::table('security_events')->whereIn('event_type', ['registration.attempted', 'registration.created'])->orderBy('id')->get();
        $this->assertCount(2, $registrationEvents);
        $this->assertSame($registrationEvents[0]->request_id, $registrationEvents[1]->request_id);
        $this->assertSame('pending', $user->status);
        $this->assertSame('buyer', $user->role);
        $this->assertNull($user->company_id);
        $this->assertDatabaseHas('company_membership_requests', ['user_id' => $user->id, 'company_name' => 'Test Company']);
        $this->assertDatabaseCount('companies', 1);
    }

    public function test_email_verification_preserves_an_approved_user_status(): void
    {
        User::where('email', 'test@example.test')->update(['email_verified_at' => null]);
        $this->createActivationToken();

        $this->activateEmail()->assertOk();

        $this->assertDatabaseHas('users', ['email' => 'test@example.test', 'status' => 'active']);
        $this->assertNotNull(User::where('email', 'test@example.test')->firstOrFail()->email_verified_at);
    }

    public function test_public_registration_cannot_assign_roles_or_account_status(): void
    {
        $this->mock(\Illuminate\Contracts\Validation\UncompromisedVerifier::class,
            fn ($mock) => $mock->shouldReceive('verify')->andReturn(true));
        $this->mock(AzureGraphMailService::class, function ($mock) {
            $mock->shouldReceive('sendActivationEmail')->once()->andReturn(true);
            $mock->shouldReceive('sendNewUserRegistrationAdminEmails')->once()->andReturn(true);
        });
        Http::fake(['www.google.com/recaptcha/api/siteverify' => Http::response(['success' => true])]);

        $this->postJson('/api/v1/auth/register', [
            'company_name' => 'New Company',
            'full_name' => 'New User',
            'email' => 'new@new-company.example',
            'password' => 'Test-password-123!',
            'password_confirmation' => 'Test-password-123!',
            'terms_accepted' => true,
            'g-recaptcha-response' => 'test-token',
            'role' => 'super_admin',
            'status' => 'active',
            'company_id' => 1,
            'email_verified_at' => now()->toDateTimeString(),
            'special_pricing_percent' => 100,
            'permissions' => ['manage_admins'],
        ])->assertCreated();

        $user = User::where('email', 'new@new-company.example')->firstOrFail();
        $this->assertSame('buyer', $user->role);
        $this->assertSame('pending', $user->status);
        $this->assertNull($user->email_verified_at);
        $this->assertNull($user->company_id);
        $this->assertDatabaseHas('company_membership_requests', ['user_id' => $user->id, 'company_name' => 'New Company']);
    }

    public function test_consumer_email_can_request_membership_without_receiving_company_access(): void
    {
        $this->mock(\Illuminate\Contracts\Validation\UncompromisedVerifier::class,
            fn ($mock) => $mock->shouldReceive('verify')->andReturn(true));
        $this->mock(AzureGraphMailService::class, function ($mock) {
            $mock->shouldReceive('sendActivationEmail')->once()->andReturn(true);
            $mock->shouldReceive('sendNewUserRegistrationAdminEmails')->once()->andReturn(true);
        });
        Http::fake(['www.google.com/recaptcha/api/siteverify' => Http::response(['success' => true])]);

        $this->postJson('/api/v1/auth/register', [
            'company_name' => 'Test Company',
            'full_name' => 'Consumer User',
            'email' => 'new@gmail.com',
            'password' => 'Test-password-123!',
            'password_confirmation' => 'Test-password-123!',
            'terms_accepted' => true,
            'g-recaptcha-response' => 'test-token',
        ])->assertCreated();

        $user = User::where('email', 'new@gmail.com')->firstOrFail();
        $this->assertNull($user->company_id);
        $this->assertDatabaseHas('company_membership_requests', ['user_id' => $user->id, 'company_name' => 'Test Company']);
        $this->postJson('/api/v1/auth/login', [
            'email' => 'new@gmail.com', 'password' => 'Test-password-123!', 'g-recaptcha-response' => 'test-token',
        ])->assertForbidden()->assertJsonPath('message', 'Your company membership is pending review. Please contact support if you need assistance.');
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_email_verification_does_not_restore_a_suspended_user(): void
    {
        User::where('email', 'test@example.test')->update(['status' => 'suspended', 'email_verified_at' => null]);
        $this->createActivationToken();

        $this->activateEmail()->assertOk();

        $this->assertDatabaseHas('users', ['email' => 'test@example.test', 'status' => 'suspended']);
    }

    public function test_expired_email_verification_token_is_rejected(): void
    {
        User::where('email', 'test@example.test')->update(['status' => 'pending', 'email_verified_at' => null]);
        $this->createActivationToken(now()->subHours(25));

        $this->activateEmail()->assertUnprocessable();

        $this->assertDatabaseHas('users', [
            'email' => 'test@example.test',
            'status' => 'pending',
            'email_verified_at' => null,
        ]);
        $this->assertDatabaseCount('email_activation_tokens', 0);
    }

    public function test_email_verification_token_without_creation_time_is_rejected(): void
    {
        User::where('email', 'test@example.test')->update(['status' => 'pending', 'email_verified_at' => null]);
        $this->createActivationToken();
        DB::table('email_activation_tokens')->update(['created_at' => null]);

        $this->activateEmail()->assertUnprocessable();

        $this->assertDatabaseHas('users', [
            'email' => 'test@example.test',
            'status' => 'pending',
            'email_verified_at' => null,
        ]);
        $this->assertDatabaseCount('email_activation_tokens', 0);
    }

    public function test_email_verification_token_expires_at_exactly_twenty_four_hours(): void
    {
        $this->travelTo(now()->startOfSecond());
        User::where('email', 'test@example.test')->update(['email_verified_at' => null]);
        $this->createActivationToken(now()->subHours(24));
        $this->activateEmail()->assertUnprocessable();
        $this->assertDatabaseHas('users', ['email' => 'test@example.test', 'email_verified_at' => null]);

        $this->createActivationToken(now()->subHours(24)->addSecond());
        $this->activateEmail()->assertOk();
        $this->assertNotNull(User::where('email', 'test@example.test')->firstOrFail()->email_verified_at);
    }

    public function test_scanner_get_and_missing_password_cannot_verify_an_account(): void
    {
        User::where('email', 'test@example.test')->update(['email_verified_at' => null]);
        $this->createActivationToken();
        $payload = ['email' => 'test@example.test', 'token' => 'valid-test-token'];

        $this->getJson('/api/v1/auth/activate?' . http_build_query($payload))->assertStatus(405);
        $this->postJson('/api/v1/auth/activate', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertDatabaseHas('users', ['email' => 'test@example.test', 'email_verified_at' => null]);
        $this->assertDatabaseCount('email_activation_tokens', 1);
    }

    public function test_confirmation_replaces_the_registration_password_and_revokes_tokens(): void
    {
        $user = User::where('email', 'test@example.test')->firstOrFail();
        $user->update([
            'status' => 'pending',
            'email_verified_at' => null,
            'force_password_change' => true,
            'temp_password_expires_at' => now()->subHour(),
        ]);
        $user->createToken('existing');
        $this->createActivationToken();

        $this->activateEmail()->assertOk();

        $user->refresh();
        $this->assertTrue(Hash::check('New-Test-password-123!', $user->password));
        $this->assertFalse(Hash::check('test-password', $user->password));
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertDatabaseCount('email_activation_tokens', 0);
        $this->assertSame('pending', $user->status);
        $this->assertFalse($user->force_password_change);
        $this->assertNull($user->temp_password_expires_at);

        Http::fake(['www.google.com/recaptcha/api/siteverify' => Http::response(['success' => true])]);
        $credentials = ['email' => 'test@example.test', 'g-recaptcha-response' => 'test-token'];
        $this->postJson('/api/v1/auth/login', $credentials + ['password' => 'test-password'])->assertUnprocessable();
        $this->postJson('/api/v1/auth/login', $credentials + ['password' => 'New-Test-password-123!'])
            ->assertOk()->assertJsonPath('data.restricted', true);
    }

    public function test_invalid_confirmation_token_cannot_change_a_password(): void
    {
        $user = User::where('email', 'test@example.test')->firstOrFail();
        $user->update(['email_verified_at' => null]);
        $this->createActivationToken();

        $this->activateEmail('invalid-token')->assertUnprocessable();

        $this->assertNull($user->fresh()->email_verified_at);
        $this->assertTrue(Hash::check('test-password', $user->fresh()->password));
        $this->assertDatabaseCount('email_activation_tokens', 1);
    }

    public function test_registration_limits_repeated_requests_from_one_source(): void
    {
        config(['security.registration.source_per_minute' => 2]);

        $this->postJson('/api/v1/auth/register', [])->assertUnprocessable();
        $this->postJson('/api/v1/auth/register', [])->assertUnprocessable();
        $this->postJson('/api/v1/auth/register', [])->assertTooManyRequests()->assertHeader('Retry-After');
        $this->postJson('/api/v1/auth/register', [])->assertTooManyRequests();
        $this->assertDatabaseCount('security_events', 3);
        $this->assertDatabaseHas('security_events', ['event_type' => 'throttle.registration', 'outcome' => 'blocked']);
    }

    public function test_failed_throttle_audit_is_retried_after_storage_recovers(): void
    {
        config(['security.registration.source_per_minute' => 1]);
        $this->postJson('/api/v1/auth/register', [])->assertUnprocessable();
        Schema::drop('security_events');
        $this->postJson('/api/v1/auth/register', [])->assertStatus(500);
        $migration = require database_path('migrations/2026_12_28_000003_create_security_events_table.php');
        $migration->up();
        $migration = require database_path('migrations/2026_12_28_000004_add_security_event_subject_fields.php');
        $migration->up();
        $this->postJson('/api/v1/auth/register', [])->assertTooManyRequests();
        $this->assertDatabaseHas('security_events', ['event_type' => 'throttle.registration']);
    }

    public function test_login_limits_repeated_attempts_against_one_account(): void
    {
        config(['security.login.source_per_minute' => 100, 'security.login.email_per_hour' => 2]);
        Http::fake(['www.google.com/recaptcha/api/siteverify' => Http::response(['success' => true])]);
        $payload = [
            'email' => 'test@example.test',
            'password' => 'wrong-password',
            'g-recaptcha-response' => 'test-token',
        ];

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])
            ->postJson('/api/v1/auth/login', $payload)->assertUnprocessable();
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8::1'])
            ->postJson('/api/v1/auth/login', $payload)->assertUnprocessable();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.2'])
            ->postJson('/api/v1/auth/login', $payload)->assertTooManyRequests();
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_verification_limits_one_recipient_across_sources(): void
    {
        config(['security.verification.source_per_minute' => 100, 'security.verification.email_per_hour' => 2]);
        $payload = ['email' => 'recipient@example.test'];

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])
            ->postJson('/api/v1/auth/activate', $payload)->assertUnprocessable();
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8::1'])
            ->postJson('/api/v1/auth/activate', $payload)->assertUnprocessable();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.2'])
            ->postJson('/api/v1/auth/activate', $payload)->assertTooManyRequests();
        $this->postJson('/api/v1/auth/activate', ['email' => 'other@example.test'])->assertUnprocessable();
    }

    public function test_cart_share_email_limits_each_recipient_and_records_security_events(): void
    {
        config([
            'security.cart_share_email.source_per_minute' => 100,
            'security.cart_share_email.email_per_hour' => 1,
        ]);
        $user = User::where('email', 'test@example.test')->firstOrFail();
        $shareUrl = $this->createCartShare($user);
        $this->mock(AzureGraphMailService::class, function ($mock) use ($user, $shareUrl) {
            $mock->shouldReceive('sendCartShareEmail')
                ->once()
                ->with('recipient@example.test', trim((string) $user->name), $shareUrl, 1, '')
                ->andReturn(true);
        });
        $payload = [
            'to_email' => 'recipient@example.test',
            'share_url' => $shareUrl,
        ];

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/shares/cart/send-email', $payload)
            ->assertOk();
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/shares/cart/send-email', $payload)
            ->assertTooManyRequests();

        $this->assertDatabaseHas('security_events', [
            'event_type' => 'email_share.attempted',
            'outcome' => 'attempt',
            'actor_id' => $user->id,
        ]);
        $this->assertDatabaseHas('security_events', [
            'event_type' => 'email_share.succeeded',
            'outcome' => 'success',
            'actor_id' => $user->id,
        ]);
        $this->assertDatabaseHas('security_events', [
            'event_type' => 'throttle.cart_share_email',
            'outcome' => 'blocked',
        ]);
    }

    public function test_failed_cart_share_email_delivery_is_audited(): void
    {
        $user = User::where('email', 'test@example.test')->firstOrFail();
        $this->mock(AzureGraphMailService::class, function ($mock) {
            $mock->shouldReceive('sendCartShareEmail')->once()->andReturn(false);
        });
        $shareUrl = $this->createCartShare($user);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/shares/cart/send-email', [
                'to_email' => 'recipient@example.test',
                'share_url' => $shareUrl,
            ])
            ->assertServerError();

        $this->assertDatabaseHas('security_events', [
            'event_type' => 'email_share.failed',
            'outcome' => 'failure',
            'actor_id' => $user->id,
        ]);
    }

    public function test_cart_share_email_rejects_external_expired_and_other_users_links(): void
    {
        config([
            'security.cart_share_email.source_per_minute' => 100,
            'security.cart_share_email.email_per_hour' => 100,
        ]);
        $user = User::where('email', 'test@example.test')->firstOrFail();
        $other = User::create([
            'name' => 'Other User', 'email' => 'other@example.test', 'password' => 'test-password',
            'company_id' => 1, 'role' => 'buyer', 'status' => 'active', 'email_verified_at' => now(),
        ]);
        $otherUrl = $this->createCartShare($other);
        $ownUrl = $this->createCartShare($user);
        $this->mock(AzureGraphMailService::class, function ($mock) {
            $mock->shouldNotReceive('sendCartShareEmail');
        });

        foreach ([
            'https://attacker.example.test/share/cart/public/' . str_repeat('a', 40),
            $ownUrl . '?redirect=https://attacker.example.test',
            $otherUrl,
            \App\Support\FrontendUrl::base() . '/share/cart/public/' . str_repeat('b', 40),
        ] as $invalidUrl) {
            $this->actingAs($user, 'sanctum')
                ->postJson('/api/v1/shares/cart/send-email', [
                    'to_email' => 'recipient@example.test',
                    'share_url' => $invalidUrl,
                ])->assertUnprocessable();
        }

        $this->assertSame(4, DB::table('security_events')->where('event_type', 'email_share.invalid_link')->count());
    }

    public function test_cart_share_email_rejects_suspended_or_unapproved_senders(): void
    {
        $user = User::where('email', 'test@example.test')->firstOrFail();
        $shareUrl = $this->createCartShare($user);
        $this->mock(AzureGraphMailService::class, function ($mock) {
            $mock->shouldNotReceive('sendCartShareEmail');
        });
        $payload = ['to_email' => 'recipient@example.test', 'share_url' => $shareUrl];

        $user->update(['status' => 'suspended']);
        $this->actingAs($user->fresh(), 'sanctum')
            ->postJson('/api/v1/shares/cart/send-email', $payload)->assertForbidden();

        $user->update(['status' => 'active']);
        $user->company()->update(['status' => 'pending']);
        $this->actingAs($user->fresh(), 'sanctum')
            ->postJson('/api/v1/shares/cart/send-email', $payload)->assertForbidden();
    }

    private function createCartShare(User $user): string
    {
        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/shares/cart', [
            'items' => [['productId' => '123', 'productName' => 'Test product', 'quantity' => 1]],
        ])->assertOk();

        return $response->json('data.share_url');
    }

    public function test_password_reset_requests_are_limited_per_recipient_and_audited(): void
    {
        config([
            'security.password_reset_request.source_per_minute' => 100,
            'security.password_reset_request.email_per_hour' => 1,
        ]);
        $this->createPasswordResetTable();
        $user = User::where('email', 'test@example.test')->firstOrFail();
        $this->mock(AzureGraphMailService::class, function ($mock) {
            $mock->shouldReceive('sendPasswordResetEmail')->once()->andReturn(true);
        });
        $payload = ['email' => $user->email];

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])
            ->postJson('/api/v1/auth/forgot-password', $payload)
            ->assertOk()->assertJsonPath('success', true);
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8::1'])
            ->postJson('/api/v1/auth/forgot-password', $payload)
            ->assertTooManyRequests();

        $this->assertDatabaseHas('security_events', [
            'event_type' => 'password_reset.requested',
            'outcome' => 'attempt',
        ]);
        $this->assertDatabaseHas('security_events', [
            'event_type' => 'password_reset.link_sent',
            'outcome' => 'success',
            'actor_id' => $user->id,
        ]);
        $this->assertDatabaseHas('security_events', [
            'event_type' => 'throttle.password_reset_request',
            'outcome' => 'blocked',
        ]);
    }

    public function test_price_alert_throttling_is_recorded_as_a_security_event(): void
    {
        config(['security.price_alert.source_per_minute' => 1]);

        $this->postJson('/api/v1/behavior/price-alert-subscriptions', [])->assertUnprocessable();
        $this->postJson('/api/v1/behavior/price-alert-subscriptions', [])->assertTooManyRequests();

        $this->assertDatabaseHas('security_events', [
            'event_type' => 'throttle.price_alert',
            'outcome' => 'blocked',
        ]);
    }

    public function test_password_reset_completion_records_invalid_and_successful_attempts(): void
    {
        $this->createPasswordResetTable();
        $user = User::where('email', 'test@example.test')->firstOrFail();
        $token = 'synthetic-reset-token';
        DB::table('password_reset_tokens')->insert([
            'email' => $user->email,
            'token' => Hash::make($token),
            'created_at' => now(),
        ]);
        $payload = [
            'email' => $user->email,
            'token' => 'wrong-token',
            'password' => 'New-Test-password-123!',
            'password_confirmation' => 'New-Test-password-123!',
        ];

        $this->postJson('/api/v1/auth/reset-password', $payload)->assertUnprocessable();
        $this->postJson('/api/v1/auth/reset-password', array_merge($payload, ['token' => $token]))
            ->assertOk()->assertJsonPath('success', true);

        $this->assertDatabaseHas('security_events', [
            'event_type' => 'password_reset.failed',
            'outcome' => 'failure',
        ]);
        $this->assertDatabaseHas('security_events', [
            'event_type' => 'password_reset.completed',
            'outcome' => 'success',
            'actor_id' => $user->id,
        ]);
    }

    public function test_password_reset_rolls_back_if_success_audit_fails(): void
    {
        $this->createPasswordResetTable();
        $user = User::where('email', 'test@example.test')->firstOrFail();
        $originalPassword = $user->password;
        $token = 'synthetic-reset-token';
        DB::table('password_reset_tokens')->insert([
            'email' => $user->email,
            'token' => Hash::make($token),
            'created_at' => now(),
        ]);
        $recorder = app(\App\Services\SecurityEventRecorder::class);
        $this->mock(\App\Services\SecurityEventRecorder::class, function ($mock) use ($recorder) {
            $mock->shouldReceive('record')->twice()->andReturnUsing(
                function (
                    \Illuminate\Http\Request $request,
                    string $event,
                    ?int $actorId = null,
                    ?string $email = null,
                    ?int $subjectId = null,
                    ?int $sessionId = null
                ) use ($recorder): void {
                    if ($event === 'password_reset.completed') {
                        throw new \RuntimeException('Audit storage unavailable.');
                    }

                    $recorder->record($request, $event, $actorId, $email, $subjectId, $sessionId);
                }
            );
        });

        $this->postJson('/api/v1/auth/reset-password', [
            'email' => $user->email,
            'token' => $token,
            'password' => 'New-Test-password-123!',
            'password_confirmation' => 'New-Test-password-123!',
        ])->assertServerError();

        $this->assertSame($originalPassword, $user->fresh()->password);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);
        $this->assertDatabaseHas('security_events', ['event_type' => 'password_reset.completion_attempted']);
        $this->assertDatabaseMissing('security_events', ['event_type' => 'password_reset.completed']);
    }

    private function createPasswordResetTable(): void
    {
        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
    }

    private function activateEmail(string $token = 'valid-test-token'): \Illuminate\Testing\TestResponse
    {
        $this->mock(\Illuminate\Contracts\Validation\UncompromisedVerifier::class,
            fn ($mock) => $mock->shouldReceive('verify')->andReturn(true));

        return $this->postJson('/api/v1/auth/activate', [
            'email' => 'test@example.test',
            'token' => $token,
            'password' => 'New-Test-password-123!',
            'password_confirmation' => 'New-Test-password-123!',
        ]);
    }

    private function createActivationToken(?\DateTimeInterface $createdAt = null): void
    {
        DB::table('email_activation_tokens')->insert([
            'email' => 'test@example.test',
            'token' => Hash::make('valid-test-token'),
            'created_at' => $createdAt ?? now(),
        ]);
    }
}
