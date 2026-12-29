<?php

namespace Tests\Feature;

use App\Http\Middleware\LogActivity;
use App\Http\Middleware\VerifyAdminRecaptcha;
use App\Models\JobApplication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_super_admins_can_access_administrator_management(): void
    {
        $this->withoutMiddleware(LogActivity::class);
        $admin = $this->createTestAdmin();
        $admin->update(['status' => 'active', 'role' => 'Admin']);
        $this->actingAs($admin, 'admin');

        $this->get(route('admin.admins'))->assertForbidden();
        $this->post(route('admin.admins.store'), [])->assertForbidden();
        $this->put(route('admin.admins.update', $admin->id), [])->assertForbidden();
        $this->delete(route('admin.admins.delete', $admin->id))->assertForbidden();

        $admin->update(['role' => 'Super Admin']);
        $this->get(route('admin.admins'))->assertOk();
    }

    public function test_password_reset_token_expires_and_is_single_use(): void
    {
        $this->withoutMiddleware(LogActivity::class);
        $this->freezeTime();
        $admin = $this->createTestAdmin();
        $admin->remember_token = 'old-remember-token';
        $admin->save();
        $token = 'synthetic-reset-token';
        $data = [
            'email' => $admin->email,
            'token' => $token,
            'password' => 'new-test-password',
            'password_confirmation' => 'new-test-password',
        ];

        DB::table('password_reset_tokens')->insert([
            'email' => $admin->email,
            'token' => Hash::make($token),
            'created_at' => now()->subMinutes(30),
        ]);
        $this->post(route('admin.password.update'), $data)->assertSessionHasErrors('email');
        $this->assertFalse(Hash::check($data['password'], $admin->fresh()->password));

        DB::table('password_reset_tokens')->where('email', $admin->email)->update(['created_at' => now()]);
        $this->post(route('admin.password.update'), $data)->assertRedirect(route('admin.login'));
        $this->assertTrue(Hash::check($data['password'], $admin->fresh()->password));
        $this->assertNotSame('old-remember-token', $admin->fresh()->remember_token);
        $this->post(route('admin.password.update'), $data)->assertSessionHasErrors('email');
    }

    public function test_failed_login_limit_is_shared_across_ips_and_expires(): void
    {
        $this->withoutMiddleware(LogActivity::class);
        $this->withoutMiddleware(VerifyAdminRecaptcha::class);
        $this->freezeTime();

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.$attempt])
                ->post(route('admin.login.post'), ['email' => 'Unknown@Example.test', 'password' => 'wrong'])
                ->assertSessionHasErrors('email');
        }

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.6'])
            ->post(route('admin.login.post'), ['email' => 'unknown@example.test', 'password' => 'wrong'])
            ->assertStatus(429)
            ->assertHeader('Retry-After');

        $this->travel(16)->minutes();
        $this->post(route('admin.login.post'), ['email' => 'unknown@example.test', 'password' => 'wrong'])
            ->assertSessionHasErrors('email');
    }

    public function test_successful_login_clears_account_failures_but_not_ip_attempts(): void
    {
        $this->withoutMiddleware(LogActivity::class);
        $this->withoutMiddleware(VerifyAdminRecaptcha::class);
        $admin = $this->createTestAdmin();
        $admin->update(['status' => 'active', 'password' => Hash::make('test-password')]);
        $credentials = ['email' => $admin->email, 'password' => 'wrong'];
        $this->post(route('admin.login.post'), $credentials)->assertSessionHasErrors('email');

        $credentials['password'] = 'test-password';
        $this->post(route('admin.login.post'), $credentials)->assertRedirect('/admin/dashboard');

        $accountKey = 'admin-auth:login:account:'.hash('sha256', strtolower($admin->email));
        $ipKey = 'admin-auth:login:ip:'.hash('sha256', '127.0.0.1');
        $this->assertSame(0, RateLimiter::attempts($accountKey));
        $this->assertSame(2, RateLimiter::attempts($ipKey));
    }

    public function test_inactive_admin_is_not_signed_in(): void
    {
        $this->withoutMiddleware(LogActivity::class);
        $this->withoutMiddleware(VerifyAdminRecaptcha::class);
        $admin = $this->createTestAdmin();
        $admin->update(['status' => 'inactive', 'password' => Hash::make('test-password')]);

        $this->post(route('admin.login.post'), ['email' => $admin->email, 'password' => 'test-password'])
            ->assertSessionHasErrors(['email' => 'Unable to sign in with the provided credentials.']);
        $this->assertGuest('admin');
    }

    public function test_reset_requests_have_an_account_limit(): void
    {
        $this->withoutMiddleware(LogActivity::class);
        $this->withoutMiddleware(VerifyAdminRecaptcha::class);

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->post(route('admin.reset.post'), ['email' => 'invalid'])->assertSessionHasErrors('email');
        }

        $this->post(route('admin.reset.post'), ['email' => 'invalid'])
            ->assertStatus(429)
            ->assertHeader('Retry-After');
    }

    public function test_ip_limit_applies_across_different_accounts(): void
    {
        $this->withoutMiddleware(LogActivity::class);
        $this->withoutMiddleware(VerifyAdminRecaptcha::class);
        config(['admin_security.login.ip_attempts' => 2]);

        foreach (['first@example.test', 'second@example.test'] as $email) {
            $this->post(route('admin.login.post'), ['email' => $email, 'password' => 'wrong'])
                ->assertSessionHasErrors('email');
        }

        $this->post(route('admin.login.post'), ['email' => 'third@example.test', 'password' => 'wrong'])
            ->assertStatus(429)
            ->assertHeader('Retry-After');
    }

    public function test_private_cvs_require_an_administrator_and_reject_traversal(): void
    {
        $this->withoutMiddleware(LogActivity::class);
        Storage::fake('local');
        Storage::fake('public');
        Storage::disk('local')->put('cv_uploads/test-cv.pdf', 'test document');
        $application = JobApplication::create([
            'name' => 'Applicant',
            'email' => 'applicant@example.test',
            'position' => 'Test role',
            'cv' => 'test-cv.pdf',
        ]);
        $url = route('admin.career.cv', $application->id);

        $this->get($url)->assertRedirect(route('admin.login'));
        Storage::disk('public')->assertMissing('cv_uploads/test-cv.pdf');

        $this->actingAs($this->createTestAdmin(), 'admin')
            ->get($url)->assertOk()->assertDownload('test-cv.pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $application->update(['cv' => '../test-cv.pdf']);
        $this->get($url)->assertNotFound();
    }
}
