<?php

namespace Tests\Feature;

use App\Models\EmailPreference;
use App\Models\AppSetting;
use App\Models\SuppressionEvent;
use App\Models\User;
use App\Http\Middleware\EnsureUserIsActive;
use App\Services\UserEmailPreferenceService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EmailPreferenceLifecycleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('phone')->nullable();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('role')->default('customer');
            $table->string('status')->default('active');
            $table->timestamp('email_verified_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });
        $migration = require database_path('migrations/2026_12_28_000003_create_security_events_table.php');
        $migration->up();
        $migration = require database_path('migrations/2026_12_28_000004_add_security_event_subject_fields.php');
        $migration->up();

        Schema::create('email_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique();
            $table->boolean('transactional_enabled')->default(true);
            $table->boolean('notification_email_enabled')->default(true);
            $table->boolean('quotes_notifications_enabled')->default(true);
            $table->boolean('orders_notifications_enabled')->default(true);
            $table->boolean('invoices_notifications_enabled')->default(true);
            $table->boolean('marketing_enabled')->default(true);
            $table->boolean('ai_marketing_enabled')->default(false);
            $table->timestamp('ai_marketing_consent_at')->nullable();
            $table->boolean('price_alerts_enabled')->default(true);
            $table->boolean('cart_reminders_enabled')->default(true);
            $table->boolean('browse_reminders_enabled')->default(true);
            $table->string('timezone', 64)->nullable();
            $table->unsignedSmallInteger('quiet_hours_start')->nullable();
            $table->unsignedSmallInteger('quiet_hours_end')->nullable();
            $table->timestamps();
        });

        Schema::create('suppression_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->string('email', 320)->nullable();
            $table->string('event_type', 32);
            $table->string('channel', 16)->default('email');
            $table->string('reason', 96)->nullable();
            $table->string('source', 64)->default('system');
            $table->json('metadata')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();
        });

        Schema::create('unsubscribe_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->string('email', 320)->nullable();
            $table->char('token_hash', 64)->unique();
            $table->string('scope', 32)->default('marketing');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('used_at')->nullable();
            $table->string('last_used_ip', 45)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('app_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });
    }

    public function test_authenticated_user_can_read_and_update_email_preferences(): void
    {
        $this->withoutMiddleware(EnsureUserIsActive::class);

        $user = User::query()->create([
            'name' => 'Lifecycle User',
            'email' => 'lifecycle@example.com',
            'password' => 'password1234',
            'status' => 'active',
            'role' => 'customer',
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/behavior/email-preferences')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.marketing_enabled', true)
            ->assertJsonPath('data.ai_marketing_enabled', false)
            ->assertJsonPath('data.price_alerts_enabled', true)
            ->assertJsonPath('data.cart_reminders_enabled', true)
            ->assertJsonPath('data.browse_reminders_enabled', true);

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/behavior/email-preferences', [
                'marketing_enabled' => false,
                'ai_marketing_enabled' => true,
                'price_alerts_enabled' => false,
                'browse_reminders_enabled' => false,
                'timezone' => 'UTC',
                'quiet_hours_start' => 1320,
                'quiet_hours_end' => 420,
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.marketing_enabled', false)
            ->assertJsonPath('data.ai_marketing_enabled', false)
            ->assertJsonPath('data.price_alerts_enabled', false)
            ->assertJsonPath('data.browse_reminders_enabled', false)
            ->assertJsonPath('data.timezone', 'UTC')
            ->assertJsonPath('data.quiet_hours_start', 1320)
            ->assertJsonPath('data.quiet_hours_end', 420);

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/behavior/email-preferences', [
                'marketing_enabled' => true,
                'ai_marketing_enabled' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.ai_marketing_enabled', true);

        $this->assertNotNull(EmailPreference::query()->where('user_id', $user->id)->value('ai_marketing_consent_at'));
        $this->assertDatabaseHas(EmailPreference::class, [
            'user_id' => $user->id,
            'marketing_enabled' => 1,
            'ai_marketing_enabled' => 1,
            'price_alerts_enabled' => 0,
            'browse_reminders_enabled' => 0,
            'timezone' => 'UTC',
            'quiet_hours_start' => 1320,
            'quiet_hours_end' => 420,
        ]);

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/behavior/email-preferences', ['ai_marketing_enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.ai_marketing_enabled', false);
        $this->assertDatabaseHas('suppression_events', [
            'user_id' => $user->id,
            'event_type' => 'unsubscribe',
            'reason' => 'ai_marketing_opt_out',
        ]);
    }

    public function test_public_unsubscribe_records_only_sanitized_security_events(): void
    {
        $user = User::query()->create([
            'name' => 'Lifecycle User',
            'email' => 'lifecycle@example.com',
            'password' => 'password1234',
            'status' => 'active',
            'role' => 'customer',
        ]);
        DB::table('unsubscribe_tokens')->insert([
            'user_id' => $user->id,
            'email' => $user->email,
            'token_hash' => hash('sha256', 'synthetic-unsubscribe-token'),
            'scope' => 'marketing',
            'expires_at' => now()->addDay(),
            'used_at' => null,
            'last_used_ip' => null,
            'metadata' => json_encode([]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->postJson('/api/v1/behavior/unsubscribe/synthetic-unsubscribe-token')
            ->assertOk()->assertJsonPath('success', true);

        $this->assertDatabaseHas('security_events', [
            'event_type' => 'email_unsubscribe.attempted',
            'outcome' => 'attempt',
        ]);
        $this->assertDatabaseHas('security_events', [
            'event_type' => 'email_unsubscribe.succeeded',
            'outcome' => 'success',
            'actor_id' => $user->id,
            'account_hash' => app(\App\Services\SecurityEventRecorder::class)->accountHash($user->email),
        ]);
        $this->assertDatabaseMissing('security_events', ['account_hash' => $user->email]);
    }

    public function test_unsubscribe_throttle_is_recorded(): void
    {
        config(['security.email_unsubscribe.source_per_minute' => 1]);

        $this->postJson('/api/v1/behavior/unsubscribe/invalid-token')->assertNotFound();
        $this->postJson('/api/v1/behavior/unsubscribe/invalid-token')->assertTooManyRequests();

        $this->assertDatabaseHas('security_events', [
            'event_type' => 'throttle.email_unsubscribe',
            'outcome' => 'blocked',
        ]);
    }

    public function test_graph_refreshes_rejected_tokens_and_never_retries_accepted_mail(): void
    {
        \Illuminate\Support\Facades\Cache::flush();
        config(['services.azure.tenant_id' => 'test-tenant', 'services.azure.client_id' => 'test-client',
            'services.azure.client_secret' => 'test-only-secret', 'services.azure.from_email' => 'sender@example.com']);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake([
            'login.microsoftonline.com/*' => \Illuminate\Support\Facades\Http::sequence()
                ->push(['access_token' => 'expired-token', 'expires_in' => 3600])
                ->push(['access_token' => 'new-token', 'expires_in' => 3600]),
            'graph.microsoft.com/*' => \Illuminate\Support\Facades\Http::sequence()
                ->push(['error' => ['code' => 'InvalidAuthenticationToken']], 401)->push([], 202),
        ]);
        $this->assertTrue(app(\App\Services\AzureGraphMailService::class)->sendTestEmail('recipient@example.test'));
        \Illuminate\Support\Facades\Http::assertSentCount(4);
        $this->assertTrue(AppSetting::getValue('lifecycle.mail.last_delivery')['accepted']);
    }

    public function test_graph_provider_failures_are_visible_and_missing_config_does_not_send(): void
    {
        \Illuminate\Support\Facades\Cache::flush();
        config(['services.azure.tenant_id' => 'test-tenant', 'services.azure.client_id' => 'test-client',
            'services.azure.client_secret' => 'test-only-secret', 'services.azure.from_email' => 'sender@example.com']);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake([
            'login.microsoftonline.com/*' => \Illuminate\Support\Facades\Http::response(['access_token' => 'token', 'expires_in' => 3600]),
            'graph.microsoft.com/*' => \Illuminate\Support\Facades\Http::response(['error' => ['code' => 'ErrorAccessDenied']], 403),
        ]);
        $mailer = app(\App\Services\AzureGraphMailService::class);
        $this->assertFalse($mailer->sendTestEmail('recipient@example.com'));
        \Illuminate\Support\Facades\Http::assertSentCount(2);
        $this->assertSame('ErrorAccessDenied', AppSetting::getValue('lifecycle.mail.last_delivery')['provider_code']);
        config(['services.azure.client_secret' => '']);
        $this->assertSame(['client_secret'], $mailer->configurationHealth()['missing_fields']);
        $this->assertFalse($mailer->sendTestEmail('recipient@example.com'));
        \Illuminate\Support\Facades\Http::assertSentCount(2);
    }

    public function test_search_campaign_matches_real_interest_skips_purchases_and_is_acceptance_idempotent(): void
    {
        $this->createSearchCampaignTables();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-10-12 12:00:00'));
        $user = User::create(['name' => 'Buyer', 'email' => 'search@example.com', 'password' => 'password', 'status' => 'active']);
        \DB::table('products')->insert([
            ['id' => 1, 'tdsynnex_sku_no' => '9001', 'product_name' => 'Business laptop', 'mfg_part_no' => 'LP-1', 'base_price' => 100, 'is_available' => true, 'is_discontinued' => false, 'quantity' => 10],
            ['id' => 2, 'tdsynnex_sku_no' => '9002', 'product_name' => 'Purchased laptop', 'mfg_part_no' => 'LP-2', 'base_price' => 100, 'is_available' => true, 'is_discontinued' => false, 'quantity' => 10],
            ['id' => 3, 'tdsynnex_sku_no' => '9003', 'product_name' => 'Unrelated printer', 'mfg_part_no' => 'PR-1', 'base_price' => 100, 'is_available' => true, 'is_discontinued' => false, 'quantity' => 10],
        ]);
        \App\Models\SearchProfile::create(['identity_key' => 'user:'.$user->id, 'user_id' => $user->id,
            'terms' => [['term' => 'laptop', 'termKey' => 'laptop', 'lastSearched' => now()->subDays(2)->toISOString()]]]);
        \DB::table('orders')->insert(['user_id' => $user->id, 'status' => 'confirmed',
            'items' => json_encode([['productId' => '9002']]), 'created_at' => now()->subDay()]);
        $mailer = \Mockery::mock(\App\Services\AzureGraphMailService::class);
        $mailer->shouldReceive('canFeatureProductInMarketing')->andReturn(true);
        $mailer->shouldReceive('sendSearchReminderEmail')->once()->withArgs(function ($recipient, $term, $products) use ($user) {
            return $recipient->id === $user->id && $term === 'laptop' && count($products) === 1 && $products[0]->id === 1;
        })->andReturn(false);
        $job = new \App\Jobs\ProcessReminderSubscriptionsJob;
        $preferences = app(UserEmailPreferenceService::class);
        $job->handle($mailer, $preferences);
        $this->assertSame(1, AppSetting::getValue('lifecycle.reminders.last_metrics')['delivery_failed']);
        $this->assertSame(0, SuppressionEvent::count());
        $accepted = \Mockery::mock(\App\Services\AzureGraphMailService::class);
        $accepted->shouldReceive('canFeatureProductInMarketing')->andReturn(true);
        $accepted->shouldReceive('sendSearchReminderEmail')->once()->andReturn(true);
        $job->handle($accepted, $preferences);
        $job->handle($accepted, $preferences);
        $this->assertSame(2, SuppressionEvent::count());
        $this->assertSame(0, AppSetting::getValue('lifecycle.reminders.last_metrics')['search_sent']);
        $this->travel(1)->days();
        EmailPreference::where('user_id', $user->id)->update(['browse_reminders_enabled' => false]);
        $job->handle($accepted, $preferences);
        $this->assertSame(2, SuppressionEvent::count());
    }

    private function createSearchCampaignTables(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('tdsynnex_sku_no');
            $table->unsignedBigInteger('tdsynnex_product_id')->nullable();
            $table->string('product_name');
            $table->string('mfg_part_no');
            $table->decimal('base_price');
            $table->boolean('is_available');
            $table->boolean('is_discontinued');
            $table->integer('quantity');
            $table->json('images')->nullable();
            $table->string('manufacturer')->nullable();
            $table->unsignedBigInteger('category_id')->nullable();
            $table->integer('storefront_score')->default(0);
            $table->timestamps();
        });
        Schema::create('search_profiles', function (Blueprint $table) {
            $table->id();
            $table->string('identity_key')->unique();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->json('terms');
            $table->timestamps();
        });
        Schema::create('reminder_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_active')->default(true);
            $table->string('trigger_type');
            $table->string('channel')->default('email');
            $table->string('identity_key')->nullable();
            $table->unsignedInteger('delay_minutes')->default(1440);
            $table->unsignedInteger('cooldown_minutes')->default(1440);
            $table->timestamp('last_notified_at')->nullable();
            $table->json('metadata')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->timestamps();
        });
        Schema::create('user_cart_snapshots', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->json('items');
            $table->string('identity_key')->nullable();
            $table->timestamp('last_synced_at')->nullable();
        });
        Schema::create('user_product_views', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('product_id');
            $table->string('identity_key');
            $table->timestamp('viewed_at');
            $table->timestamps();
        });
        foreach (['quotes', 'orders'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->string('status');
                $table->json('items');
                $table->timestamps();
            });
        }
    }

    public function test_graph_token_cache_obeys_provider_expiry_and_search_email_has_working_links(): void
    {
        \Illuminate\Support\Facades\Cache::flush();
        config(['services.azure.tenant_id' => 'test-tenant', 'services.azure.client_id' => 'test-client',
            'services.azure.client_secret' => 'test-only-secret', 'services.azure.from_email' => 'sender@example.com']);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake([
            'login.microsoftonline.com/*' => \Illuminate\Support\Facades\Http::response(['access_token' => 'short-token', 'expires_in' => 120]),
            'graph.microsoft.com/*' => \Illuminate\Support\Facades\Http::response([], 202),
        ]);
        $user = User::create(['name' => 'Buyer', 'email' => 'links@example.com', 'password' => 'password']);
        $product = new \App\Models\Product(['product_name' => 'Laptop', 'tdsynnex_sku_no' => '9001',
            'base_price' => 100, 'images' => ['https://images.example.com/images/products/laptop.jpg']]);
        $product->id = 101;
        $mailer = app(\App\Services\AzureGraphMailService::class);
        $this->assertTrue($mailer->sendSearchReminderEmail($user, 'laptop', [$product]));
        \Illuminate\Support\Facades\Http::assertSent(function ($request) {
            if (!str_contains($request->url(), 'graph.microsoft.com')) {
                return false;
            }
            $html = $request['message']['body']['content'];
            return str_contains($html, '/products/9001') && !str_contains($html, '/products/101')
                && str_contains($html, '/images/products/laptop.jpg')
                && !str_contains($html, '/store/store/') && str_contains($html, 'unsubscribe');
        });
        $this->assertTrue($mailer->sendTestEmail('recipient@example.com'));
        \Illuminate\Support\Facades\Http::assertSentCount(3);
        $this->travel(61)->seconds();
        $this->assertTrue($mailer->sendTestEmail('recipient@example.com'));
        \Illuminate\Support\Facades\Http::assertSentCount(5);
    }

    private function fakePromotionalTransport(): void
    {
        \Illuminate\Support\Facades\Cache::flush();
        config(['services.azure.tenant_id' => 'test-tenant', 'services.azure.client_id' => 'test-client',
            'services.azure.client_secret' => 'test-only-secret', 'services.azure.from_email' => 'sender@example.com']);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake([
            'login.microsoftonline.com/*' => \Illuminate\Support\Facades\Http::response(['access_token' => 'token', 'expires_in' => 3600]),
            'graph.microsoft.com/*' => \Illuminate\Support\Facades\Http::response([], 202),
        ]);
    }

    public function test_every_promotional_channel_includes_the_saved_product_photo(): void
    {
        $this->createSearchCampaignTables();
        $this->fakePromotionalTransport();
        $user = User::create(['name' => 'Buyer', 'email' => 'photos@example.com', 'password' => 'password']);
        $photo = 'https://images.example.com/verified-workstation.jpg';
        $product = \App\Models\Product::create(['tdsynnex_sku_no' => '9001', 'product_name' => 'Workstation',
            'mfg_part_no' => 'MODEL-1', 'base_price' => 100, 'quantity' => 4, 'is_available' => true,
            'is_discontinued' => false, 'manufacturer' => 'HP',
            'images' => [[], ['imageUrl' => $photo, 'source' => 'openai-verified-online']]]);
        $mailer = app(\App\Services\AzureGraphMailService::class);
        $this->assertTrue($mailer->sendPriceDropAlertEmail($user, $product, 120, 100, 20, 16.67));
        $this->assertTrue($mailer->sendAbandonedCartReminderEmail($user, [
            ['product_id' => $product->id, 'product_name' => $product->product_name, 'unit_price' => 100, 'quantity' => 1],
        ], now()));
        $this->assertTrue($mailer->sendViewedProductReminderEmail($user, $product, now(), 100));
        $this->assertTrue($mailer->sendFavoriteProductReminderEmail($user, $product, now(), 100));
        $this->assertTrue($mailer->sendSearchReminderEmail($user, 'workstation', [$product]));
        $messages = \Illuminate\Support\Facades\Http::recorded(fn ($request) => str_contains($request->url(), 'graph.microsoft.com'));
        $this->assertCount(5, $messages);
        foreach ($messages as [$request]) {
            $this->assertStringContainsString("src='{$photo}'", $request['message']['body']['content']);
        }
    }

    public function test_promotional_channels_do_not_send_when_required_photos_are_missing(): void
    {
        $this->createSearchCampaignTables();
        $this->fakePromotionalTransport();
        $user = User::create(['name' => 'Buyer', 'email' => 'missing@example.com', 'password' => 'password']);
        $product = \App\Models\Product::create(['tdsynnex_sku_no' => '9001', 'product_name' => 'Workstation',
            'mfg_part_no' => 'MODEL-1', 'base_price' => 100, 'quantity' => 4, 'is_available' => true,
            'is_discontinued' => false, 'images' => ['/store/images/products/nonexistent-test-photo.jpg']]);
        $mailer = app(\App\Services\AzureGraphMailService::class);
        $this->assertFalse($mailer->sendPriceDropAlertEmail($user, $product, 120, 100, 20, 16.67));
        $this->assertFalse($mailer->sendAbandonedCartReminderEmail($user, [['product_id' => $product->id]], now()));
        $this->assertFalse($mailer->sendViewedProductReminderEmail($user, $product, now(), 100));
        $this->assertFalse($mailer->sendFavoriteProductReminderEmail($user, $product, now(), 100));
        $this->assertFalse($mailer->sendSearchReminderEmail($user, 'workstation', [$product]));
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_local_marketing_images_are_public_and_do_not_duplicate_the_store_mount(): void
    {
        $path = public_path('images/products/marketing-test-photo.png');
        file_put_contents($path, 'test-image');
        try {
            $mailer = app(\App\Services\AzureGraphMailService::class);
            $method = new \ReflectionMethod($mailer, 'productImageUrl');
            foreach (['/store/images/products/marketing-test-photo.png',
                'http://localhost/store/images/products/marketing-test-photo.png'] as $candidate) {
                $product = new \App\Models\Product(['images' => [['imagePath' => $candidate]]]);
                $url = $method->invoke($mailer, $product);
                $this->assertStringEndsWith('/images/products/marketing-test-photo.png', $url);
                $this->assertStringNotContainsString('/store/store/', $url);
                $this->assertStringNotContainsString('localhost', $url);
            }
        } finally {
            unlink($path);
        }
    }

    public function test_historical_supplier_view_events_can_trigger_canonical_reminders(): void
    {
        $this->createSearchCampaignTables();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-10-12 12:00:00'));
        $user = User::create(['name' => 'Buyer', 'email' => 'legacy@example.com', 'password' => 'password', 'status' => 'active']);
        \DB::table('products')->insert(['id' => 101, 'tdsynnex_sku_no' => '9001', 'product_name' => 'Laptop',
            'mfg_part_no' => 'LP-1', 'base_price' => 100, 'is_available' => true, 'is_discontinued' => false, 'quantity' => 10]);
        \App\Models\UserProductView::create(['user_id' => $user->id, 'identity_key' => 'user:'.$user->id,
            'product_id' => 9001, 'viewed_at' => now()->subDays(2)]);
        \App\Models\ReminderSubscription::create(['user_id' => $user->id, 'identity_key' => 'user:'.$user->id,
            'product_id' => 101, 'trigger_type' => 'viewed_product', 'channel' => 'email', 'is_active' => true,
            'delay_minutes' => 1440, 'cooldown_minutes' => 1440]);
        $mailer = \Mockery::mock(\App\Services\AzureGraphMailService::class);
        $mailer->shouldReceive('canFeatureProductInMarketing')->andReturn(true);
        $mailer->shouldReceive('sendViewedProductReminderEmail')->once()->andReturn(true);
        (new \App\Jobs\ProcessReminderSubscriptionsJob)->handle($mailer, app(UserEmailPreferenceService::class));
        $this->assertSame(1, AppSetting::getValue('lifecycle.reminders.last_metrics')['viewed_sent']);
    }

    public function test_sign_in_claims_guest_searches_for_account_recommendations(): void
    {
        $this->createSearchCampaignTables();
        $token = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
        \App\Models\SearchProfile::create(['identity_key' => 'guest:'.hash('sha256', $token),
            'terms' => [['term' => 'laptop', 'termKey' => 'laptop', 'count' => 2, 'lastSearched' => now()->toISOString()]]]);
        $user = User::create(['name' => 'Buyer', 'email' => 'profile@example.com', 'password' => 'password']);
        $this->actingAs($user, 'sanctum')->withCredentials()->withUnencryptedCookie('armely_search_visitor', $token)
            ->getJson('/api/v1/search-profile')->assertOk()->assertJsonPath('data.terms.0.term', 'laptop');
        $this->assertDatabaseHas('search_profiles', ['identity_key' => 'user:'.$user->id, 'user_id' => $user->id]);
        $this->assertDatabaseMissing('search_profiles', ['identity_key' => 'guest:'.hash('sha256', $token)]);
    }

    public function test_unsubscribe_link_disables_scoped_marketing_channel_and_logs_event(): void
    {
        $user = User::query()->create([
            'name' => 'Alert User',
            'email' => 'alerts@example.com',
            'password' => 'password1234',
            'status' => 'active',
            'role' => 'customer',
        ]);

        $service = app(UserEmailPreferenceService::class);
        // Production: APP_URL is the main site, the store lives under /store.
        config(['app.url' => 'https://armely.com', 'app.asset_url' => 'https://armely.com/store']);
        $url = $service->unsubscribeUrl($user, 'price_alerts');
        $this->assertStringStartsWith('https://armely.com/store/api/v1/behavior/unsubscribe/', $url);
        config(['app.url' => 'http://localhost', 'app.asset_url' => '']);
        $token = basename($url);

        // Opening the link (what mail security scanners do) changes nothing.
        $this->get('/api/v1/behavior/unsubscribe/' . $token)
            ->assertOk()
            ->assertSee('Confirm unsubscribe');
        $this->assertDatabaseMissing(SuppressionEvent::class, ['user_id' => $user->id, 'event_type' => 'unsubscribe']);

        // Confirming applies only the scoped channel.
        $this->postJson('/api/v1/behavior/unsubscribe/' . $token)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.scope', 'price_alerts')
            ->assertJsonPath('data.preferences.marketing_enabled', true)
            ->assertJsonPath('data.preferences.price_alerts_enabled', false);

        $this->assertDatabaseHas(EmailPreference::class, [
            'user_id' => $user->id,
            'marketing_enabled' => 1,
            'price_alerts_enabled' => 0,
        ]);

        $this->assertDatabaseHas(SuppressionEvent::class, [
            'user_id' => $user->id,
            'event_type' => 'unsubscribe',
            'reason' => 'one_click_unsubscribe',
        ]);
    }

    private function createPriceWatchTables(): void
    {
        $this->createSearchCampaignTables();
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('sale_price')->nullable();
            $table->boolean('is_on_sale')->default(false);
            $table->string('offer_source')->nullable();
        });
        Schema::create('price_alert_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->string('identity_key', 96);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('product_id');
            $table->decimal('baseline_price', 15, 2)->nullable();
            $table->decimal('min_drop_amount', 15, 2)->default(0);
            $table->decimal('min_drop_percent', 7, 2)->default(0);
            $table->unsignedInteger('cooldown_minutes')->default(1440);
            $table->timestamp('last_notified_at')->nullable();
            $table->string('source', 24)->default('manual');
            $table->boolean('is_active')->default(true);
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->unique(['identity_key', 'product_id']);
        });
    }

    public function test_viewing_a_product_starts_a_price_watch_without_downgrading_stronger_sources(): void
    {
        $this->createPriceWatchTables();
        $user = User::create(['name' => 'Viewer', 'email' => 'viewer@example.com', 'password' => 'password', 'status' => 'active']);
        \DB::table('products')->insert([
            ['id' => 1, 'tdsynnex_sku_no' => '7001', 'product_name' => 'Monitor', 'mfg_part_no' => 'M-1', 'base_price' => 200, 'is_available' => true, 'is_discontinued' => false, 'quantity' => 5],
            ['id' => 2, 'tdsynnex_sku_no' => '7002', 'product_name' => 'Dock', 'mfg_part_no' => 'D-1', 'base_price' => 150, 'is_available' => true, 'is_discontinued' => false, 'quantity' => 5],
        ]);
        \App\Models\PriceAlertSubscription::create(['identity_key' => 'user:'.$user->id, 'user_id' => $user->id,
            'product_id' => 2, 'baseline_price' => 150, 'source' => 'favorite', 'is_active' => true]);

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/behavior/product-view', ['product_id' => 7001])->assertOk();
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/behavior/product-view', ['product_id' => 7002])->assertOk();

        $this->assertDatabaseHas('price_alert_subscriptions', ['user_id' => $user->id, 'product_id' => 1, 'source' => 'view', 'is_active' => 1]);
        $this->assertDatabaseHas('price_alert_subscriptions', ['user_id' => $user->id, 'product_id' => 2, 'source' => 'favorite']);
    }

    public function test_price_drop_alert_sends_for_unbought_item_and_retires_bought_or_stale_watches(): void
    {
        $this->createPriceWatchTables();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-10-12 12:00:00'));
        $user = User::create(['name' => 'Buyer', 'email' => 'drops@example.com', 'password' => 'password', 'status' => 'active']);
        \DB::table('products')->insert([
            ['id' => 1, 'tdsynnex_sku_no' => '8001', 'product_name' => 'Laptop', 'mfg_part_no' => 'L-1', 'base_price' => 900, 'is_available' => true, 'is_discontinued' => false, 'quantity' => 5],
            ['id' => 2, 'tdsynnex_sku_no' => '8002', 'product_name' => 'Bought laptop', 'mfg_part_no' => 'L-2', 'base_price' => 900, 'is_available' => true, 'is_discontinued' => false, 'quantity' => 5],
            ['id' => 3, 'tdsynnex_sku_no' => '8003', 'product_name' => 'Old view', 'mfg_part_no' => 'L-3', 'base_price' => 900, 'is_available' => true, 'is_discontinued' => false, 'quantity' => 5],
        ]);
        $watch = fn (int $productId, string $source) => \App\Models\PriceAlertSubscription::create([
            'identity_key' => 'user:'.$user->id.':'.$productId, 'user_id' => $user->id, 'product_id' => $productId,
            'baseline_price' => 1000, 'min_drop_percent' => 5, 'source' => $source, 'is_active' => true]);
        $fresh = $watch(1, 'view');
        $bought = $watch(2, 'view');
        $stale = $watch(3, 'view');
        \DB::table('price_alert_subscriptions')->where('id', $stale->id)->update(['updated_at' => now()->subDays(60)]);
        \DB::table('orders')->insert(['user_id' => $user->id, 'status' => 'confirmed',
            'items' => json_encode([['productId' => '8002']]), 'created_at' => now()->addMinute()]);
        $this->travel(2)->minutes();

        $mailer = \Mockery::mock(\App\Services\AzureGraphMailService::class);
        $mailer->shouldReceive('canFeatureProductInMarketing')->andReturn(true);
        $mailer->shouldReceive('sendPriceDropAlertEmail')->once()
            ->withArgs(fn ($recipient, $product) => $recipient->id === $user->id && $product->id === 1)
            ->andReturn(true);

        (new \App\Jobs\ProcessPriceDropAlertsJob)->handle($mailer, app(UserEmailPreferenceService::class));

        $metrics = AppSetting::getValue('lifecycle.price_drop.last_metrics');
        $this->assertSame(1, $metrics['sent']);
        $this->assertSame(1, $metrics['skipped_already_bought']);
        $this->assertSame(1, $metrics['expired']);
        $this->assertSame('900.00', (string) $fresh->fresh()->baseline_price);
        $this->assertFalse((bool) $bought->fresh()->is_active);
        $this->assertFalse((bool) $stale->fresh()->is_active);
    }

    public function test_several_viewed_items_are_sent_as_one_digest_email(): void
    {
        $this->createSearchCampaignTables();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-10-12 12:00:00'));
        $user = User::create(['name' => 'Browser', 'email' => 'digest@example.com', 'password' => 'password', 'status' => 'active']);
        foreach ([201, 202, 203] as $index => $id) {
            \DB::table('products')->insert(['id' => $id, 'tdsynnex_sku_no' => (string) (9100 + $index), 'product_name' => "Item {$id}",
                'mfg_part_no' => "P-{$id}", 'base_price' => 100, 'is_available' => true, 'is_discontinued' => false, 'quantity' => 5]);
            \App\Models\UserProductView::create(['user_id' => $user->id, 'identity_key' => 'user:'.$user->id,
                'product_id' => $id, 'viewed_at' => now()->subDays(2)->addMinutes($index)]);
            \App\Models\ReminderSubscription::create(['user_id' => $user->id, 'identity_key' => 'user:'.$user->id,
                'product_id' => $id, 'trigger_type' => 'viewed_product', 'channel' => 'email', 'is_active' => true,
                'delay_minutes' => 1440, 'cooldown_minutes' => 1440]);
        }

        $mailer = \Mockery::mock(\App\Services\AzureGraphMailService::class);
        $mailer->shouldReceive('canFeatureProductInMarketing')->andReturn(true);
        $mailer->shouldNotReceive('sendViewedProductReminderEmail');
        $mailer->shouldReceive('sendViewedProductsDigestEmail')->once()
            ->withArgs(fn ($recipient, $products) => $recipient->id === $user->id
                && array_map(fn ($product) => $product->id, $products) === [203, 202, 201])
            ->andReturn(true);

        $job = new \App\Jobs\ProcessReminderSubscriptionsJob;
        $job->handle($mailer, app(UserEmailPreferenceService::class));
        $this->assertSame(1, AppSetting::getValue('lifecycle.reminders.last_metrics')['viewed_sent']);
        $this->assertSame(1, SuppressionEvent::where('event_type', 'marketing_sent')->count());

        // Same views, next run: nothing is sent twice.
        $job->handle($mailer, app(UserEmailPreferenceService::class));
        $this->assertSame(0, AppSetting::getValue('lifecycle.reminders.last_metrics')['viewed_sent']);
    }

    public function test_nightly_image_check_hides_products_with_broken_supplier_photos(): void
    {
        $this->createSearchCampaignTables();
        $this->app->instance(\App\Support\PublicImageHostResolver::class, new class extends \App\Support\PublicImageHostResolver {
            protected function lookup(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
        \Illuminate\Support\Facades\Http::fake([
            'https://cdn.example/good.jpg' => \Illuminate\Support\Facades\Http::response(str_repeat('x', 2048), 200, ['Content-Type' => 'image/jpeg']),
            'https://cdn.example/*' => \Illuminate\Support\Facades\Http::response('Not found', 404, ['Content-Type' => 'text/html']),
        ]);
        \DB::table('products')->insert([
            ['id' => 301, 'tdsynnex_sku_no' => '9301', 'product_name' => 'Good', 'mfg_part_no' => 'G', 'base_price' => 10, 'is_available' => true, 'is_discontinued' => false, 'quantity' => 1,
                'images' => json_encode([['imageUrl' => 'https://cdn.example/good.jpg']])],
            ['id' => 302, 'tdsynnex_sku_no' => '9302', 'product_name' => 'Broken', 'mfg_part_no' => 'B', 'base_price' => 10, 'is_available' => true, 'is_discontinued' => false, 'quantity' => 1,
                'images' => json_encode([['imageUrl' => 'https://cdn.example/missing.jpg']])],
        ]);

        $this->artisan('products:verify-images', ['--restart' => true])->assertSuccessful();

        $fetcher = app(\App\Services\RemoteProductImageFetcher::class);
        $this->assertFalse($fetcher->isKnownBroken('https://cdn.example/good.jpg'));
        $this->assertTrue($fetcher->isKnownBroken('https://cdn.example/missing.jpg'));
        $run = AppSetting::getValue('images.verify.last_run');
        $this->assertSame(2, $run['products']);
        $this->assertSame(1, $run['products_without_working_photo']);
        $this->assertTrue($run['finished_catalog_pass']);
    }
}
