<?php

namespace Tests\Feature;

use App\Http\Controllers\StripeController;
use App\Models\Invoice;
use App\Models\User;
use App\Services\AzureGraphMailService;
use App\Services\NotificationService;
use App\Services\QuickBooksPaymentService;
use App\Services\UserEmailPreferenceService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class InvoiceLifecycleFlowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role')->default('customer');
            $table->string('status')->default('active');
            $table->unsignedBigInteger('company_id')->nullable();
            $table->timestamps();
        });
        Schema::create('companies', function (Blueprint $table) {
            $table->id(); $table->string('name'); $table->string('status'); $table->timestamps();
        });
        Schema::create('app_settings', function (Blueprint $table) {
            $table->id(); $table->string('key')->unique(); $table->json('value')->nullable(); $table->timestamps();
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->string('invoice_number')->unique();
            $table->string('order_number')->nullable();
            $table->string('status')->default('issued');
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->decimal('tax_amount', 12, 2)->default(0);
            $table->decimal('paid_amount', 12, 2)->default(0);
            $table->json('items')->nullable();
            $table->json('raw_data')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('issued_email_attempted_at')->nullable();
            $table->timestamp('issued_email_sent_at')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->text('notes')->nullable();
            $table->string('pdf_url')->nullable();
            $table->string('stripe_checkout_session_id')->nullable();
            $table->string('stripe_payment_intent_id')->nullable();
            $table->timestamps();
        });
    }

    public function test_quote_submission_rejects_invalid_items_and_uses_server_prices(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\EnsureUserIsActive::class);
        $this->withoutMiddleware(\App\Http\Middleware\KickOffDuePriceSync::class);
        Queue::fake();

        Schema::create('products', function (Blueprint $table) {
            $table->id(); $table->integer('tdsynnex_product_id')->nullable(); $table->integer('tdsynnex_sku_no')->nullable();
            $table->string('product_name'); $table->string('mfg_part_no')->nullable();
            $table->decimal('base_price', 15, 2)->nullable(); $table->decimal('live_price', 15, 2)->nullable();
            $table->decimal('sale_price', 15, 2)->nullable(); $table->boolean('is_on_sale')->default(false);
            $table->string('offer_source')->nullable(); $table->timestamps();
        });
        Schema::create('quotes', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('user_id'); $table->string('quote_id')->unique();
            $table->string('status'); $table->text('description')->nullable();
            $table->decimal('total_amount', 15, 2)->nullable(); $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0); $table->json('items')->nullable();
            $table->json('raw_data')->nullable(); $table->timestamp('submitted_at')->nullable();
            $table->timestamp('expires_at')->nullable(); $table->timestamps();
        });
        Schema::create('activities', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('user_id'); $table->string('type');
            $table->string('action'); $table->text('description'); $table->json('metadata')->nullable(); $table->timestamps();
        });
        $company = DB::table('companies')->insertGetId(['name' => 'Example', 'status' => 'approved']);
        $user = User::create(['name' => 'Buyer', 'email' => 'buyer@example.com', 'password' => 'secret', 'company_id' => $company])->refresh();
        DB::table('products')->insert([
            ['id' => 1, 'tdsynnex_product_id' => 101, 'product_name' => 'Priced', 'base_price' => 25],
            ['id' => 2, 'tdsynnex_product_id' => 102, 'product_name' => 'Unpriced', 'base_price' => 0],
            ['id' => 3, 'tdsynnex_product_id' => 103, 'product_name' => 'Expensive', 'base_price' => 9999999999999],
        ]);
        $this->actingAs($user, 'sanctum');

        foreach ([
            [['product_id' => 999, 'quantity' => 1], 'items.0.product_id'],
            [['product_id' => 2, 'quantity' => 1], 'items.0.product_id'],
            [['product_id' => 1, 'quantity' => 0], 'items.0.quantity'],
            [['product_id' => 1, 'quantity' => 2147483648], 'items.0.quantity'],
            [['product_id' => 3, 'quantity' => 2], 'items'],
        ] as [$item, $field]) {
            $this->postJson('/api/v1/quotes', ['items' => [$item]])
                ->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->assertSame(0, DB::table('quotes')->count());
        Queue::assertNothingPushed();

        $this->postJson('/api/v1/quotes', [
            'items' => [['product_id' => 101, 'quantity' => 2, 'unit_price' => 0.01]],
            'total_amount' => 0.02,
        ])->assertCreated()->assertJsonPath('data.items.0.unit_price', 25)
            ->assertJsonPath('data.items.0.line_total', 50);
        $this->assertSame('50.00', DB::table('quotes')->value('total_amount'));
        Queue::assertPushed(\App\Jobs\SendQuoteNotificationJob::class);
    }

    public function test_purchase_conversions_require_full_payment_and_invoice_ownership(): void
    {
        // This fixture has no company tables; keep authentication but skip company eligibility.
        $this->withoutMiddleware(\App\Http\Middleware\EnsureUserIsActive::class);
        $user = User::create(['name' => 'Buyer', 'email' => 'buyer@example.com', 'password' => 'secret']);
        foreach (['paid', 'issued', 'partial', 'cancelled', 'merged', 'other-user', 'no-date'] as $index => $state) {
            Invoice::create([
                'user_id' => $state === 'other-user' ? $user->id + 1 : $user->id,
                'invoice_number' => 'INV-'.$state,
                'status' => in_array($state, ['other-user', 'no-date', 'partial']) ? 'paid' : $state,
                'total_amount' => 115,
                'tax_amount' => 10,
                'paid_amount' => $state === 'partial' ? 50 : 115,
                'paid_at' => $state === 'no-date' ? null : now(),
                'raw_data' => ['invoice_charge_breakdown' => ['shipping_amount' => 5]],
            ]);
        }
        $response = $this->actingAs($user)->postJson('/api/v1/purchase-conversions', [
            'invoice_numbers' => ['INV-paid', 'INV-issued', 'INV-partial', 'INV-cancelled', 'INV-merged', 'INV-other-user', 'INV-no-date'],
        ]);
        $response->assertOk()->assertJsonCount(1, 'purchases')
            ->assertJsonPath('purchases.0.currency', 'USD')
            ->assertJsonPath('purchases.0.value', 100)
            ->assertJsonPath('purchases.0.total', 115);
    }

    public function test_disabled_payments_block_checkout_but_preserve_provider_notifications(): void
    {
        config(['payments.enabled' => false]);
        $this->withoutMiddleware(\App\Http\Middleware\EnsureUserIsActive::class);
        $this->withoutMiddleware(\App\Http\Middleware\KickOffDuePriceSync::class);
        $this->withoutMiddleware(\App\Http\Middleware\KickOffDueLifecycleEmails::class);
        $user = User::create(['name' => 'Buyer', 'email' => 'buyer@example.com', 'password' => 'secret']);
        $this->mock(QuickBooksPaymentService::class, function ($mock) {
            $mock->shouldReceive('createInvoiceCheckout')->never();
            $mock->shouldReceive('createBulkInvoiceCheckout')->never();
        });
        $this->actingAs($user, 'sanctum');

        foreach ([
            '/api/v1/invoices/INV-1/pay',
            '/api/v1/invoices/INV-1/pay-default',
            '/api/v1/invoices/pay-multiple',
            '/api/v1/invoices/pay-multiple-default',
        ] as $route) {
            $this->postJson($route, ['invoice_numbers' => ['INV-1']])
                ->assertStatus(503)
                ->assertJsonPath('success', false)
                ->assertJsonPath('message', 'Online payments are temporarily unavailable. Please contact us to coordinate payment.');
        }

        $this->partialMock(StripeController::class, function ($mock) {
            $mock->shouldReceive('webhook')->once()->andReturn(response()->json(['received' => true]));
        });
        $this->postJson('/api/v1/stripe/webhook')->assertOk()->assertJsonPath('received', true);
    }

    public function test_disabled_payments_hide_hosted_links_without_changing_invoice_records(): void
    {
        config(['payments.enabled' => false]);
        $this->withoutMiddleware(\App\Http\Middleware\EnsureUserIsActive::class);
        $this->withoutMiddleware(\App\Http\Middleware\KickOffDuePriceSync::class);
        $this->withoutMiddleware(\App\Http\Middleware\KickOffDueLifecycleEmails::class);
        $user = User::create(['name' => 'Buyer', 'email' => 'buyer@example.com', 'password' => 'secret']);
        $raw = [
            'quickbooks_checkout_url' => 'https://payments.example.test/checkout',
            'quickbooks_payment_url' => 'https://payments.example.test/quickbooks',
            'hosted_payment_url' => 'https://payments.example.test/payment',
            'hosted_invoice_url' => 'https://payments.example.test/invoice',
            'payment_url' => 'https://payments.example.test/other',
            'source_invoice_numbers' => ['INV-0'],
        ];
        $invoice = Invoice::create([
            'user_id' => $user->id, 'invoice_number' => 'INV-1', 'status' => 'issued',
            'total_amount' => 100, 'paid_amount' => 0, 'raw_data' => $raw,
        ]);
        $detail = $this->actingAs($user, 'sanctum')->getJson('/api/v1/invoices/INV-1')
            ->assertOk()
            ->assertJsonPath('data.payment_url', null)
            ->assertJsonPath('data.raw_data.source_invoice_numbers.0', 'INV-0');
        Cache::put("quote-order-invoice-sync:invoices:user:{$user->id}", true, 120);
        $list = $this->getJson('/api/v1/invoices?include_items=1')
            ->assertOk()
            ->assertJsonPath('data.0.payment_url', null)
            ->assertJsonPath('data.0.raw_data.source_invoice_numbers.0', 'INV-0');
        foreach (array_keys($raw) as $key) {
            if ($key !== 'source_invoice_numbers') {
                $detail->assertJsonMissingPath("data.raw_data.{$key}");
                $list->assertJsonMissingPath("data.0.raw_data.{$key}");
            }
        }
        $this->assertSame($raw, $invoice->fresh()->raw_data);

        config(['payments.enabled' => true]);
        $this->getJson('/api/v1/invoices/INV-1')->assertOk()
            ->assertJsonPath('data.payment_url', $raw['quickbooks_checkout_url']);
        $this->getJson('/api/v1/invoices?include_items=1')->assertOk()
            ->assertJsonPath('data.0.payment_url', $raw['quickbooks_checkout_url']);
        $this->assertSame($raw, $invoice->fresh()->raw_data);
    }

    public function test_invalid_payment_configuration_fails_closed_and_is_logged(): void
    {
        config(['payments.enabled' => null]);
        $this->withoutMiddleware(\App\Http\Middleware\EnsureUserIsActive::class);
        $this->withoutMiddleware(\App\Http\Middleware\KickOffDuePriceSync::class);
        $this->withoutMiddleware(\App\Http\Middleware\KickOffDueLifecycleEmails::class);
        Log::spy();
        $user = User::create(['name' => 'Buyer', 'email' => 'buyer@example.com', 'password' => 'secret']);

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/invoices/INV-1/pay')->assertStatus(503);
        Log::shouldHaveReceived('error')->once()
            ->with('Invalid Store payment configuration; online payments are disabled.');
    }

    public function test_checkout_accepts_only_payable_invoice_states_and_the_owner(): void
    {
        config(['payments.enabled' => true]);
        $this->withoutMiddleware(\App\Http\Middleware\EnsureUserIsActive::class);
        $this->withoutMiddleware(\App\Http\Middleware\KickOffDuePriceSync::class);
        $user = User::create(['name' => 'Buyer', 'email' => 'buyer@example.com', 'password' => 'secret']);
        foreach (['pending', 'issued', 'overdue', 'paid', 'cancelled', 'merged', 'draft', 'unknown'] as $status) {
            Invoice::create([
                'user_id' => $user->id, 'invoice_number' => 'INV-'.$status, 'status' => $status,
                'total_amount' => 100, 'paid_amount' => 0,
            ]);
        }
        Invoice::create([
            'user_id' => $user->id, 'invoice_number' => 'INV-settled', 'status' => 'issued',
            'total_amount' => 100, 'paid_amount' => 100,
        ]);
        Invoice::create([
            'user_id' => $user->id + 1, 'invoice_number' => 'INV-other', 'status' => 'issued',
            'total_amount' => 100, 'paid_amount' => 0,
        ]);
        $this->mock(QuickBooksPaymentService::class, fn ($mock) => $mock->shouldReceive('createInvoiceCheckout')
            ->times(3)->andReturn(['provider' => 'quickbooks', 'session_url' => 'https://payments.example.test']));
        $this->actingAs($user, 'sanctum');
        foreach (['pending', 'issued', 'overdue'] as $status) {
            $this->postJson('/api/v1/invoices/INV-'.$status.'/pay')->assertOk();
        }
        foreach (['paid', 'cancelled', 'merged', 'draft', 'unknown', 'settled'] as $status) {
            $this->postJson('/api/v1/invoices/INV-'.$status.'/pay')->assertUnprocessable();
        }
        $this->postJson('/api/v1/invoices/INV-other/pay')->assertNotFound();
        $this->postJson('/api/v1/invoices/pay-multiple', [
            'invoice_numbers' => ['INV-issued', 'INV-merged'],
        ])->assertUnprocessable()->assertJsonPath('data.blocked_invoice_numbers.0', 'INV-merged');
    }

    public function test_payment_service_rejects_non_payable_and_other_users_invoices(): void
    {
        $user = User::create(['name' => 'Buyer', 'email' => 'buyer@example.com', 'password' => 'secret']);
        $invoice = new Invoice(['user_id' => $user->id, 'status' => 'merged', 'total_amount' => 100, 'paid_amount' => 0]);
        $service = app(QuickBooksPaymentService::class);

        foreach ([$invoice, new Invoice(['user_id' => $user->id + 1, 'status' => 'issued', 'total_amount' => 100, 'paid_amount' => 0])] as $blocked) {
            try {
                $service->createInvoiceCheckout($blocked, $user);
                $this->fail('A non-payable or foreign invoice must not reach checkout.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('This invoice is not payable.', $exception->getMessage());
            }
        }
    }

    public function test_combined_checkout_checks_nested_source_quotes_and_rejects_invalid_lineage(): void
    {
        config(['payments.enabled' => true]);
        $this->withoutMiddleware(\App\Http\Middleware\EnsureUserIsActive::class);
        $this->withoutMiddleware(\App\Http\Middleware\KickOffDuePriceSync::class);
        Schema::create('orders', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('user_id'); $table->string('order_number');
            $table->string('quote_id')->nullable(); $table->timestamps();
        });
        Schema::create('quotes', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('user_id'); $table->string('quote_id');
            $table->string('status'); $table->timestamp('expires_at')->nullable(); $table->timestamps();
        });
        $user = User::create(['name' => 'Buyer', 'email' => 'buyer@example.com', 'password' => 'secret']);
        DB::table('orders')->insert(['user_id' => $user->id, 'order_number' => 'ORD-1', 'quote_id' => 'QUOTE-1']);
        DB::table('quotes')->insert(['user_id' => $user->id, 'quote_id' => 'QUOTE-1', 'status' => 'approved', 'expires_at' => now()->addDay()]);
        foreach ([
            ['INV-A', 'ORD-1', 'COMBINED-INNER'],
            ['INV-B', null, 'COMBINED-INNER'],
            ['INV-C', null, 'COMBINED-OUTER'],
        ] as [$number, $order, $parent]) {
            Invoice::create([
                'user_id' => $user->id, 'invoice_number' => $number, 'order_number' => $order,
                'status' => 'merged', 'raw_data' => ['merged_into_invoice_number' => $parent],
            ]);
        }
        Invoice::create([
            'user_id' => $user->id, 'invoice_number' => 'COMBINED-INNER', 'status' => 'merged',
            'raw_data' => ['source' => 'combined-invoice', 'source_invoice_numbers' => ['INV-A', 'INV-B'], 'merged_into_invoice_number' => 'COMBINED-OUTER'],
        ]);
        Invoice::create([
            'user_id' => $user->id, 'invoice_number' => 'COMBINED-OUTER', 'status' => 'pending',
            'total_amount' => 100, 'raw_data' => ['source' => 'combined-invoice', 'source_invoice_numbers' => ['COMBINED-INNER', 'INV-C']],
        ]);
        $this->mock(QuickBooksPaymentService::class, function ($mock) {
            $mock->shouldReceive('createInvoiceCheckout')->twice()->andReturn(['session_url' => 'https://payments.example.test']);
            $mock->shouldReceive('createBulkInvoiceCheckout')->once()->andReturn(['session_url' => 'https://payments.example.test']);
        });
        $this->actingAs($user, 'sanctum');
        $bulk = ['invoice_numbers' => ['COMBINED-OUTER']];
        $this->postJson('/api/v1/invoices/COMBINED-OUTER/pay')->assertOk();
        $this->postJson('/api/v1/invoices/pay-multiple', $bulk)->assertOk();

        DB::table('quotes')->where('quote_id', 'QUOTE-1')->update(['expires_at' => now()->subDay()]);
        $this->postJson('/api/v1/invoices/COMBINED-OUTER/pay')->assertUnprocessable();
        $this->postJson('/api/v1/invoices/pay-multiple', $bulk)->assertUnprocessable()
            ->assertJsonPath('data.blocked_invoice_numbers.0', 'COMBINED-OUTER');
        DB::table('quotes')->where('quote_id', 'QUOTE-1')->update(['status' => 'expired', 'expires_at' => now()->addDay()]);
        $this->postJson('/api/v1/invoices/COMBINED-OUTER/pay')->assertUnprocessable();
        DB::table('quotes')->where('quote_id', 'QUOTE-1')->delete();
        $this->postJson('/api/v1/invoices/COMBINED-OUTER/pay')->assertUnprocessable();

        DB::table('quotes')->insert(['user_id' => $user->id, 'quote_id' => 'QUOTE-1', 'status' => 'approved', 'expires_at' => now()->addDay()]);
        DB::table('orders')->where('order_number', 'ORD-1')->update(['user_id' => $user->id + 1]);
        $this->postJson('/api/v1/invoices/COMBINED-OUTER/pay')->assertUnprocessable();
        DB::table('orders')->where('order_number', 'ORD-1')->update(['user_id' => $user->id]);
        Invoice::where('invoice_number', 'INV-A')->update(['user_id' => $user->id + 1]);
        $this->postJson('/api/v1/invoices/COMBINED-OUTER/pay')->assertUnprocessable();
        Invoice::where('invoice_number', 'INV-A')->update(['user_id' => $user->id]);
        Invoice::where('invoice_number', 'INV-B')->update(['raw_data' => ['merged_into_invoice_number' => 'OTHER']]);
        $this->postJson('/api/v1/invoices/COMBINED-OUTER/pay')->assertUnprocessable();
        Invoice::where('invoice_number', 'COMBINED-OUTER')->update([
            'raw_data' => ['source' => 'combined-invoice', 'source_invoice_numbers' => ['INV-C', 'INV-C']],
        ]);
        $this->postJson('/api/v1/invoices/COMBINED-OUTER/pay')->assertUnprocessable();

        $numbers = [];
        $rows = [];
        for ($i = 1; $i <= 999; $i++) {
            $number = 'LIMIT-'.$i;
            $numbers[] = $number;
            $rows[] = [
                'user_id' => $user->id,
                'invoice_number' => $number,
                'status' => 'merged',
                'raw_data' => json_encode(['merged_into_invoice_number' => 'COMBINED-OUTER'], JSON_THROW_ON_ERROR),
            ];
        }
        DB::table('invoices')->insert($rows);
        Invoice::where('invoice_number', 'COMBINED-OUTER')->update([
            'raw_data' => ['source' => 'combined-invoice', 'source_invoice_numbers' => $numbers],
        ]);
        $this->postJson('/api/v1/invoices/COMBINED-OUTER/pay')->assertOk();
        $numbers[] = 'LIMIT-1000';
        Invoice::where('invoice_number', 'COMBINED-OUTER')->update([
            'raw_data' => ['source' => 'combined-invoice', 'source_invoice_numbers' => $numbers],
        ]);
        $this->postJson('/api/v1/invoices/COMBINED-OUTER/pay')->assertUnprocessable();
    }

    public function test_combining_invoices_is_atomic_and_does_not_repeat_a_merge(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\EnsureUserIsActive::class);
        $this->withoutMiddleware(\App\Http\Middleware\KickOffDuePriceSync::class);
        $companyId = DB::table('companies')->insertGetId(['name' => 'Approved', 'status' => 'approved']);
        $user = User::create(['name' => 'Buyer', 'email' => 'buyer@example.com', 'password' => 'secret', 'company_id' => $companyId, 'status' => 'active']);
        foreach (['INV-1' => 100, 'INV-2' => 75] as $number => $amount) {
            Invoice::create(['user_id' => $user->id, 'invoice_number' => $number, 'status' => 'issued', 'total_amount' => $amount, 'paid_amount' => 0]);
        }
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/invoices/combine', [
            'invoice_numbers' => ['INV-1', 'INV-2'],
        ])->assertOk()->assertJsonPath('data.invoice.status', 'pending');
        $combined = Invoice::where('status', 'pending')->firstOrFail();
        $this->assertSame('175.00', $combined->total_amount);
        $this->assertSame('merged', Invoice::where('invoice_number', 'INV-1')->firstOrFail()->status);
        $this->assertSame('merged', Invoice::where('invoice_number', 'INV-2')->firstOrFail()->status);
        $this->postJson('/api/v1/invoices/combine', ['invoice_numbers' => ['INV-1', 'INV-2']])->assertStatus(400);
        $this->assertDatabaseCount('invoices', 3);
    }

    public function test_combining_invoices_rolls_back_if_a_source_update_fails(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\EnsureUserIsActive::class);
        $this->withoutMiddleware(\App\Http\Middleware\KickOffDuePriceSync::class);
        $companyId = DB::table('companies')->insertGetId(['name' => 'Approved', 'status' => 'approved']);
        $user = User::create(['name' => 'Buyer', 'email' => 'buyer@example.com', 'password' => 'secret', 'company_id' => $companyId, 'status' => 'active']);
        foreach (['INV-1', 'INV-2'] as $number) {
            Invoice::create(['user_id' => $user->id, 'invoice_number' => $number, 'status' => 'issued', 'total_amount' => 100, 'paid_amount' => 0]);
        }
        Invoice::updating(function (Invoice $invoice) {
            if ($invoice->invoice_number === 'INV-2' && $invoice->status === 'merged') {
                throw new \RuntimeException('Simulated source update failure');
            }
        });
        try {
            $this->actingAs($user, 'sanctum')->postJson('/api/v1/invoices/combine', [
                'invoice_numbers' => ['INV-1', 'INV-2'],
            ])->assertStatus(500)->assertJsonMissingPath('error');
        } finally {
            Invoice::flushEventListeners();
        }
        $this->assertDatabaseCount('invoices', 2);
        $this->assertDatabaseHas('invoices', ['invoice_number' => 'INV-1', 'status' => 'issued']);
        $this->assertDatabaseHas('invoices', ['invoice_number' => 'INV-2', 'status' => 'issued']);
    }

    public function test_issued_invoice_email_is_sent_only_once_even_without_cache(): void
    {
        $user = User::query()->create([
            'name' => 'Invoice Customer',
            'email' => 'invoice@example.com',
            'password' => 'secret',
        ]);
        $invoice = Invoice::query()->create([
            'user_id' => $user->id,
            'invoice_number' => 'INV-FLOW-001',
            'order_number' => 'ORD-FLOW-001',
            'total_amount' => 125,
        ]);

        $preference = (object) [
            'notification_email_enabled' => true,
            'invoices_notifications_enabled' => true,
            'transactional_enabled' => true,
        ];
        $preferences = Mockery::mock(UserEmailPreferenceService::class);
        $preferences->shouldReceive('ensurePreference')->twice()->andReturn($preference);
        $mailer = Mockery::mock(AzureGraphMailService::class);
        $mailer->shouldReceive('sendInvoiceEmail')->once()->andReturnTrue();

        $service = new NotificationService($mailer, $preferences);

        $this->assertTrue($service->sendInvoiceNotification($invoice));
        $this->assertFalse($service->sendInvoiceNotification($invoice->fresh()));
        $this->assertNotNull($invoice->fresh()->issued_email_sent_at);
    }
}
