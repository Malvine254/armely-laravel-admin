<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureUserIsActive;
use App\Models\Company;
use App\Models\User;
use App\Services\AzureGraphMailService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdminAccountManagementTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(EnsureUserIsActive::class);
        $this->withoutMiddleware(\App\Http\Middleware\KickOffDuePriceSync::class);
        $this->mock(\Illuminate\Contracts\Validation\UncompromisedVerifier::class,
            fn ($mock) => $mock->shouldReceive('verify')->andReturn(true));
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('phone')->nullable();
            $table->string('role')->default('buyer');
            $table->string('status')->default('active');
            $table->json('permissions')->nullable();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->decimal('special_pricing_percent', 5, 2)->default(0);
            $table->decimal('assigned_shipping_amount', 12, 2)->default(0);
            $table->timestamp('email_verified_at')->nullable();
            $table->boolean('force_password_change')->default(false);
            $table->timestamp('temp_password_expires_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('domain')->nullable()->unique();
            $table->string('status')->default('pending');
            $table->timestamps();
        });
        $migration = require database_path('migrations/2026_12_28_000001_create_company_membership_requests_table.php');
        $migration->up();
        $migration = require database_path('migrations/2026_12_28_000003_create_security_events_table.php');
        $migration->up();
        $migration = require database_path('migrations/2026_12_28_000004_add_security_event_subject_fields.php');
        $migration->up();
        $migration = require database_path('migrations/2026_12_28_000007_create_security_ip_restrictions.php');
        $migration->up();
        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary(); $table->string('token'); $table->timestamp('created_at');
        });
        Schema::create('email_activation_tokens', function (Blueprint $table) {
            $table->string('email')->primary(); $table->string('token'); $table->timestamp('created_at')->nullable();
        });
        Schema::create('personal_access_tokens', function (Blueprint $table) {
            $table->id(); $table->morphs('tokenable'); $table->string('name'); $table->string('token', 64)->unique();
            $table->text('abilities')->nullable(); $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable(); $table->timestamps();
        });
    }

    public function test_customer_cannot_read_or_change_accounts(): void
    {
        $actor = User::factory()->create(['role' => 'buyer']);
        $target = User::factory()->create(['role' => 'buyer']);
        $this->actingAs($actor, 'sanctum');
        $this->getJson("/api/v1/admin/accounts/{$target->id}")->assertForbidden();
        $this->putJson("/api/v1/admin/accounts/{$target->id}", [])->assertForbidden();
        $this->postJson("/api/v1/admin/accounts/{$target->id}/reset-password")->assertForbidden();
    }

    public function test_permissions_and_admin_account_protection(): void
    {
        $actor = User::factory()->create(['role' => 'admin', 'permissions' => ['manage_orders']]);
        $target = User::factory()->create(['role' => 'buyer']);
        $this->actingAs($actor, 'sanctum')->getJson("/api/v1/admin/accounts/{$target->id}")->assertForbidden();
        $actor->update(['permissions' => ['manage_customers', 'manage_admins']]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->getJson("/api/v1/admin/accounts/{$admin->id}")->assertOk()->assertJsonPath('can_manage', false);
        $this->putJson("/api/v1/admin/accounts/{$admin->id}", [])->assertForbidden();
        $this->postJson("/api/v1/admin/accounts/{$admin->id}/reset-password")->assertForbidden();
    }

    public function test_admin_creation_requires_permission_and_cannot_escalate_to_super_admin(): void
    {
        $actor = User::factory()->create(['role' => 'admin', 'permissions' => null]);
        $payload = ['name' => 'New Admin', 'email' => 'new-admin@example.test', 'role' => 'super_admin'];
        $this->actingAs($actor, 'sanctum')->postJson('/api/v1/admin/users', $payload)->assertForbidden();
        $actor->update(['permissions' => ['manage_admins']]);
        $this->postJson('/api/v1/admin/users', $payload)->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'new-admin@example.test']);
    }

    public function test_admin_creation_generates_password_on_server(): void
    {
        $actor = User::factory()->create(['role' => 'admin', 'permissions' => ['manage_admins']]);
        $this->mock(AzureGraphMailService::class, function ($mock) {
            $mock->shouldReceive('sendAdminInviteEmail')->once()->withArgs(
                fn (User $user, string $password) => strlen($password) >= 32
                    && $password !== 'Client-chosen-password-123!' && Hash::check($password, $user->password)
            )->andReturn(true);
        });
        $this->actingAs($actor, 'sanctum')->postJson('/api/v1/admin/users', [
            'name' => 'New Admin', 'email' => 'new-admin@example.test', 'role' => 'admin',
            'password' => 'Client-chosen-password-123!',
        ])->assertOk()->assertJsonMissingPath('data.password');
        $created = User::where('email', 'new-admin@example.test')->firstOrFail();
        $this->assertFalse(Hash::check('Client-chosen-password-123!', $created->password));
        $this->assertTrue($created->force_password_change);
    }

    public function test_admin_lifecycle_actions_require_permission_and_protect_super_admins_and_customers(): void
    {
        $actor = User::factory()->create(['role' => 'admin', 'permissions' => null]);
        $admin = User::factory()->create(['role' => 'admin']);
        $super = User::factory()->create(['role' => 'super_admin']);
        $customer = User::factory()->create(['role' => 'buyer']);
        $this->actingAs($actor, 'sanctum');
        $this->postJson("/api/v1/admin/users/{$admin->id}/resend-credentials")->assertForbidden();
        $this->postJson("/api/v1/admin/users/{$admin->id}/suspend")->assertForbidden();
        $this->postJson("/api/v1/admin/users/{$admin->id}/activate")->assertForbidden();
        $this->deleteJson("/api/v1/admin/users/{$admin->id}")->assertForbidden();
        $actor->update(['permissions' => ['manage_admins']]);
        $this->postJson("/api/v1/admin/users/{$super->id}/resend-credentials")->assertForbidden();
        $this->postJson("/api/v1/admin/users/{$super->id}/suspend")->assertForbidden();
        $this->deleteJson("/api/v1/admin/users/{$super->id}")->assertForbidden();
        $this->deleteJson("/api/v1/admin/users/{$customer->id}")->assertNotFound();
        $this->assertDatabaseHas('users', ['id' => $customer->id]);
    }

    public function test_authorized_admin_can_manage_peer_and_reset_revokes_tokens(): void
    {
        $actor = User::factory()->create(['role' => 'admin', 'permissions' => ['manage_admins']]);
        $target = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $target->createToken('existing');
        $this->mock(AzureGraphMailService::class, function ($mock) {
            $mock->shouldReceive('sendAdminInviteEmail')->once()->andReturn(true);
            $mock->shouldReceive('sendAccountSuspendedEmail')->once()->andReturn(true);
            $mock->shouldReceive('sendAccountReactivatedEmail')->once()->andReturn(true);
        });
        $this->actingAs($actor, 'sanctum')->postJson("/api/v1/admin/users/{$target->id}/resend-credentials")->assertOk();
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->postJson("/api/v1/admin/users/{$target->id}/suspend")->assertOk();
        $this->assertSame('suspended', $target->fresh()->status);
        $this->postJson("/api/v1/admin/users/{$target->id}/activate")->assertOk();
        $this->assertSame('active', $target->fresh()->status);
    }

    public function test_customer_invites_require_permission_and_do_not_reactivate_companies(): void
    {
        $actor = User::factory()->create(['role' => 'admin', 'permissions' => null]);
        $company = Company::create(['name' => 'Suspended', 'domain' => 'suspended.test', 'status' => 'inactive']);
        $payload = ['name' => 'Invited', 'email' => 'invite@suspended.test', 'role' => 'buyer', 'company_id' => $company->id];
        $this->actingAs($actor, 'sanctum')->postJson('/api/v1/admin/customers/invite', $payload)->assertForbidden();
        $actor->update(['permissions' => ['manage_customers']]);
        $this->postJson('/api/v1/admin/customers/invite', $payload)->assertUnprocessable();
        $this->assertSame('inactive', $company->fresh()->status);
        $this->assertDatabaseMissing('users', ['email' => 'invite@suspended.test']);
    }

    public function test_customer_email_and_role_changes_revoke_access_and_require_email_verification(): void
    {
        $actor = User::factory()->create(['role' => 'super_admin']);
        $company = Company::create(['name' => 'Example', 'domain' => 'example.test', 'status' => 'approved']);
        $customer = User::factory()->create(['company_id' => $company->id, 'role' => 'buyer', 'email_verified_at' => now()]);
        $customer->createToken('existing');
        DB::table('email_activation_tokens')->insert(['email' => $customer->email, 'token' => 'old', 'created_at' => now()]);
        DB::table('password_reset_tokens')->insert(['email' => $customer->email, 'token' => 'old', 'created_at' => now()]);

        $this->actingAs($actor, 'sanctum')->putJson("/api/v1/admin/customers/users/{$customer->id}", [
            'name' => 'Updated', 'email' => 'new@example.test', 'role' => 'owner',
        ])->assertOk()->assertJsonPath('data.email_verified_at', null);
        $this->assertSame('owner', $customer->fresh()->role);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertDatabaseCount('email_activation_tokens', 0);
        $this->assertDatabaseCount('password_reset_tokens', 0);
    }

    public function test_customer_edit_with_duplicate_company_domain_does_not_change_the_user(): void
    {
        $actor = User::factory()->create(['role' => 'super_admin']);
        $company = Company::create(['name' => 'Example', 'domain' => 'example.test', 'status' => 'approved']);
        Company::create(['name' => 'Other', 'domain' => 'other.test', 'status' => 'approved']);
        $customer = User::factory()->create(['company_id' => $company->id, 'email_verified_at' => now()]);
        $originalEmail = $customer->email;
        $customer->createToken('existing');

        $this->actingAs($actor, 'sanctum')->putJson("/api/v1/admin/customers/users/{$customer->id}", [
            'name' => 'Updated', 'email' => 'new@example.test', 'company_domain' => 'other.test',
        ])->assertUnprocessable();
        $this->assertSame($originalEmail, $customer->fresh()->email);
        $this->assertNotNull($customer->fresh()->email_verified_at);
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_customer_role_change_revokes_sessions_without_clearing_email_verification(): void
    {
        $actor = User::factory()->create(['role' => 'super_admin']);
        $customer = User::factory()->create(['role' => 'buyer', 'email_verified_at' => now()]);
        $customer->createToken('existing');
        $this->actingAs($actor, 'sanctum')->putJson("/api/v1/admin/customers/users/{$customer->id}", [
            'name' => $customer->name, 'email' => $customer->email, 'role' => 'owner',
        ])->assertOk();
        $this->assertSame('owner', $customer->fresh()->role);
        $this->assertNotNull($customer->fresh()->email_verified_at);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_customer_invitation_requires_explicit_company_and_email_confirmation(): void
    {
        $actor = User::factory()->create(['role' => 'admin', 'permissions' => ['manage_customers']]);
        $company = Company::create(['name' => 'Selected Company', 'domain' => 'selected.test', 'status' => 'approved']);
        Company::create(['name' => 'Email Domain Company', 'domain' => 'domain.test', 'status' => 'approved']);
        $activationToken = null;
        $this->mock(AzureGraphMailService::class, function ($mock) use (&$activationToken) {
            $mock->shouldReceive('sendActivationEmail')->once()->withArgs(function ($email, $name, $url) use (&$activationToken) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
                $activationToken = $query['token'] ?? null;
                return $email === 'invited@domain.test' && $query['email'] === $email;
            })->andReturn(true);
        });
        $payload = ['name' => 'Invited', 'email' => 'invited@domain.test', 'role' => 'buyer'];
        $this->actingAs($actor, 'sanctum');
        $this->postJson('/api/v1/admin/customers/invite', $payload)->assertUnprocessable();
        $this->assertDatabaseMissing('users', ['email' => 'invited@domain.test']);
        $this->postJson('/api/v1/admin/customers/invite', $payload + ['company_id' => $company->id])
            ->assertCreated()->assertJsonPath('data.company_id', $company->id)->assertJsonMissingPath('data.password');
        $customer = User::where('email', 'invited@domain.test')->firstOrFail();
        $this->assertNull($customer->email_verified_at);
        $this->assertSame('buyer', $customer->role);
        $this->assertTrue(Hash::check($activationToken, DB::table('email_activation_tokens')->where('email', $customer->email)->value('token')));
        $this->getJson('/api/v1/auth/activate?email=invited%40domain.test&token='.$activationToken)->assertStatus(405);
        $this->assertNull($customer->fresh()->email_verified_at);
        $this->postJson('/api/v1/auth/activate', [
            'email' => $customer->email, 'token' => $activationToken,
            'password' => 'New-Test-password-123!', 'password_confirmation' => 'New-Test-password-123!',
        ])->assertOk();
        $this->assertNotNull($customer->fresh()->email_verified_at);
        $this->assertSame($company->id, $customer->fresh()->company_id);
        $this->assertTrue(Hash::check('New-Test-password-123!', $customer->fresh()->password));
    }

    public function test_customer_invitation_creates_only_a_pending_new_company(): void
    {
        $actor = User::factory()->create(['role' => 'super_admin']);
        $this->mock(AzureGraphMailService::class, fn ($mock) => $mock->shouldReceive('sendActivationEmail')->once()->andReturn(true));
        $this->actingAs($actor, 'sanctum')->postJson('/api/v1/admin/customers/invite', [
            'name' => 'Invited', 'email' => 'invite@gmail.com', 'new_company_name' => 'New Company',
        ])->assertCreated()->assertJsonPath('data.company.status', 'pending');
        $customer = User::where('email', 'invite@gmail.com')->firstOrFail();
        $this->assertNull($customer->email_verified_at);
        $this->assertNull($customer->company->domain);
        $this->assertSame('buyer', $customer->role);
    }

    public function test_resending_invitation_does_not_change_a_verified_account(): void
    {
        $actor = User::factory()->create(['role' => 'super_admin']);
        $customer = User::factory()->create(['role' => 'buyer', 'email_verified_at' => now()]);
        $password = $customer->password;
        $customer->createToken('existing');
        $this->mock(AzureGraphMailService::class, fn ($mock) => $mock->shouldNotReceive('sendActivationEmail'));
        $this->actingAs($actor, 'sanctum')->postJson('/api/v1/admin/customers/resend-invite', [
            'user_id' => $customer->id,
        ])->assertUnprocessable();
        $this->assertSame($password, $customer->fresh()->password);
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_resending_unverified_invitation_replaces_the_token(): void
    {
        $actor = User::factory()->create(['role' => 'super_admin']);
        $customer = User::factory()->create(['role' => 'buyer', 'email_verified_at' => null]);
        DB::table('email_activation_tokens')->insert([
            'email' => $customer->email, 'token' => Hash::make('old-token'), 'created_at' => now(),
        ]);
        $newToken = null;
        $this->mock(AzureGraphMailService::class, function ($mock) use (&$newToken) {
            $mock->shouldReceive('sendActivationEmail')->once()->withArgs(function ($email, $name, $url) use (&$newToken) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
                $newToken = $query['token'];
                return true;
            })->andReturn(true);
        });
        $this->actingAs($actor, 'sanctum')->postJson('/api/v1/admin/customers/resend-invite', [
            'user_id' => $customer->id,
        ])->assertOk();
        $storedToken = DB::table('email_activation_tokens')->where('email', $customer->email)->value('token');
        $this->assertTrue(Hash::check($newToken, $storedToken));
        $this->assertFalse(Hash::check('old-token', $storedToken));
    }

    public function test_company_approval_does_not_activate_associated_users(): void
    {
        $actor = User::factory()->create(['role' => 'super_admin']);
        $company = Company::create(['name' => 'Example', 'domain' => 'example.test', 'status' => 'pending']);
        $pending = User::factory()->create(['company_id' => $company->id, 'status' => 'pending']);
        $suspended = User::factory()->create(['company_id' => $company->id, 'status' => 'suspended']);
        $this->mock(AzureGraphMailService::class, fn ($mock) => $mock->shouldNotReceive('sendAccountApprovedEmail'));

        $this->actingAs($actor, 'sanctum')->postJson("/api/v1/admin/customers/{$company->id}/approve")->assertOk();
        $this->assertSame('approved', $company->fresh()->status);
        $this->assertSame('pending', $pending->fresh()->status);
        $this->assertSame('suspended', $suspended->fresh()->status);

        $company->update(['status' => 'inactive']);
        $this->postJson("/api/v1/admin/customers/{$company->id}/approve")->assertUnprocessable();
        $this->assertSame('inactive', $company->fresh()->status);
    }

    public function test_individual_approval_does_not_approve_the_company(): void
    {
        $actor = User::factory()->create(['role' => 'super_admin']);
        $company = Company::create(['name' => 'Example', 'domain' => 'example.test', 'status' => 'pending']);
        $target = User::factory()->create(['company_id' => $company->id, 'status' => 'pending', 'email_verified_at' => null]);
        $this->mock(AzureGraphMailService::class, fn ($mock) => $mock->shouldReceive('sendAccountApprovedEmail')->once()->andReturn(true));

        $this->actingAs($actor, 'sanctum')->postJson("/api/v1/admin/customers/users/{$target->id}/approve")
            ->assertOk()->assertJsonPath('data.company_status', 'pending');
        $this->assertSame('active', $target->fresh()->status);
        $this->assertNull($target->fresh()->email_verified_at);
        $this->assertSame('pending', $company->fresh()->status);
    }

    public function test_customer_approvals_require_customer_management_permission(): void
    {
        $actor = User::factory()->create(['role' => 'admin', 'permissions' => ['manage_orders']]);
        $company = Company::create(['name' => 'Example', 'domain' => 'example.test', 'status' => 'pending']);
        $target = User::factory()->create(['company_id' => $company->id, 'status' => 'pending']);

        $this->actingAs($actor, 'sanctum');
        $this->postJson("/api/v1/admin/customers/{$company->id}/approve")->assertForbidden();
        $this->postJson("/api/v1/admin/customers/users/{$target->id}/approve")->assertForbidden();
        $this->postJson('/api/v1/admin/customers/bulk-approve', ['user_ids' => [$target->id]])->assertForbidden();
        $this->assertSame('pending', $company->fresh()->status);
        $this->assertSame('pending', $target->fresh()->status);
        $actor->update(['permissions' => null]);
        $this->getJson('/api/v1/admin/customer-companies')->assertForbidden();
        $this->postJson("/api/v1/admin/customers/users/{$target->id}/approve")->assertForbidden();
        $this->postJson('/api/v1/admin/customers/bulk-suspend', ['user_ids' => [$target->id], 'action' => 'activate'])->assertForbidden();
        $this->putJson("/api/v1/admin/customers/users/{$target->id}", [
            'name' => $target->name, 'email' => $target->email, 'status' => 'active',
        ])->assertForbidden();
    }

    public function test_membership_review_requires_explicit_company_selection(): void
    {
        $actor = User::factory()->create(['role' => 'admin', 'permissions' => ['manage_customers']]);
        $company = Company::create(['name' => 'Example', 'domain' => 'example.test', 'status' => 'approved']);
        $target = User::factory()->create(['company_id' => null, 'status' => 'pending', 'role' => 'buyer']);
        DB::table('company_membership_requests')->insert([
            'user_id' => $target->id, 'company_name' => 'Example', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->mock(AzureGraphMailService::class, fn ($mock) => $mock->shouldReceive('sendAccountApprovedEmail')->once()->andReturn(true));

        $this->actingAs($actor, 'sanctum');
        $this->getJson('/api/v1/admin/customers?search=Example')->assertOk()
            ->assertJsonPath('data.0.membership_request.company_name', 'Example');
        $this->getJson('/api/v1/admin/customer-companies?search=Example')->assertOk()
            ->assertJsonPath('data.0.id', $company->id);
        $this->postJson("/api/v1/admin/customers/users/{$target->id}/approve")->assertUnprocessable();
        $this->postJson("/api/v1/admin/customers/users/{$target->id}/approve", ['company_id' => $company->id])
            ->assertOk()->assertJsonPath('data.company.id', $company->id);
        $this->assertSame($company->id, $target->fresh()->company_id);
        $this->assertSame('buyer', $target->fresh()->role);
        $this->assertDatabaseHas('company_membership_requests', [
            'user_id' => $target->id, 'reviewed_by' => $actor->id, 'approved_company_id' => $company->id,
        ]);
        $this->assertNotNull(DB::table('company_membership_requests')->where('user_id', $target->id)->value('reviewed_at'));
    }

    public function test_membership_review_creates_a_separately_pending_company(): void
    {
        $actor = User::factory()->create(['role' => 'super_admin']);
        $target = User::factory()->create(['company_id' => null, 'status' => 'pending']);
        DB::table('company_membership_requests')->insert([
            'user_id' => $target->id, 'company_name' => 'New Company', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->mock(AzureGraphMailService::class, fn ($mock) => $mock->shouldReceive('sendAccountApprovedEmail')->once()->andReturn(true));

        $this->actingAs($actor, 'sanctum')->postJson("/api/v1/admin/customers/users/{$target->id}/approve", [
            'new_company_name' => 'New Company',
        ])->assertOk()->assertJsonPath('data.company_status', 'pending');
        $company = $target->fresh()->company;
        $this->assertNull($company->domain);
        $this->assertSame('pending', $company->status);
        $this->postJson("/api/v1/admin/customers/{$company->id}/approve")->assertOk();
        $this->assertSame('approved', $company->fresh()->status);
    }

    public function test_membership_review_rejects_suspended_companies_and_conflicting_selection(): void
    {
        $actor = User::factory()->create(['role' => 'super_admin']);
        $company = Company::create(['name' => 'Suspended', 'domain' => 'suspended.test', 'status' => 'inactive']);
        $target = User::factory()->create(['company_id' => null, 'status' => 'pending']);
        $this->actingAs($actor, 'sanctum');
        $this->postJson("/api/v1/admin/customers/users/{$target->id}/approve", ['company_id' => $company->id])->assertUnprocessable();
        $this->postJson("/api/v1/admin/customers/users/{$target->id}/approve", [
            'company_id' => $company->id, 'new_company_name' => 'Another',
        ])->assertUnprocessable();
        $this->assertNull($target->fresh()->company_id);
        $this->assertSame('pending', $target->fresh()->status);
    }

    public function test_bulk_approval_is_individual_and_rejects_mixed_ineligible_users(): void
    {
        $actor = User::factory()->create(['role' => 'super_admin']);
        $company = Company::create(['name' => 'Example', 'domain' => 'example.test', 'status' => 'pending']);
        $pending = User::factory()->create(['company_id' => $company->id, 'status' => 'pending']);
        $suspended = User::factory()->create(['company_id' => $company->id, 'status' => 'suspended']);
        $this->mock(AzureGraphMailService::class, fn ($mock) => $mock->shouldReceive('sendAccountApprovedEmail')->once()->andReturn(true));

        $this->actingAs($actor, 'sanctum')->postJson('/api/v1/admin/customers/bulk-approve', [
            'user_ids' => [$pending->id, $suspended->id],
        ])->assertUnprocessable();
        $this->assertSame('pending', $pending->fresh()->status);
        $this->assertSame('suspended', $suspended->fresh()->status);

        $this->postJson('/api/v1/admin/customers/bulk-approve', ['user_ids' => [$pending->id]])->assertOk();
        $this->assertSame('active', $pending->fresh()->status);
        $this->assertSame('pending', $company->fresh()->status);
    }

    public function test_bulk_approval_rejects_accounts_of_suspended_companies(): void
    {
        $actor = User::factory()->create(['role' => 'super_admin']);
        $company = Company::create(['name' => 'Suspended', 'domain' => 'suspended.test', 'status' => 'inactive']);
        $target = User::factory()->create(['company_id' => $company->id, 'status' => 'pending']);
        $this->actingAs($actor, 'sanctum')->postJson('/api/v1/admin/customers/bulk-approve', [
            'user_ids' => [$target->id],
        ])->assertUnprocessable();
        $this->assertSame('pending', $target->fresh()->status);
    }

    public function test_bulk_company_approval_does_not_approve_users(): void
    {
        $actor = User::factory()->create(['role' => 'super_admin']);
        $company = Company::create(['name' => 'Example', 'domain' => 'example.test', 'status' => 'pending']);
        $target = User::factory()->create(['company_id' => $company->id, 'status' => 'pending']);
        $this->mock(AzureGraphMailService::class, fn ($mock) => $mock->shouldNotReceive('sendAccountApprovedEmail'));

        $this->actingAs($actor, 'sanctum')->postJson('/api/v1/admin/customers/bulk-approve', [
            'company_ids' => [$company->id],
        ])->assertOk();
        $this->assertSame('approved', $company->fresh()->status);
        $this->assertSame('pending', $target->fresh()->status);
    }

    public function test_individual_approval_rejects_unassigned_and_suspended_users(): void
    {
        $actor = User::factory()->create(['role' => 'super_admin']);
        $company = Company::create(['name' => 'Example', 'domain' => 'example.test', 'status' => 'approved']);
        $unassigned = User::factory()->create(['company_id' => null, 'status' => 'pending']);
        $suspended = User::factory()->create(['company_id' => $company->id, 'status' => 'suspended']);

        $this->actingAs($actor, 'sanctum');
        $this->postJson("/api/v1/admin/customers/users/{$unassigned->id}/approve")->assertUnprocessable();
        $this->postJson("/api/v1/admin/customers/users/{$suspended->id}/approve")->assertUnprocessable();
        $this->assertSame('pending', $unassigned->fresh()->status);
        $this->assertSame('suspended', $suspended->fresh()->status);
    }

    public function test_pending_approvals_cannot_be_bypassed_by_edit_or_reactivation(): void
    {
        $actor = User::factory()->create(['role' => 'super_admin']);
        $company = Company::create(['name' => 'Pending', 'domain' => 'pending.test', 'status' => 'pending']);
        $target = User::factory()->create(['company_id' => $company->id, 'status' => 'pending']);
        $this->actingAs($actor, 'sanctum');

        $this->putJson("/api/v1/admin/customers/users/{$target->id}", [
            'name' => $target->name, 'email' => $target->email, 'status' => 'active',
        ])->assertUnprocessable();
        $this->postJson('/api/v1/admin/customers/bulk-suspend', ['user_ids' => [$target->id], 'action' => 'activate'])->assertUnprocessable();
        $this->postJson('/api/v1/admin/customers/bulk-suspend', ['company_ids' => [$company->id], 'action' => 'activate'])->assertUnprocessable();
        $this->assertSame('pending', $target->fresh()->status);
        $this->assertSame('pending', $company->fresh()->status);
    }

    public function test_company_suspension_and_reactivation_preserve_individual_statuses(): void
    {
        $actor = User::factory()->create(['role' => 'super_admin']);
        $company = Company::create(['name' => 'Example', 'domain' => 'example.test', 'status' => 'approved']);
        $active = User::factory()->create(['company_id' => $company->id, 'status' => 'active']);
        $pending = User::factory()->create(['company_id' => $company->id, 'status' => 'pending']);
        $suspended = User::factory()->create(['company_id' => $company->id, 'status' => 'suspended']);
        $active->createToken('existing');
        $this->actingAs($actor, 'sanctum');

        $this->postJson('/api/v1/admin/customers/bulk-suspend', ['company_ids' => [$company->id], 'action' => 'suspend'])->assertOk();
        $this->assertSame('inactive', $company->fresh()->status);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->postJson('/api/v1/admin/customers/bulk-suspend', ['company_ids' => [$company->id], 'action' => 'activate'])->assertOk();
        $this->assertSame('approved', $company->fresh()->status);
        $this->assertSame('active', $active->fresh()->status);
        $this->assertSame('pending', $pending->fresh()->status);
        $this->assertSame('suspended', $suspended->fresh()->status);
    }

    public function test_nullable_company_domain_migration_preserves_existing_unique_domains(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('domain')->nullable(false)->change();
        });
        $migration = require database_path('migrations/2026_12_28_000002_allow_companies_without_domain.php');
        $migration->up();
        Company::create(['name' => 'First', 'domain' => null, 'status' => 'pending']);
        Company::create(['name' => 'Second', 'domain' => null, 'status' => 'pending']);
        Company::create(['name' => 'Named', 'domain' => 'named.test', 'status' => 'pending']);
        $this->assertDatabaseCount('companies', 3);

        try {
            $migration->down();
            $this->fail('Rollback must reject companies without a domain.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('companies without domains', $exception->getMessage());
        }
        $this->expectException(\Illuminate\Database\QueryException::class);
        Company::create(['name' => 'Duplicate', 'domain' => 'named.test', 'status' => 'pending']);
    }

    public function test_profile_update_excludes_secrets_and_invalidates_old_email_access(): void
    {
        $actor = User::factory()->create(['role' => 'super_admin']);
        $target = User::factory()->create(['role' => 'admin']);
        $target->createToken('existing');
        DB::table('password_reset_tokens')->insert(['email' => $target->email, 'token' => 'old', 'created_at' => now()]);
        $this->actingAs($actor, 'sanctum')->putJson("/api/v1/admin/accounts/{$target->id}", [
            'name' => 'Updated Admin', 'email' => 'updated@example.com', 'phone' => '555-0100', 'role' => 'super_admin',
        ])->assertOk()->assertJsonPath('data.name', 'Updated Admin')->assertJsonPath('data.role', 'admin')
            ->assertJsonPath('data.email_verified_at', null)->assertJsonMissingPath('data.password')->assertJsonMissingPath('data.remember_token');
        $this->assertDatabaseCount('password_reset_tokens', 0);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->putJson("/api/v1/admin/accounts/{$target->id}", ['name' => 'Duplicate', 'email' => $actor->email])->assertUnprocessable();
    }

    public function test_reset_email_contains_valid_token_without_changing_password_and_is_throttled(): void
    {
        $actor = User::factory()->create(['role' => 'super_admin']);
        $target = User::factory()->create(['role' => 'admin']);
        $password = $target->password;
        $this->mock(AzureGraphMailService::class, function ($mock) use ($target) {
            $mock->shouldReceive('sendPasswordResetEmail')->once()->withArgs(function ($email, $name, $url) use ($target) {
                parse_str(parse_url($url, PHP_URL_QUERY), $query);
                $record = DB::table('password_reset_tokens')->where('email', $email)->first();
                return $email === $target->email && $query['email'] === $email && Hash::check($query['token'], $record->token);
            })->andReturn(true);
        });
        $this->actingAs($actor, 'sanctum')->postJson("/api/v1/admin/accounts/{$target->id}/reset-password")
            ->assertOk()->assertJsonMissingPath('token');
        $this->assertSame($password, $target->fresh()->password);
        $this->postJson("/api/v1/admin/accounts/{$target->id}/reset-password")->assertStatus(429);
    }

    public function test_mail_failure_is_reported_and_token_removed(): void
    {
        $actor = User::factory()->create(['role' => 'super_admin']);
        $target = User::factory()->create();
        $this->mock(AzureGraphMailService::class, fn ($mock) => $mock->shouldReceive('sendPasswordResetEmail')->once()->andReturn(false));
        $this->actingAs($actor, 'sanctum')->postJson("/api/v1/admin/accounts/{$target->id}/reset-password")->assertStatus(502);
        $this->assertDatabaseCount('password_reset_tokens', 0);
    }

    public function test_expired_reset_is_rejected_and_valid_reset_clears_temporary_password_requirement(): void
    {
        $target = User::factory()->create(['force_password_change' => true, 'temp_password_expires_at' => now()->addHour()]);
        DB::table('password_reset_tokens')->insert(['email' => $target->email, 'token' => Hash::make('test-token'), 'created_at' => now()->subMinutes(61)]);
        $payload = ['email' => $target->email, 'token' => 'test-token', 'password' => 'Secure-Test-934!x', 'password_confirmation' => 'Secure-Test-934!x'];
        $this->postJson('/api/v1/auth/reset-password', $payload)->assertUnprocessable();
        DB::table('password_reset_tokens')->insert(['email' => $target->email, 'token' => Hash::make('test-token'), 'created_at' => now()]);
        $this->postJson('/api/v1/auth/reset-password', $payload)->assertOk();
        $this->assertFalse($target->fresh()->force_password_change);
        $this->assertNull($target->fresh()->temp_password_expires_at);
        $this->postJson('/api/v1/auth/reset-password', $payload)->assertUnprocessable();
    }
}
