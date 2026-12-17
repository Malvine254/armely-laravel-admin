<?php

namespace Tests\Feature;

use App\Http\Middleware\KickOffDuePriceSync;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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
            $table->string('status');
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->foreignId('company_id');
            $table->string('role');
            $table->string('status');
            $table->timestamp('email_verified_at')->nullable();
            $table->boolean('force_password_change')->default(false);
            $table->timestamp('temp_password_expires_at')->nullable();
            $table->string('profile_picture')->nullable();
            $table->timestamps();
        });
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
        Schema::create('activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->string('type');
            $table->string('action');
            $table->text('description');
            $table->json('metadata')->nullable();
            $table->timestamps();
        });
        DB::table('companies')->insert(['id' => 1, 'name' => 'Test Company', 'status' => 'approved']);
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
        Http::fake(['www.google.com/recaptcha/api/siteverify' => Http::sequence()
            ->push(['success' => false])
            ->push(['success' => true])]);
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
        $this->postJson('/api/v1/auth/register', $payload + ['g-recaptcha-response' => 'valid-token'])
            ->assertUnprocessable()->assertJsonPath('message', 'Please use your company email address');
        $this->assertDatabaseCount('users', 1);
    }
}
