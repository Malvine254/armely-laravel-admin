<?php

namespace Tests\Feature;

use App\Http\Middleware\LogActivity;
use App\Http\Middleware\TrackAdminSession;
use App\Http\Middleware\VerifyAdminRecaptcha;
use App\Models\Admin;
use App\Services\AzureMailService;
use App\Services\DisposableDomainFeedUpdater;
use App\Services\SecurityAlertDetector;
use App\Services\SecurityEventRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class SecurityCenterTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_authentication_records_sanitized_success_and_failure_events(): void
    {
        $this->withoutMiddleware([LogActivity::class, VerifyAdminRecaptcha::class]);
        $admin = $this->createTestAdmin();
        $admin->update(['status' => 'active', 'password' => Hash::make('test-password')]);
        $expectedHash = app(SecurityEventRecorder::class)->accountHash($admin->email);

        $this->withServerVariables(['REMOTE_ADDR' => '2001:0DB8:0000:0000:0000:0000:0000:0010'])
            ->withHeader('User-Agent', 'Mozilla/5.0 Firefox/120')
            ->post(route('admin.login.post'), ['email' => $admin->email, 'password' => 'incorrect'])
            ->assertSessionHasErrors('email');
        $this->assertDatabaseHas('security_events', [
            'event_type' => 'authentication.failed', 'outcome' => 'failure',
            'account_hash' => $expectedHash, 'source_ip' => '2001:db8::10', 'browser' => 'Firefox',
        ]);
        $this->assertDatabaseMissing('security_events', ['account_hash' => $admin->email]);

        $this->post(route('admin.login.post'), ['email' => $admin->email, 'password' => 'test-password'])
            ->assertRedirect('/admin/dashboard');
        $this->assertDatabaseHas('security_events', [
            'event_type' => 'authentication.succeeded', 'outcome' => 'success',
            'actor_id' => $admin->id, 'account_hash' => $expectedHash,
        ]);
    }

    public function test_corporate_security_center_requires_a_super_admin_and_shows_recorded_events(): void
    {
        $this->withoutMiddleware(LogActivity::class);
        $this->get(route('admin.security.index'))->assertRedirect('/admin/login');
        $admin = $this->createTestAdmin();
        $admin->update(['status' => 'active', 'role' => 'Admin']);
        $this->actingAs($admin, 'admin')->get(route('admin.security.index'))->assertForbidden();
        $this->actingAs($admin, 'admin')
            ->post(route('admin.security.domain-policy.store'), ['domain' => 'example.test', 'action' => 'block'])
            ->assertForbidden();
        $this->assertDatabaseMissing('security_domain_policies', ['domain' => 'example.test']);

        $admin->update(['role' => 'Super Admin']);
        $eventRequest = Request::create('/', 'GET', [], [], [], [
            'REMOTE_ADDR' => '192.0.2.70', 'HTTP_USER_AGENT' => 'Mozilla/5.0 Firefox/120',
        ]);
        app(SecurityEventRecorder::class)->record($eventRequest, 'authentication.failed', null, 'blocked@example.test');
        $this->actingAs($admin->fresh(), 'admin')->get(route('admin.security.index'))
            ->assertOk()->assertSee('Security Center')->assertSee('authentication.failed')->assertSee('Firefox')
            ->assertSee('Email domain policies')->assertSee('Policy change history')
            ->assertSee('Security alerts and detection settings')
            ->assertSee('Security incidents')->assertSee('Incident history')
            ->assertSee('Active administrator sessions')
            ->assertSee('Session listing and revocation require the database session driver')
            ->assertSee('Recorded events')->assertSee('Past 24 hours');
    }

    public function test_public_form_middleware_limits_sources_and_records_no_raw_email(): void
    {
        $this->withoutMiddleware(LogActivity::class);
        config(['security.public_forms.source_per_minute' => 2, 'security.public_forms.recipient_per_hour' => 10]);
        Route::post('/_test/public-form', fn () => response()->json(['accepted' => true]))
            ->middleware('protect-public-form:synthetic-test');
        $ip = '192.0.2.55';
        RateLimiter::clear('public-form:source:'.hash_hmac('sha256', $ip, (string) config('app.key')));

        $payload = ['email' => 'recipient@example.test'];
        $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/_test/public-form', $payload)->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/_test/public-form', $payload)->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/_test/public-form', $payload)->assertTooManyRequests();

        $hash = app(SecurityEventRecorder::class)->accountHash($payload['email']);
        $this->assertSame(3, DB::table('security_events')->where('event_type', 'public_form.attempted')->count());
        $this->assertDatabaseHas('security_events', [
            'event_type' => 'public_form.throttled', 'outcome' => 'blocked',
            'form_name' => 'synthetic-test', 'account_hash' => $hash, 'source_ip' => $ip,
        ]);
        $this->assertDatabaseMissing('security_events', ['account_hash' => $payload['email']]);
    }

    public function test_public_form_captcha_failure_is_recorded_with_hashed_account_identifier(): void
    {
        $this->withoutMiddleware(LogActivity::class);
        config(['services.recaptcha.secret_key' => 'synthetic-test-secret']);
        Http::fake([
            'www.google.com/recaptcha/api/siteverify' => Http::response(['success' => false]),
        ]);

        $email = 'synthetic@example.test';
        $this->postJson(route('mela.security.request'), [
            'name' => 'Synthetic User',
            'email' => $email,
            'g-recaptcha-response' => 'synthetic-invalid-token',
        ])->assertUnprocessable();

        $this->assertDatabaseHas('security_events', [
            'event_type' => 'public_form.captcha_failed',
            'outcome' => 'blocked',
            'form_name' => 'mela-security',
            'account_hash' => app(SecurityEventRecorder::class)->accountHash($email),
            'source_ip' => '127.0.0.1',
        ]);
        $this->assertDatabaseMissing('security_events', ['account_hash' => $email]);
    }

    public function test_public_email_and_lead_forms_share_the_reusable_submission_protection(): void
    {
        $routeNames = [
            'contact.submit' => 'contact',
            'newsletter.subscribe' => 'newsletter',
            'data-readiness.submit' => 'data-readiness',
            'submit-consultation' => 'consultation',
            'case-studies.lead.submit' => 'case-study',
            'whitepapers.request' => 'whitepaper-request',
            'resources.request' => 'resource-request',
            'blog.request-download' => 'blog-download',
            'events.sovereign-data-cloud.register.store' => 'event-registration',
            'events.private.register.store' => 'event-registration',
            'mela.security.request' => 'mela-security',
            'applications.submit' => 'career-application',
        ];

        foreach ($routeNames as $routeName => $form) {
            $route = Route::getRoutes()->getByName($routeName);
            $this->assertNotNull($route, "Expected public submission route {$routeName} to be registered.");
            $this->assertContains('protect-public-form:'.$form, $route->gatherMiddleware());
        }
    }

    public function test_public_form_middleware_limits_repeated_recipient_across_sources(): void
    {
        $this->withoutMiddleware(LogActivity::class);
        config(['security.public_forms.source_per_minute' => 10, 'security.public_forms.recipient_per_hour' => 2]);
        Route::post('/_test/public-form-recipient', fn () => response()->json(['accepted' => true]))
            ->middleware('protect-public-form:recipient-test');
        $email = 'same-recipient@example.test';
        $key = 'public-form:recipient:'.hash_hmac('sha256', $email, (string) config('app.key'));
        RateLimiter::clear($key);

        foreach (['192.0.2.61', '192.0.2.62'] as $ip) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->postJson('/_test/public-form-recipient', ['email' => $email])->assertOk();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.63'])
            ->postJson('/_test/public-form-recipient', ['email' => $email])->assertTooManyRequests();
        $this->assertDatabaseCount('security_events', 4);
    }

    public function test_event_registration_protection_uses_work_email_for_domain_policy(): void
    {
        $this->withoutMiddleware(LogActivity::class);
        DB::table('security_domain_policies')->insert([
            'domain' => 'blocked.example',
            'action' => 'block',
            'source' => 'manual',
            'updated_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $email = 'attendee@blocked.example';

        $this->postJson(route('events.sovereign-data-cloud.register.store'), [
            'work_email' => $email,
            'email' => 'unrelated@allowed.example',
        ])->assertUnprocessable()
            ->assertJsonPath('message', 'This email domain cannot be used for this form.');

        $this->assertDatabaseHas('security_events', [
            'event_type' => 'public_form.email_domain_blocked',
            'form_name' => 'event-registration',
            'account_hash' => app(SecurityEventRecorder::class)->accountHash($email),
        ]);
    }

    public function test_event_registration_recipient_limit_uses_work_email_across_sources(): void
    {
        $this->withoutMiddleware(LogActivity::class);
        config(['security.public_forms.source_per_minute' => 10, 'security.public_forms.recipient_per_hour' => 2]);
        Route::post('/_test/event-recipient', fn () => response()->json(['accepted' => true]))
            ->middleware('protect-public-form:event-registration');
        $email = 'attendee@example.test';
        RateLimiter::clear('public-form:recipient:'.hash_hmac('sha256', $email, (string) config('app.key')));

        foreach (['192.0.2.61', '192.0.2.62'] as $index => $ip) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/_test/event-recipient', [
                'work_email' => $email,
                'email' => "unrelated{$index}@example.test",
            ])->assertOk();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.63'])->postJson('/_test/event-recipient', [
            'work_email' => $email,
            'email' => 'unrelated2@example.test',
        ])->assertTooManyRequests();
        $this->assertDatabaseHas('security_events', [
            'event_type' => 'public_form.throttled',
            'form_name' => 'event-registration',
            'account_hash' => app(SecurityEventRecorder::class)->accountHash($email),
        ]);
    }

    public function test_public_forms_block_configured_disposable_domains_but_keep_consumer_email(): void
    {
        $this->withoutMiddleware(LogActivity::class);
        Route::post('/_test/public-domain', fn () => response()->json(['accepted' => true]))
            ->middleware('protect-public-form:domain-test');
        DB::table('security_domain_policies')->insert([
            [
                'domain' => 'throwaway.test',
                'action' => 'block',
                'source' => 'feed',
                'updated_by' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'domain' => 'mailinator.com',
                'action' => 'block',
                'source' => 'feed',
                'updated_by' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
        DB::table('security_domain_policies')->where('domain', 'mailinator.com')->update([
            'action' => 'allow',
            'source' => 'manual',
            'updated_by' => 1,
        ]);

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.77'])
            ->postJson('/_test/public-domain', ['email' => 'synthetic@throwaway.test'])
            ->assertUnprocessable();
        $this->assertDatabaseHas('security_events', [
            'event_type' => 'public_form.email_domain_blocked',
            'outcome' => 'blocked',
            'form_name' => 'domain-test',
            'account_hash' => app(SecurityEventRecorder::class)->accountHash('synthetic@throwaway.test'),
            'source_ip' => '192.0.2.77',
        ]);
        $this->assertDatabaseMissing('security_events', ['account_hash' => 'synthetic@throwaway.test']);

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.78'])
            ->postJson('/_test/public-domain', ['email' => 'person@gmail.com'])
            ->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.79'])
            ->postJson('/_test/public-domain', ['email' => 'person@mailinator.com'])
            ->assertOk();
        config(['services.azure_mail.verify_dns' => false]);
        $this->assertTrue(AzureMailService::isDeliverableEmail('person@mailinator.com'));
    }

    public function test_disposable_feed_refresh_preserves_manual_policies_and_consumer_exemptions(): void
    {
        config([
            'security.disposable_domain_feed.url' => 'https://raw.githubusercontent.com/disposable-email-domains/disposable-email-domains/master/disposable_email_blocklist.conf',
        ]);
        Http::fake(['raw.githubusercontent.com/disposable-email-domains/disposable-email-domains/*/disposable_email_blocklist.conf' => Http::response("throwaway.test\ngmail.com\ntrusted.test\n")]);
        DB::table('security_domain_policies')->insert([
            'domain' => 'trusted.test',
            'action' => 'allow',
            'source' => 'manual',
            'updated_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('security:refresh-disposable-domains')
            ->expectsOutput('Refreshed 2 disposable email domains.')
            ->assertExitCode(0);
        $this->assertDatabaseHas('security_domain_policies', [
            'domain' => 'throwaway.test', 'action' => 'block', 'source' => 'feed',
        ]);
        $this->assertDatabaseMissing('security_domain_policies', ['domain' => 'gmail.com']);
        $this->assertDatabaseHas('security_domain_policies', [
            'domain' => 'trusted.test', 'action' => 'allow', 'source' => 'manual',
        ]);
        $this->assertDatabaseHas('security_domain_feed_status', ['id' => 1, 'domain_count' => 1]);
    }

    public function test_failed_disposable_feed_refresh_preserves_the_last_good_policies(): void
    {
        config([
            'security.disposable_domain_feed.url' => 'https://raw.githubusercontent.com/disposable-email-domains/disposable-email-domains/master/disposable_email_blocklist.conf',
        ]);
        Http::fake(['raw.githubusercontent.com/disposable-email-domains/disposable-email-domains/*/disposable_email_blocklist.conf' => Http::response([], 503)]);
        DB::table('security_domain_policies')->insert([
            'domain' => 'last-good.test',
            'action' => 'block',
            'source' => 'feed',
            'updated_by' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('security_domain_feed_status')->insert([
            'id' => 1,
            'content_hash' => hash('sha256', 'previous-good-feed'),
            'domain_count' => 1,
            'refreshed_at' => now()->subDay(),
        ]);

        try {
            app(DisposableDomainFeedUpdater::class)->refresh();
            $this->fail('A failed feed response must throw.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Disposable domain feed request failed with HTTP 503.', $exception->getMessage());
        }

        $this->assertDatabaseHas('security_domain_policies', [
            'domain' => 'last-good.test',
            'action' => 'block',
            'source' => 'feed',
        ]);
        $this->assertDatabaseHas('security_domain_feed_status', [
            'id' => 1,
            'content_hash' => hash('sha256', 'previous-good-feed'),
            'domain_count' => 1,
        ]);
    }

    public function test_super_admin_can_save_audited_domain_policy(): void
    {
        $this->withoutMiddleware(LogActivity::class);
        $admin = $this->createTestAdmin();
        $admin->update(['status' => 'active', 'role' => 'Super Admin']);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.security.domain-policy.store'), [
                'domain' => 'Mailinator.com',
                'action' => 'block',
            ])
            ->assertRedirect(route('admin.security.index'));

        $this->assertDatabaseHas('security_domain_policies', [
            'domain' => 'mailinator.com',
            'action' => 'block',
            'source' => 'manual',
            'updated_by' => $admin->id,
        ]);
        $this->assertDatabaseHas('security_domain_policy_history', [
            'domain' => 'mailinator.com',
            'action' => 'block',
            'actor_id' => $admin->id,
        ]);
        $this->assertDatabaseHas('security_events', [
            'event_type' => 'security.domain_policy_changed',
            'actor_id' => $admin->id,
        ]);
    }

    public function test_super_admin_can_revoke_a_database_admin_session_without_exposing_its_id(): void
    {
        $this->withoutMiddleware(LogActivity::class);
        config(['session.driver' => 'database', 'session.connection' => null, 'session.table' => 'sessions']);
        app('session')->forgetDrivers();
        $actor = $this->createTestAdmin();
        $target = Admin::create([
            'name' => 'Synthetic Session Owner',
            'email' => 'session-owner@example.test',
            'password' => Hash::make('test-only-password'),
            'role' => 'Admin',
            'status' => 'active',
        ]);
        $storedSessionId = str_repeat('s', 40);
        DB::table('sessions')->insert([
            'id' => $storedSessionId,
            'user_id' => null,
            'ip_address' => '192.0.2.88',
            'user_agent' => 'Mozilla/5.0 Firefox/120',
            'payload' => base64_encode(serialize([])),
            'last_activity' => now()->timestamp,
        ]);
        $sessionRecordId = DB::table('security_admin_sessions')->insertGetId([
            'session_hash' => hash('sha256', $storedSessionId),
            'admin_id' => $target->id,
            'account_hash' => app(SecurityEventRecorder::class)->accountHash($target->email),
            'source_ip' => '192.0.2.88',
            'browser' => 'Firefox',
            'created_at' => now()->subMinutes(5),
            'last_activity' => now(),
            'revoked_at' => null,
        ]);

        $this->actingAs($actor, 'admin')->get(route('admin.security.index'))
            ->assertOk()->assertSee('Active administrator sessions')
            ->assertSee('session-owner@example.test')->assertSee('Firefox')
            ->assertDontSee($storedSessionId);

        $this->actingAs($actor, 'admin')
            ->delete(route('admin.security.sessions.revoke', $sessionRecordId))
            ->assertRedirect(route('admin.security.index'));

        $this->assertDatabaseMissing('sessions', ['id' => $storedSessionId]);
        $this->assertNotNull(DB::table('security_admin_sessions')->where('id', $sessionRecordId)->value('revoked_at'));
        $this->assertDatabaseHas('security_events', [
            'event_type' => 'security.session_revoked',
            'actor_id' => $actor->id,
            'subject_id' => $target->id,
            'session_id' => $sessionRecordId,
        ]);
    }

    public function test_revoked_admin_session_is_terminated_on_its_next_request(): void
    {
        $this->withoutMiddleware(LogActivity::class);
        config(['session.driver' => 'database', 'session.connection' => null, 'session.table' => 'sessions']);
        app('session')->forgetDrivers();
        $admin = $this->createTestAdmin();
        $storedSessionId = str_repeat('r', 40);
        DB::table('sessions')->insert([
            'id' => $storedSessionId,
            'user_id' => null,
            'ip_address' => '192.0.2.89',
            'user_agent' => 'Mozilla/5.0 Firefox/120',
            'payload' => base64_encode(serialize([])),
            'last_activity' => now()->timestamp,
        ]);
        DB::table('security_admin_sessions')->insert([
            'session_hash' => hash('sha256', $storedSessionId),
            'admin_id' => $admin->id,
            'account_hash' => app(SecurityEventRecorder::class)->accountHash($admin->email),
            'source_ip' => '192.0.2.89',
            'browser' => 'Firefox',
            'created_at' => now()->subMinutes(5),
            'last_activity' => now(),
            'revoked_at' => now(),
        ]);
        $session = app('session')->driver();
        $session->setId($storedSessionId);
        $request = Request::create('/admin/dashboard', 'GET');
        $request->setLaravelSession($session);
        $request->setUserResolver(fn () => $admin);
        $response = app(TrackAdminSession::class)->handle($request, fn () => response('continued'));

        $this->assertSame(route('admin.login'), $response->headers->get('Location'));

        $this->assertDatabaseMissing('sessions', ['id' => $storedSessionId]);
    }

    public function test_admin_logout_marks_its_tracked_session_ended_and_records_an_event(): void
    {
        $this->withoutMiddleware(LogActivity::class);
        config(['session.driver' => 'database', 'session.connection' => null, 'session.table' => 'sessions']);
        app('session')->forgetDrivers();
        $admin = $this->createTestAdmin();
        $admin->update(['status' => 'active']);

        $this->actingAs($admin, 'admin')->post(route('admin.logout'))
            ->assertRedirect('/admin/login');

        $session = DB::table('security_admin_sessions')->where('admin_id', $admin->id)->first();
        $this->assertNotNull($session);
        $this->assertNotNull($session->revoked_at);
        $this->assertDatabaseHas('security_events', [
            'event_type' => 'authentication.logged_out',
            'actor_id' => $admin->id,
            'account_hash' => app(SecurityEventRecorder::class)->accountHash($admin->email),
        ]);
    }

    public function test_super_admin_can_create_and_revoke_temporary_ip_restrictions(): void
    {
        $this->withoutMiddleware([LogActivity::class, VerifyAdminRecaptcha::class]);
        $admin = $this->createTestAdmin();
        $admin->update(['status' => 'active', 'role' => 'Super Admin']);

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.90'])
            ->actingAs($admin, 'admin')
            ->post(route('admin.security.ip-restrictions.store'), [
                'network' => '198.51.100.0/24',
                'reason' => 'Synthetic repeated authentication attempts',
                'hours' => 2,
            ])
            ->assertRedirect(route('admin.security.index'));

        $restriction = DB::table('security_ip_restrictions')->first();
        $this->assertNotNull($restriction);
        $this->assertSame('198.51.100.0/24', $restriction->network);
        $this->assertDatabaseHas('security_events', [
            'event_type' => 'security.ip_restriction_created',
            'actor_id' => $admin->id,
            'request_id' => $restriction->created_request_id,
        ]);

        foreach (['198.51.100.12', '198.51.100.12'] as $sourceIp) {
            $this->withServerVariables(['REMOTE_ADDR' => $sourceIp])
                ->post(route('admin.login.post'), ['email' => 'synthetic@example.test', 'password' => 'bad'])
                ->assertRedirect(route('admin.login'))
                ->assertSessionHasErrors('email');
        }
        $this->assertSame(1, DB::table('security_events')
            ->where('event_type', 'security.ip_request_blocked')->count());

        $this->actingAs($admin, 'admin')
            ->delete(route('admin.security.ip-restrictions.revoke', $restriction->id))
            ->assertRedirect(route('admin.security.index'));
        $restriction = DB::table('security_ip_restrictions')->find($restriction->id);
        $this->assertNotNull($restriction->revoked_at);
        $this->assertSame($admin->id, $restriction->revoked_by);
        $this->assertDatabaseHas('security_events', [
            'event_type' => 'security.ip_restriction_revoked',
            'actor_id' => $admin->id,
            'request_id' => $restriction->revoked_request_id,
        ]);
    }

    public function test_ip_restrictions_support_ipv6_and_reject_non_super_admin_or_self_lockout(): void
    {
        $this->withoutMiddleware([LogActivity::class, VerifyAdminRecaptcha::class]);
        $operator = $this->createTestAdmin();
        $operator->update(['status' => 'active', 'role' => 'Admin']);
        $payload = [
            'network' => '2001:db8:20::/64',
            'reason' => 'Synthetic IPv6 abuse',
            'hours' => 1,
        ];

        $this->actingAs($operator, 'admin')
            ->post(route('admin.security.ip-restrictions.store'), $payload)
            ->assertForbidden();
        $this->assertDatabaseCount('security_ip_restrictions', 0);

        $operator->update(['role' => 'Super Admin']);
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.91'])
            ->actingAs($operator, 'admin')
            ->post(route('admin.security.ip-restrictions.store'), $payload)
            ->assertRedirect(route('admin.security.index'));
        $this->assertDatabaseHas('security_ip_restrictions', ['network' => $payload['network']]);

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.91'])
            ->actingAs($operator, 'admin')
            ->post(route('admin.security.ip-restrictions.store'), [
                'network' => '192.0.2.91',
                'reason' => 'Operator self-lockout must be rejected',
                'hours' => 1,
            ])
            ->assertSessionHasErrors('network');

        $this->withServerVariables(['REMOTE_ADDR' => '2001:0db8:20::5'])
            ->postJson(route('admin.login.post'), [
                'email' => 'synthetic@example.test',
                'password' => 'bad',
            ])->assertForbidden();
        $this->assertDatabaseHas('security_events', [
            'event_type' => 'security.ip_request_blocked',
            'source_ip' => '2001:db8:20::5',
        ]);
    }

    public function test_security_alerts_are_deduplicated_and_super_admin_can_acknowledge_and_manage_incidents(): void
    {
        $this->withoutMiddleware(LogActivity::class);
        config([
            'security.alerts.window_minutes' => 15,
            'security.alerts.failed_logins' => 2,
            'security.alerts.blocked_events' => 1,
        ]);
        $recorder = app(SecurityEventRecorder::class);
        $sourceIp = '198.51.100.222';
        $failureEventId = null;

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $request = Request::create('/', 'POST', [], [], [], [
                'REMOTE_ADDR' => $sourceIp,
                'HTTP_USER_AGENT' => 'Mozilla/5.0 Firefox/120',
            ]);
            $recorder->record($request, 'authentication.failed', null, 'synthetic@example.test');
            $failureEventId = DB::table('security_events')->where('request_id', $request->attributes->get('security_request_id'))->value('id');
        }
        $blockRequest = Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => $sourceIp]);
        $recorder->record($blockRequest, 'security.ip_request_blocked');

        $detector = app(SecurityAlertDetector::class);
        $this->artisan('security:detect-suspicious-activity')
            ->expectsOutput('Processed 1 matching source(s).')
            ->assertExitCode(0);
        $this->assertSame(1, $detector->detect());
        $this->assertDatabaseCount('security_alerts', 1);
        $alert = DB::table('security_alerts')->first();
        $this->assertSame($sourceIp, $alert->source_ip);
        $this->assertSame(2, (int) $alert->failed_logins);
        $this->assertSame(1, (int) $alert->blocked_events);

        $admin = $this->createTestAdmin();
        $admin->update(['status' => 'active', 'role' => 'Super Admin']);
        $this->actingAs($admin, 'admin')->get(route('admin.security.index'))
            ->assertOk()->assertSee($sourceIp)->assertSee('Needs attention');

        $this->actingAs($admin, 'admin')
            ->post(route('admin.security.alerts.acknowledge', $alert->id))
            ->assertRedirect(route('admin.security.index'));
        $this->assertDatabaseHas('security_alert_acknowledgements', [
            'alert_id' => $alert->id,
            'actor_id' => $admin->id,
        ]);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.security.alert-settings.store'), [
                'window_minutes' => 30,
                'failed_logins' => 4,
                'blocked_events' => 2,
            ])
            ->assertRedirect(route('admin.security.index'));
        $this->assertSame(30, app(SecurityAlertDetector::class)->settings()['window_minutes']);
        $this->assertDatabaseHas('security_alert_settings_history', [
            'window_minutes' => 30,
            'failed_logins' => 4,
            'blocked_events' => 2,
            'actor_id' => $admin->id,
        ]);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.security.incidents.store'), [
                'event_id' => $failureEventId,
                'note' => 'Synthetic authentication anomaly under review.',
            ])
            ->assertRedirect(route('admin.security.index'));
        $incident = DB::table('security_incidents')->where('event_id', $failureEventId)->first();
        $this->assertNotNull($incident);
        $this->assertDatabaseHas('security_incident_entries', [
            'incident_id' => $incident->id,
            'status' => 'open',
            'actor_id' => $admin->id,
        ]);

        $this->actingAs($admin, 'admin')
            ->put(route('admin.security.incidents.update', $incident->id), [
                'status' => 'resolved',
                'assigned_to' => $admin->id,
                'note' => 'Synthetic verification completed.',
            ])
            ->assertRedirect(route('admin.security.index'));
        $this->assertDatabaseHas('security_incidents', [
            'id' => $incident->id,
            'status' => 'resolved',
            'assigned_to' => $admin->id,
        ]);
        $this->assertSame(2, DB::table('security_incident_entries')->where('incident_id', $incident->id)->count());
    }

    public function test_corporate_audit_retention_prunes_only_expired_events(): void
    {
        $request = request();
        app(SecurityEventRecorder::class)->record($request, 'authentication.failed', null, 'old@example.test');
        $incidentEventId = DB::table('security_events')->where('event_type', 'authentication.failed')->value('id');
        DB::table('security_events')->where('id', $incidentEventId)->update(['created_at' => now()->subDays(366)]);
        app(SecurityEventRecorder::class)->record($request, 'authentication.failed', null, 'unlinked-old@example.test');
        $unlinkedOldEventId = DB::table('security_events')->where('account_hash', app(SecurityEventRecorder::class)->accountHash('unlinked-old@example.test'))->value('id');
        DB::table('security_events')->where('id', $unlinkedOldEventId)->update(['created_at' => now()->subDays(366)]);
        DB::table('security_incidents')->insert([
            'event_id' => $incidentEventId,
            'status' => 'open',
            'opened_by' => 1,
            'updated_by' => 1,
            'assigned_to' => null,
            'created_at' => now()->subDays(366),
            'updated_at' => now()->subDays(366),
        ]);
        app(SecurityEventRecorder::class)->record($request, 'authentication.succeeded', null, 'current@example.test');

        $this->artisan('security:prune-events')->assertExitCode(0);
        $this->assertDatabaseCount('security_events', 2);
        $this->assertDatabaseHas('security_events', ['id' => $incidentEventId]);
        $this->assertDatabaseMissing('security_events', ['id' => $unlinkedOldEventId]);
        $this->assertDatabaseHas('security_events', ['event_type' => 'authentication.succeeded']);
    }
}
