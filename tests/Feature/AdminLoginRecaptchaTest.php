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
}
