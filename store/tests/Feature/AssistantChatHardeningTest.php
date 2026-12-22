<?php

namespace Tests\Feature;

use App\Http\Controllers\MessageController;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\User;
use App\Services\Assistant\AssistantToolkit;
use App\Services\Assistant\ConversationMemory;
use App\Services\AzureOpenAiChatService;
use App\Services\RemoteProductImageFetcher;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AssistantChatHardeningTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        DB::purge();
        DB::reconnect();

        config()->set('services.azure_openai.endpoint', '');
        config()->set('services.azure_openai.api_key', '');
        config()->set('services.azure_openai.deployment', '');

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('status')->default('active');
            $table->string('role')->default('customer');
            $table->timestamp('email_verified_at')->nullable();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('status')->default('approved');
            $table->timestamps();
        });

        Schema::create('chat_sessions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('title')->default('New chat');
            $table->timestamp('last_message_at')->nullable();
            $table->boolean('escalated_to_human')->default(false);
            $table->timestamp('escalated_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
        });

        Schema::create('chat_messages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('chat_session_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('role', 20);
            $table->text('content');
            $table->json('actions')->nullable();
            $table->json('attachments')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->foreign('chat_session_id')->references('id')->on('chat_sessions')->onDelete('cascade');
            $table->foreign('user_id')->references('id')->on('users')->onDelete('set null');
        });

        Schema::create('chat_attachments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('chat_message_id')->nullable();
            $table->string('disk', 32)->default('local');
            $table->string('path');
            $table->string('original_name');
            $table->string('mime_type', 128);
            $table->unsignedInteger('size_bytes');
            $table->text('extracted_text')->nullable();
            $table->timestamps();
        });

        Schema::create('app_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('tdsynnex_product_id')->nullable();
            $table->string('tdsynnex_sku_no')->nullable();
            $table->string('vendor_id')->nullable();
            $table->string('product_name')->nullable();
            $table->string('mfg_part_no')->nullable();
            $table->text('description')->nullable();
            $table->decimal('base_price', 12, 2)->default(0);
            $table->decimal('retail_price', 12, 2)->default(0);
            $table->decimal('sale_price', 12, 2)->default(0);
            $table->boolean('is_on_sale')->default(false);
            $table->string('offer_source')->nullable();
            $table->json('images')->nullable();
            $table->boolean('is_available')->nullable();
            $table->integer('quantity')->nullable();
            $table->boolean('is_discontinued')->nullable();
            $table->string('manufacturer')->nullable();
            $table->string('category_segment')->nullable();
            $table->json('specifications')->nullable();
            $table->timestamps();
        });
    }

    public function test_complex_laptop_request_excludes_accessories(): void
    {
        $user = $this->createCustomer('Laptop Search User', 'laptop-search@example.com');
        $this->insertCatalogProduct('LAPTOP-32', 'Contoso Business Notebook 14', 'Business notebook with 32 GB RAM, USB-C power delivery, and three-year warranty.', 1399, 'Laptops');
        $this->insertCatalogProduct('LAPTOP-16', 'Contoso Business Notebook 13', 'Business notebook with 16 GB RAM and USB-C power delivery.', 1099, 'Laptops');
        $this->insertCatalogProduct('USB-HUB', 'Add USB Type-C and three USB Type-A ports to your laptop', 'Portable USB hub for laptop peripherals.', 33.55, 'Computer Accessories');

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'Compare three business laptops under $1,500 with 32 GB RAM, USB-C charging, and a three-year warranty.',
        ]);

        $response->assertOk();
        $productIds = collect($response->json('data.product_suggestions'))->pluck('product_id')->all();
        $this->assertContains('LAPTOP-32', $productIds, json_encode($productIds));
        $this->assertNotContains('LAPTOP-16', $productIds, json_encode($productIds));
        $this->assertNotContains('USB-HUB', $productIds, json_encode($productIds));
    }

    public function test_office_wifi_request_searches_infrastructure_categories(): void
    {
        $user = $this->createCustomer('WiFi Search User', 'wifi-search@example.com');
        $this->insertCatalogProduct('AP-1', 'Ceiling Wireless Access Point', 'WiFi 6 wireless AP for office deployments.', 449, 'Wireless Access Points');
        $this->insertCatalogProduct('ROUTER-1', 'Business Wireless Router', 'Secure wireless gateway for small offices.', 699, 'Routers');
        $this->insertCatalogProduct('SWITCH-1', '48-Port Managed Network Switch', 'Managed Ethernet switch with PoE for access points.', 899, 'Network Switches');

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'I need Wi-Fi coverage for a two-floor office with 80 employees. What equipment should I consider?',
        ]);

        $response->assertOk();
        $productIds = collect($response->json('data.product_suggestions'))->pluck('product_id')->all();
        $this->assertContains('AP-1', $productIds, json_encode($productIds));
        $this->assertContains('ROUTER-1', $productIds, json_encode($productIds));
        $this->assertContains('SWITCH-1', $productIds, json_encode($productIds));
    }

    public function test_multi_category_request_returns_each_requested_product_type(): void
    {
        $user = $this->createCustomer('Bundle Search User', 'bundle-search@example.com');
        $this->insertCatalogProduct('MONITOR-1', '27-inch Business Monitor', 'USB-C office display.', 329, 'Monitors');
        $this->insertCatalogProduct('DOCK-1', 'Universal USB-C Docking Station', 'Laptop dock with dual display support.', 249, 'Docking Stations');
        $this->insertCatalogProduct('HEADSET-1', 'Teams Wireless Headset', 'Business headset with noise-cancelling microphone.', 199, 'Headsets');

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'Find compatible monitors, docks, and headsets for the laptops you just showed me.',
        ]);

        $response->assertOk();
        $productIds = collect($response->json('data.product_suggestions'))->pluck('product_id')->all();
        $this->assertContains('MONITOR-1', $productIds);
        $this->assertContains('DOCK-1', $productIds);
        $this->assertContains('HEADSET-1', $productIds);
    }

    public function test_assistant_chat_marks_fallback_responses_as_degraded(): void
    {
        $companyId = \DB::table('companies')->insertGetId([
            'name' => 'Hardening Co',
            'status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $user = User::query()->create([
            'name' => 'Chat User',
            'email' => 'chat-user@example.com',
            'password' => bcrypt('secret123'),
            'status' => 'active',
            'role' => 'customer',
            'company_id' => $companyId,
            'email_verified_at' => now(),
        ]);

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'How are you?',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.degraded', true)
            ->assertJsonPath('data.status', 'degraded')
            ->assertJsonPath('data.source', 'local_fallback')
            ->assertJsonPath('data.product_suggestions', []);

        $sessionId = $response->json('data.chat_session.id');
        $history = $this->actingAs($user, 'sanctum')->getJson("/api/v1/messages/chats/{$sessionId}");
        $history->assertOk();
        $this->assertTrue((bool) collect($history->json('data.messages'))->last()['degraded']);
    }

    public function test_small_talk_does_not_trigger_product_suggestions(): void
    {
        $companyId = \DB::table('companies')->insertGetId([
            'name' => 'Small Talk Co',
            'status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $user = User::query()->create([
            'name' => 'Small Talk User',
            'email' => 'small-talk@example.com',
            'password' => bcrypt('secret123'),
            'status' => 'active',
            'role' => 'customer',
            'company_id' => $companyId,
            'email_verified_at' => now(),
        ]);

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'What is your name?',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.product_suggestions', []);

        $this->assertStringNotContainsString(
            'matching product',
            strtolower((string) $response->json('data.reply'))
        );
    }

    public function test_general_product_question_does_not_display_catalog_products(): void
    {
        $companyId = \DB::table('companies')->insertGetId([
            'name' => 'General Question Co',
            'status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $user = User::query()->create([
            'name' => 'General Question User',
            'email' => 'general-question@example.com',
            'password' => bcrypt('secret123'),
            'status' => 'active',
            'role' => 'customer',
            'company_id' => $companyId,
            'email_verified_at' => now(),
        ]);

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'Can you explain how long a business laptop should last?',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.product_suggestions', []);

        $this->assertFalse(collect($response->json('data.actions', []))->contains(
            static fn (array $action) => str_contains(strtolower((string) ($action['label'] ?? '')), 'product')
        ));
    }

    public function test_tool_agent_handles_novel_product_wording_but_catalog_owns_facts(): void
    {
        config()->set('services.azure_openai.endpoint', 'https://example.openai.azure.com');
        config()->set('services.azure_openai.api_key', 'test-key');
        config()->set('services.azure_openai.deployment', 'test-deployment');

        $round = 0;

        Http::fake(function ($request) use (&$round) {
            if (++$round === 1) {

                return Http::response([
                    'choices' => [[
                        'message' => [
                            'content' => null,
                            'tool_calls' => [[
                                'id' => 'call_1',
                                'type' => 'function',
                                'function' => [
                                    'name' => 'search_catalog',
                                    'arguments' => json_encode([
                                        'query' => 'wireless collaboration bar',
                                        'category' => 'video conferencing',
                                        'product_kind' => 'device',
                                    ]),
                                ],
                            ]],
                        ],
                    ]],
                ]);
            }

            // The catalogue result must be present before the model is allowed to answer.
            $toolResult = collect((array) data_get($request->data(), 'messages', []))
                ->firstWhere('role', 'tool');
            $this->assertNotNull($toolResult);
            $this->assertStringContainsString('CONF-BAR', (string) $toolResult['content']);

            if ($round === 2) {
                return $this->fakeToolCall('present_bar', 'present_products', ['product_ids' => ['CONF-BAR']]);
            }

            return Http::response([
                'choices' => [[
                    'message' => ['content' => 'The Contoso Wireless Collaboration Bar fits a meeting room like that.'],
                ]],
            ]);
        });

        $user = $this->createCustomer('Novel Wording User', 'novel-wording@example.com');
        $this->insertCatalogProduct('CONF-BAR', 'Contoso Wireless Collaboration Bar', 'Wireless video conferencing device for meeting rooms.', 899, 'Video Conferencing');

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'I need something for wireless meetings where remote participants can see and hear the room.',
        ]);

        $response->assertOk();
        $response->assertJsonPath('data.source', 'tool_agent');
        $response->assertJsonPath('data.product_suggestions.0.product_id', 'CONF-BAR');
        $response->assertJsonPath('data.product_suggestions.0.name', 'Contoso Wireless Collaboration Bar');
        $this->assertSame(899.0, (float) $response->json('data.product_suggestions.0.price'));
    }

    public function test_ai_laptop_conversation_keeps_topic_budget_and_recommendation_context(): void
    {
        $this->assertTrue(\App\Support\ChatIntentSignals::isProductLookupIntent('hi check for me lptops best for my ai project below 1k dollars budget'));
        $user = $this->createCustomer('AI Laptop User', 'ai-laptop@example.com');
        $this->insertCatalogProduct('LAPTOP-900', 'Contoso AI Laptop 15', 'Laptop with NVIDIA graphics for entry-level AI development.', 899, 'Laptops');
        $this->insertCatalogProduct('LAPTOP-1500', 'Contoso Deep Learning Laptop 16', 'Laptop with NVIDIA RTX graphics and 32 GB RAM for deep learning.', 1499, 'Laptops');
        $this->insertCatalogProduct('PROJECTOR-1', 'Portable Presentation Projector', 'Portable projector for presentations.', 1001, 'Projectors');
        $this->insertCatalogProduct('LAPTOP-CORD', '6ft Laptop Power Cord', 'Power cord for most laptop power bricks.', 6, 'Computer Accessories', 'StarTech');
        $this->insertCatalogProduct('LAPTOP-BAG', 'Classic Laptop Topload Bag', 'Padded laptop compartment and carrying handle.', 27, 'Computer Accessories', 'Targus');
        $this->insertCatalogProduct('LAPTOP-HUB', 'USB Hub for Laptop', 'Adds USB ports to a laptop.', 34, 'Computer Accessories', 'StarTech');
        $this->insertCatalogProduct('LAPTOP-KVM', 'Portable KVM Console for Laptop', 'Use a laptop to access servers and devices.', 603, 'Computer Accessories', 'StarTech');

        $first = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'hi check for me lptops best for my ai project below 1k dollars budget',
        ])->assertOk();
        $sessionId = (int) $first->json('data.chat_session.id');
        $firstIds = collect($first->json('data.product_suggestions'))->pluck('product_id');
        $this->assertContains('LAPTOP-900', $firstIds, json_encode($first->json('data')));
        $this->assertNotContains('PROJECTOR-1', $firstIds, json_encode($firstIds->values()->all()));
        foreach (['LAPTOP-CORD', 'LAPTOP-BAG', 'LAPTOP-HUB', 'LAPTOP-KVM'] as $accessoryId) {
            $this->assertNotContains($accessoryId, $firstIds, json_encode($first->json('data')));
        }

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'deep learning',
            'chat_session_id' => $sessionId,
        ])->assertOk();

        $budget = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'check for 1500',
            'chat_session_id' => $sessionId,
        ])->assertOk();
        $budgetIds = collect($budget->json('data.product_suggestions'))->pluck('product_id');
        $this->assertContains('LAPTOP-1500', $budgetIds, json_encode($budget->json('data')));
        $this->assertNotContains('PROJECTOR-1', $budgetIds, json_encode($budgetIds->values()->all()));

        $cart = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'can you add it to cart',
            'chat_session_id' => $sessionId,
        ])->assertOk();
        $this->assertSame('local_product_cart', $cart->json('data.source'));
        $this->assertSame('add_to_cart', $cart->json('data.cart_operation.type'));
        $this->assertNotEmpty($cart->json('data.product_suggestions'));

        $recommendation = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'i need your recommendation i will go with what you recommend',
            'chat_session_id' => $sessionId,
        ])->assertOk();
        $this->assertSame('local_product_recommendation_follow_up', $recommendation->json('data.source'));
        $this->assertCount(1, $recommendation->json('data.product_suggestions'));
        $this->assertStringContainsString('LAPTOP', (string) $recommendation->json('data.product_suggestions.0.product_id'));
    }

    public function test_real_laptop_correction_replaces_stale_monitor_context(): void
    {
        $user = $this->createCustomer('Context Replacement User', 'context-replacement@example.com');
        $this->insertCatalogProduct('MONITOR-CONTEXT', 'Contoso Business Monitor', '24-inch office monitor.', 250, 'Monitors');
        $this->insertCatalogProduct('LAPTOP-CORD-CONTEXT', 'Laptop Power Cord', 'Power cord for laptop adapters.', 8, 'Computer Accessories', 'StarTech');

        $first = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'Show me monitors under $1500.',
        ])->assertOk();
        $sessionId = (int) $first->json('data.chat_session.id');

        $recommendation = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'Which one do you recommend?',
            'chat_session_id' => $sessionId,
        ])->assertOk();
        $this->assertSame('MONITOR-CONTEXT', $recommendation->json('data.product_suggestions.0.product_id'));

        $quote = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'Generate the quote for the item.',
            'chat_session_id' => $sessionId,
        ])->assertOk();
        $this->assertSame('local_product_cart', $quote->json('data.source'));
        $this->assertSame('prepare_quote', $quote->json('data.cart_operation.type'));
        $this->assertSame('MONITOR-CONTEXT', $quote->json('data.cart_operation.items.0.productId'));
        $this->assertSame('MONITOR-CONTEXT', $quote->json('data.product_suggestions.0.product_id'));
        $this->assertFalse(str_contains(strtolower((string) $quote->json('data.reply')), 'quote(s) on record'));

        $laptop = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'I need a real laptop, not accessories.',
            'chat_session_id' => $sessionId,
        ])->assertOk();
        $this->assertSame([], $laptop->json('data.product_suggestions'));
        $this->assertStringNotContainsString('MONITOR-CONTEXT', json_encode($laptop->json('data')));
        $this->assertStringNotContainsString('LAPTOP-CORD-CONTEXT', json_encode($laptop->json('data')));
    }

    public function test_non_product_planner_result_cannot_activate_catalog_search(): void
    {
        config()->set('services.azure_openai.endpoint', 'https://example.openai.azure.com');
        config()->set('services.azure_openai.api_key', 'test-key');
        config()->set('services.azure_openai.deployment', 'test-deployment');
        Http::fake([
            '*' => Http::response([
                'choices' => [[
                    'message' => ['content' => json_encode([
                        'is_product_request' => false,
                        'query' => '',
                        'product_type' => null,
                        'constraints' => [],
                        'operation' => 'none',
                        'selection' => 'none',
                        'is_follow_up' => false,
                    ])],
                ]],
            ]),
        ]);

        $user = $this->createCustomer('Planner Boundary User', 'planner-boundary@example.com');
        $this->insertCatalogProduct('BOUNDARY-1', 'Boundary Product', 'A product that must not be returned.', 100, 'Miscellaneous');

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'I am planning a better way to organize our meeting room.',
        ]);

        $response->assertOk()->assertJsonPath('data.product_suggestions', []);
    }

    public function test_current_question_is_not_duplicated_in_azure_history(): void
    {
        config()->set('services.azure_openai.endpoint', 'https://example.openai.azure.com');
        config()->set('services.azure_openai.api_key', 'test-key');
        config()->set('services.azure_openai.deployment', 'test-deployment');

        $capturedBody = null;
        Http::fake(function ($request) use (&$capturedBody) {
            $capturedBody = $request->data();

            return Http::response([
                'choices' => [[
                    'message' => ['content' => 'A concise answer from Mela.'],
                ]],
            ]);
        });

        $companyId = DB::table('companies')->insertGetId([
            'name' => 'History Co',
            'status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $user = User::query()->create([
            'name' => 'History User',
            'email' => 'history-user@example.com',
            'password' => bcrypt('secret123'),
            'status' => 'active',
            'role' => 'customer',
            'company_id' => $companyId,
            'email_verified_at' => now(),
        ]);

        $question = 'Explain endpoint detection and response for my team.';
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => $question,
        ])->assertOk();

        $this->assertSame(1, substr_count((string) json_encode($capturedBody), $question));
    }

    public function test_general_support_prompt_does_not_send_account_records_to_azure(): void
    {
        config()->set('services.azure_openai.endpoint', 'https://example.openai.azure.com');
        config()->set('services.azure_openai.api_key', 'test-key');
        config()->set('services.azure_openai.deployment', 'test-deployment');

        $capturedBody = null;
        Http::fake(function ($request) use (&$capturedBody) {
            $capturedBody = $request->data();

            return Http::response([
                'choices' => [[
                    'message' => ['content' => 'A business laptop commonly lasts three to five years.'],
                ]],
            ]);
        });

        $context = [
            'customer' => ['name' => 'Privacy User'],
            'summary' => [
                'open_invoice_count' => 1,
                'open_invoice_total' => 9876.54,
            ],
            'recent_orders' => [[
                'order_number' => 'PRIVATE-ORDER-123',
                'status' => 'processing',
                'total_amount' => 9876.54,
            ]],
            'completed_paid_quotes' => [[
                'quote_id' => 'PRIVATE-QUOTE-456',
                'total_amount' => 9876.54,
            ]],
            'recent_invoices' => [[
                'invoice_number' => 'PRIVATE-INVOICE-789',
                'remaining_amount' => 9876.54,
            ]],
            'product_suggestions' => [],
            'product_intent' => false,
            'smart_intent' => 'general_support',
        ];

        $service = new AzureOpenAiChatService();
        $result = $service->orchestrate('How long should a business laptop last?', $context);

        $payload = json_encode($capturedBody);
        $this->assertSame('general_support', $result['intent']);
        $this->assertStringNotContainsString('PRIVATE-ORDER-123', $payload);
        $this->assertStringNotContainsString('PRIVATE-QUOTE-456', $payload);
        $this->assertStringNotContainsString('PRIVATE-INVOICE-789', $payload);
        $this->assertStringNotContainsString('9876.54', $payload);

        $service->orchestrate('Explain the difference between an invoice and a quote.', $context);
        $informationalPayload = json_encode($capturedBody);
        $this->assertStringNotContainsString('PRIVATE-ORDER-123', $informationalPayload);
        $this->assertStringNotContainsString('PRIVATE-QUOTE-456', $informationalPayload);
        $this->assertStringNotContainsString('PRIVATE-INVOICE-789', $informationalPayload);
        $this->assertStringNotContainsString('9876.54', $informationalPayload);
    }

    public function test_azure_failure_is_reported_as_a_degraded_response(): void
    {
        config()->set('services.azure_openai.endpoint', 'https://example.openai.azure.com');
        config()->set('services.azure_openai.api_key', 'test-key');
        config()->set('services.azure_openai.deployment', 'test-deployment');
        Http::fake(['*' => Http::response(['error' => 'temporary failure'], 503)]);

        $result = (new AzureOpenAiChatService())->orchestrate(
            'How should I secure an office network?',
            [
                'customer' => ['name' => 'Network User'],
                'summary' => [],
                'recent_orders' => [],
                'completed_paid_quotes' => [],
                'recent_invoices' => [],
                'product_suggestions' => [],
                'product_intent' => false,
                'smart_intent' => 'general_support',
            ]
        );

        $this->assertTrue($result['degraded']);
        $this->assertSame('general_support', $result['intent']);
        $this->assertNotEmpty($result['reply']);
    }

    public function test_assistant_chat_endpoint_declares_throttle_middleware(): void
    {
        $route = collect(Route::getRoutes())->first(static function ($candidate) {
            return in_array('POST', $candidate->methods(), true)
                && $candidate->uri() === 'api/v1/messages/assistant/chat';
        });

        $this->assertNotNull($route);
        $this->assertContains('throttle:30,1', $route->gatherMiddleware());
    }

    public function test_due_questions_return_natural_reply_without_action_buttons(): void
    {
        $companyId = \DB::table('companies')->insertGetId([
            'name' => 'Due Co',
            'status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $user = User::query()->create([
            'name' => 'Due User',
            'email' => 'due-user@example.com',
            'password' => bcrypt('secret123'),
            'status' => 'active',
            'role' => 'customer',
            'company_id' => $companyId,
            'email_verified_at' => now(),
        ]);

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'how much is due for the order/quotes',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.actions', []);
    }

    public function test_mixed_account_summary_question_avoids_forced_quote_buttons(): void
    {
        $companyId = \DB::table('companies')->insertGetId([
            'name' => 'Mixed Co',
            'status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $user = User::query()->create([
            'name' => 'Mixed User',
            'email' => 'mixed-user@example.com',
            'password' => bcrypt('secret123'),
            'status' => 'active',
            'role' => 'customer',
            'company_id' => $companyId,
            'email_verified_at' => now(),
        ]);

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'check my quotes and orders',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.actions', []);
    }

    public function test_greeting_after_quote_turn_does_not_get_forced_back_to_quote_agent(): void
    {
        $companyId = \DB::table('companies')->insertGetId([
            'name' => 'Greeting Co',
            'status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $user = User::query()->create([
            'name' => 'Greeting User',
            'email' => 'greeting-user@example.com',
            'password' => bcrypt('secret123'),
            'status' => 'active',
            'role' => 'customer',
            'company_id' => $companyId,
            'email_verified_at' => now(),
        ]);

        $first = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'check my quotes',
        ]);

        $first->assertOk()->assertJsonPath('success', true);
        $chatSessionId = (int) ($first->json('data.chat_session.id') ?? 0);
        $this->assertGreaterThan(0, $chatSessionId);

        $second = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'hi',
            'chat_session_id' => $chatSessionId,
        ]);

        $second->assertOk()->assertJsonPath('success', true);
        $reply = strtolower((string) $second->json('data.reply'));
        $this->assertStringNotContainsString('you have **', $reply);
        $this->assertStringNotContainsString('quote(s) on record', $reply);
    }

    public function test_product_conversation_preserves_cards_and_allows_category_changes(): void
    {
        $user = $this->createCustomer('Product Continuity User', 'product-continuity@example.com');
        $this->insertCatalogProduct('AP-6', 'Office Wi-Fi 6 Access Point', 'Wi-Fi 6 wireless access point for offices.', 449, 'Wireless Access Points');
        $this->insertCatalogProduct('AP-6E', 'Office Wi-Fi 6E Access Point', 'Wi-Fi 6E wireless access point for dense offices.', 749, 'Wireless Access Points');
        $this->insertCatalogProduct('SWITCH-POE', '24-Port Managed PoE Switch', 'Managed PoE network switch for wireless access points.', 699, 'Network Switches');

        $first = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'Show wireless access points and managed PoE switches for our office.',
        ])->assertOk();

        $sessionId = (int) $first->json('data.chat_session.id');
        $firstIds = collect($first->json('data.product_suggestions'))->pluck('product_id');
        $this->assertContains('AP-6', $firstIds, json_encode($firstIds->values()->all()));
        $this->assertContains('SWITCH-POE', $firstIds, json_encode($firstIds->values()->all()));

        foreach ([
            'Include both Wi-Fi 6 and Wi-Fi 6E options.',
            'Show me their images please.',
            'Provide a description and price for each product.',
            'Give me the links to those products.',
            'Exclude accessories and discontinued products.',
        ] as $followUp) {
            $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
                'message' => $followUp,
                'chat_session_id' => $sessionId,
            ]);

            $response->assertOk();
            $this->assertSame('local_product_context_follow_up', $response->json('data.source'), $followUp);
            $this->assertNotEmpty($response->json('data.product_suggestions'), $followUp);
            $this->assertFalse(collect($response->json('data.actions', []))->contains(
                static fn (array $action) => in_array($action['label'] ?? '', ['Open quotes', 'Open orders', 'See all invoices'], true)
            ));
        }

        $switchResponse = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'Find a compatible managed PoE switch for that access point.',
            'chat_session_id' => $sessionId,
        ])->assertOk();
        $switchIds = collect($switchResponse->json('data.product_suggestions'))->pluck('product_id');
        $this->assertSame(['SWITCH-POE'], $switchIds->values()->all());

        $quoteResponse = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'Add the best access point and switch to a quote.',
            'chat_session_id' => $sessionId,
        ]);

        $quoteResponse->assertOk()->assertJsonPath('data.source', 'local_product_context_follow_up');
        $quoteIds = collect($quoteResponse->json('data.product_suggestions'))->pluck('product_id');
        $this->assertTrue($quoteIds->contains('SWITCH-POE'));
        $this->assertTrue($quoteIds->contains(fn (string $id) => str_starts_with($id, 'AP-')));
        $this->assertFalse(collect($quoteResponse->json('data.actions', []))->contains(
            static fn (array $action) => ($action['label'] ?? '') === 'Open quotes'
        ));
    }

    public function test_printer_flow_refines_recommends_shows_specs_and_prepares_quote(): void
    {
        $user = $this->createCustomer('Printer Flow User', 'printer-flow@example.com');
        $this->insertCatalogProduct('CANON-COLOR', 'Canon Color Laser Printer', 'Duplex color laser printer with economical toner.', 799, 'Printers', 'Canon');
        $this->insertCatalogProduct('HP-COLOR', 'HP Enterprise Color Laser Printer', 'High-volume duplex color laser printer.', 1199, 'Printers', 'HP');
        $this->insertCatalogProduct('BROTHER-MONO', 'Brother Mono Laser Printer', 'Compact monochrome laser printer.', 399, 'Printers', 'Brother');
        $this->insertCatalogProduct('BROTHER-LABEL', 'Brother Wireless Label Printer', 'Desktop laminated label printer.', 476, 'Printers', 'Brother');
        $this->insertCatalogProduct('XEROX-TONER', 'Xerox Waste Toner Bottle', 'Waste toner bottle for a color printer.', 17, 'Printer Supplies', 'Xerox');

        $first = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'Show me color laser printers for a small accounting office.',
        ])->assertOk();
        $sessionId = (int) $first->json('data.chat_session.id');
        $firstIds = collect($first->json('data.product_suggestions'))->pluck('product_id');
        $this->assertContains('CANON-COLOR', $firstIds);
        $this->assertContains('HP-COLOR', $firstIds);
        $this->assertNotContains('BROTHER-MONO', $firstIds);
        $this->assertNotContains('BROTHER-LABEL', $firstIds);
        $this->assertNotContains('XEROX-TONER', $firstIds);

        $refined = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'Show Canon printers under $900.',
            'chat_session_id' => $sessionId,
        ])->assertOk();
        $this->assertSame(
            ['CANON-COLOR'],
            collect($refined->json('data.product_suggestions'))->pluck('product_id')->values()->all()
        );

        $recommended = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'Which one would you recommend for low running costs?',
            'chat_session_id' => $sessionId,
        ])->assertOk();
        $this->assertSame('CANON-COLOR', $recommended->json('data.product_suggestions.0.product_id'));
        $this->assertCount(1, $recommended->json('data.product_suggestions'));
        $this->assertSame('local_product_recommendation_follow_up', $recommended->json('data.source'));

        $specifications = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'Show its specifications.',
            'chat_session_id' => $sessionId,
        ]);
        $specifications->assertOk();
        $this->assertSame('local_product_context_follow_up', $specifications->json('data.source'));
        $this->assertSame('CANON-COLOR', $specifications->json('data.product_suggestions.0.product_id'));
        $this->assertCount(1, $specifications->json('data.product_suggestions'));

        $quote = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'Add that printer to a quote.',
            'chat_session_id' => $sessionId,
        ]);
        $quote->assertOk()->assertJsonPath('data.source', 'local_product_context_follow_up');
        $this->assertSame('CANON-COLOR', $quote->json('data.product_suggestions.0.product_id'));
        $this->assertCount(1, $quote->json('data.product_suggestions'));
        $this->assertFalse(collect($quote->json('data.actions', []))->contains(
            static fn (array $action) => ($action['label'] ?? '') === 'Open quotes'
        ));
    }

    #[DataProvider('azureChatEndpoints')]
    public function test_agent_uses_the_correct_chat_endpoint(string $endpoint, string $expectedUrl, bool $usesModel): void
    {
        config()->set('services.azure_openai', [
            'endpoint' => $endpoint,
            'api_key' => 'test-key',
            'deployment' => 'test-deployment',
            'api_version' => '2024-10-21',
        ]);

        Http::preventStrayRequests();
        Http::fake([
            $expectedUrl => Http::response([
                'choices' => [['message' => ['content' => 'Hello from the live agent.']]],
            ]),
        ]);

        $user = $this->createCustomer('Endpoint User', 'endpoint@example.com');

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'Hi',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.source', 'tool_agent')
            ->assertJsonPath('data.degraded', false)
            ->assertJsonPath('data.reply', 'Hello from the live agent.');

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === $expectedUrl
            && $request->hasHeader('api-key', 'test-key')
            && ($usesModel
                ? $request['model'] === 'test-deployment'
                : !array_key_exists('model', $request->data()))
            && !empty($request['tools']));

        $history = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/messages/chats/' . $response->json('data.chat_session.id'));
        $history->assertOk();
        $this->assertFalse(collect($history->json('data.messages'))->last()['degraded']);
    }

    public static function azureChatEndpoints(): array
    {
        $host = 'https://example.openai.azure.com';
        $v1Url = $host . '/openai/v1/chat/completions';

        return [
            'legacy resource' => [$host, $host . '/openai/deployments/test-deployment/chat/completions?api-version=2024-10-21', false],
            'Foundry v1 base' => [$host . '/openai/v1', $v1Url, true],
            'Foundry responses URL' => [$host . '/openai/v1/responses', $v1Url, true],
            'Foundry responses URL with whitespace and trailing slash' => [' ' . $host . '/openai/v1/responses/ ', $v1Url, true],
        ];
    }

    public function test_agent_negotiates_parameters_a_deployment_rejects(): void
    {
        config()->set('services.azure_openai.endpoint', 'https://example.openai.azure.com');
        config()->set('services.azure_openai.api_key', 'test-key');
        config()->set('services.azure_openai.deployment', 'test-deployment');

        $payloads = [];

        Http::fake(function ($request) use (&$payloads) {
            $payload = $request->data();
            $payloads[] = $payload;

            if (array_key_exists('max_tokens', $payload)) {
                return Http::response([
                    'error' => [
                        'message' => "Unsupported parameter: 'max_tokens' is not supported with this model. Use 'max_completion_tokens' instead.",
                        'code' => 'unsupported_parameter',
                        'param' => 'max_tokens',
                    ],
                ], 400);
            }

            if (array_key_exists('temperature', $payload)) {
                return Http::response([
                    'error' => [
                        'message' => "Unsupported value: 'temperature' does not support 0.5 with this model.",
                        'code' => 'unsupported_value',
                        'param' => 'temperature',
                    ],
                ], 400);
            }

            if (($payload['reasoning_effort'] ?? null) !== 'none') {
                return Http::response([
                    'error' => [
                        'message' => "Function tools are supported only when 'reasoning_effort' is 'none'.",
                        'code' => 'unsupported_value',
                        'param' => 'reasoning_effort',
                    ],
                ], 400);
            }

            return Http::response([
                'choices' => [['message' => ['content' => 'All set — what would you like to look at?']]],
            ]);
        });

        $user = $this->createCustomer('Parameter Profile User', 'parameter-profile@example.com');

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'Hi',
        ]);

        $response->assertOk();
        $response->assertJsonPath('data.source', 'tool_agent');
        $response->assertJsonPath('data.degraded', false);
        $response->assertJsonPath('data.reply', 'All set — what would you like to look at?');

        $accepted = end($payloads);
        $this->assertArrayNotHasKey('max_tokens', $accepted);
        $this->assertArrayNotHasKey('temperature', $accepted);
        $this->assertSame(700, $accepted['max_completion_tokens']);
        $this->assertSame('none', $accepted['reasoning_effort']);
        $this->assertCount(4, $payloads);

        // The learned shape is reused, so later turns cost no extra round trips.
        $payloads = [];
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'Thanks',
            'chat_session_id' => (int) $response->json('data.chat_session.id'),
        ])->assertOk()->assertJsonPath('data.source', 'tool_agent')->assertJsonPath('data.degraded', false);
        $this->assertCount(1, $payloads);
    }

    public function test_quantity_follow_up_resolves_the_product_staged_earlier(): void
    {
        config()->set('services.azure_openai.endpoint', 'https://example.openai.azure.com');
        config()->set('services.azure_openai.api_key', 'test-key');
        config()->set('services.azure_openai.deployment', 'test-deployment');

        $systemPrompts = [];
        $round = 0;

        Http::fake(function ($request) use (&$round, &$systemPrompts) {
            $systemPrompts[] = (string) data_get($request->data(), 'messages.0.content', '');
            $round++;

            if ($round === 1) {
                return $this->fakeToolCall('call_add', 'add_to_cart', ['product_id' => 'DOCK-1', 'quantity' => 1]);
            }

            if ($round === 3) {
                // The follow-up carries no identifier, exactly as a customer would phrase it.
                return $this->fakeToolCall('call_qty', 'update_cart_quantity', ['quantity' => 5]);
            }

            return Http::response([
                'choices' => [['message' => ['content' => 'Done.']]],
            ]);
        });

        $user = $this->createCustomer('Quantity Follow Up User', 'quantity-followup@example.com');
        $this->insertCatalogProduct('DOCK-1', 'Contoso Thunderbolt Dock', 'Thunderbolt docking station.', 249, 'Docking Stations');

        $first = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'Add that dock to my cart.',
        ])->assertOk();

        $second = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'update the quantity to 5',
            'chat_session_id' => (int) $first->json('data.chat_session.id'),
        ])->assertOk();

        $second->assertJsonPath('data.cart_operations.0.type', 'set_cart_quantity');
        $second->assertJsonPath('data.cart_operations.0.items.0.productId', 'DOCK-1');
        $second->assertJsonPath('data.cart_operations.0.items.0.quantity', 5);

        // The staged item is carried into the prompt so the model can reference it directly.
        $this->assertStringContainsString('DOCK-1', end($systemPrompts));
    }

    public function test_cart_totals_come_from_the_catalogue_not_the_client_payload(): void
    {
        config()->set('services.azure_openai.endpoint', 'https://example.openai.azure.com');
        config()->set('services.azure_openai.api_key', 'test-key');
        config()->set('services.azure_openai.deployment', 'test-deployment');

        $round = 0;
        $cartToolResult = null;

        Http::fake(function ($request) use (&$round, &$cartToolResult) {
            foreach ((array) data_get($request->data(), 'messages', []) as $message) {
                if (($message['role'] ?? '') === 'tool') {
                    $cartToolResult = json_decode((string) $message['content'], true);
                }
            }

            if (++$round === 1) {
                return $this->fakeToolCall('call_cart', 'view_cart', []);
            }

            return Http::response([
                'choices' => [['message' => ['content' => 'Your cart subtotal is $1,269.10.']]],
            ]);
        });

        $user = $this->createCustomer('Cart Total User', 'cart-total@example.com');
        $this->insertCatalogProduct('MON-27', 'ViewSonic VG2755 27 inch Monitor', '27 inch business monitor.', 253.82, 'Monitors');
        $this->insertCatalogProduct('LAP-1', 'Lenovo ThinkPad E14 Gen 7', 'Business laptop.', 1175, 'Laptops');

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'What is my cart subtotal?',
            'cart' => [
                ['productId' => 'MON-27', 'quantity' => 5],
                // A tampered price must be ignored; only id and quantity are trusted.
                ['productId' => 'LAP-1', 'quantity' => 2, 'price' => 1],
            ],
        ]);

        $response->assertOk();
        $response->assertJsonPath('data.source', 'tool_agent');

        $this->assertSame(2, $cartToolResult['line_count']);
        $this->assertSame(7, $cartToolResult['total_units']);
        $this->assertSame(3619.10, $cartToolResult['subtotal_usd']);
        $this->assertSame(1269.10, $cartToolResult['lines'][0]['line_total_usd']);
        $this->assertEqualsWithDelta(1175.0, $cartToolResult['lines'][1]['unit_price_usd'], 0.001);
    }

    public function test_agent_can_remove_a_cart_line_but_only_one_that_exists(): void
    {
        config()->set('services.azure_openai.endpoint', 'https://example.openai.azure.com');
        config()->set('services.azure_openai.api_key', 'test-key');
        config()->set('services.azure_openai.deployment', 'test-deployment');

        $round = 0;
        $toolResults = [];

        Http::fake(function ($request) use (&$round, &$toolResults) {
            foreach ((array) data_get($request->data(), 'messages', []) as $message) {
                if (($message['role'] ?? '') === 'tool') {
                    $toolResults[] = (string) $message['content'];
                }
            }

            $round++;

            if ($round === 1) {
                return $this->fakeToolCall('call_absent', 'remove_from_cart', ['product_id' => 'NOT-IN-CART']);
            }

            if ($round === 2) {
                return $this->fakeToolCall('call_remove', 'remove_from_cart', ['product_id' => 'LAP-1']);
            }

            return Http::response([
                'choices' => [['message' => ['content' => 'Removed the ThinkPad from your cart.']]],
            ]);
        });

        $user = $this->createCustomer('Cart Remove User', 'cart-remove@example.com');
        $this->insertCatalogProduct('LAP-1', 'Lenovo ThinkPad E14 Gen 7', 'Business laptop.', 1175, 'Laptops');

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'remove it from the cart',
            'cart' => [['productId' => 'LAP-1', 'quantity' => 5]],
        ]);

        $response->assertOk();
        $response->assertJsonPath('data.cart_operations.0.type', 'remove_from_cart');
        $response->assertJsonPath('data.cart_operations.0.items.0.productId', 'LAP-1');
        $this->assertStringContainsString('not in the cart', $toolResults[0] ?? '');
    }

    public function test_clearing_several_cart_lines_returns_every_removal(): void
    {
        config()->set('services.azure_openai.endpoint', 'https://example.openai.azure.com');
        config()->set('services.azure_openai.api_key', 'test-key');
        config()->set('services.azure_openai.deployment', 'test-deployment');

        $round = 0;
        $toolResults = [];

        Http::fake(function ($request) use (&$round, &$toolResults) {
            // Each request replays every prior tool result, so keep only the latest snapshot.
            $toolResults = collect((array) data_get($request->data(), 'messages', []))
                ->where('role', 'tool')
                ->map(static fn (array $message) => json_decode((string) $message['content'], true))
                ->values()
                ->all();

            $round++;

            if ($round === 1) {
                return $this->fakeToolCall('remove_a', 'remove_from_cart', ['product_id' => 'LAP-1']);
            }

            if ($round === 2) {
                return $this->fakeToolCall('remove_b', 'remove_from_cart', ['product_id' => 'MON-27']);
            }

            if ($round === 3) {
                // A third removal must fail: the working cart is already empty.
                return $this->fakeToolCall('remove_c', 'remove_from_cart', ['product_id' => 'LAP-1']);
            }

            return Http::response([
                'choices' => [['message' => ['content' => 'Your cart is now empty.']]],
            ]);
        });

        $user = $this->createCustomer('Cart Clear User', 'cart-clear@example.com');
        $this->insertCatalogProduct('LAP-1', 'Lenovo ThinkPad E14 Gen 7', 'Business laptop.', 1175, 'Laptops');
        $this->insertCatalogProduct('MON-27', 'ViewSonic VG2755 27 inch Monitor', '27 inch business monitor.', 253.82, 'Monitors');

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'clear the cart',
            'cart' => [
                ['productId' => 'LAP-1', 'quantity' => 5],
                ['productId' => 'MON-27', 'quantity' => 5],
            ],
        ]);

        $response->assertOk();

        // Both removals must reach the browser; the old single-slot payload dropped the first.
        $this->assertCount(2, $response->json('data.cart_operations'));
        $this->assertSame(
            ['LAP-1', 'MON-27'],
            collect($response->json('data.cart_operations'))->pluck('items.0.productId')->all()
        );
        $this->assertTrue($toolResults[0]['ok']);
        $this->assertTrue($toolResults[1]['ok']);
        $this->assertFalse($toolResults[2]['ok']);
    }

    public function test_uploaded_image_is_sent_to_the_model_as_vision_input(): void
    {
        config()->set('services.azure_openai.endpoint', 'https://example.openai.azure.com');
        config()->set('services.azure_openai.api_key', 'test-key');
        config()->set('services.azure_openai.deployment', 'test-deployment');
        \Illuminate\Support\Facades\Storage::fake('local');

        $userContent = null;
        Http::fake(function ($request) use (&$userContent) {
            $userContent = collect((array) data_get($request->data(), 'messages', []))
                ->last(static fn (array $message) => ($message['role'] ?? '') === 'user')['content'] ?? null;

            return Http::response([
                'choices' => [['message' => ['content' => 'That looks like a Lenovo ThinkPad label.']]],
            ]);
        });

        $user = $this->createCustomer('Attachment User', 'attachment@example.com');

        $upload = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/attachments', [], []);
        $upload->assertStatus(422);

        $image = \Illuminate\Http\UploadedFile::fake()->image('label.png', 40, 40);
        $uploaded = $this->actingAs($user, 'sanctum')->post('/api/v1/messages/assistant/attachments', ['file' => $image]);
        $uploaded->assertOk();
        $uploaded->assertJsonPath('data.is_image', true);
        $attachmentId = (int) $uploaded->json('data.id');

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'What is in this photo?',
            'attachment_ids' => [$attachmentId],
        ]);

        $response->assertOk();
        $response->assertJsonPath('data.source', 'tool_agent');

        // The bytes must reach the model as a vision part, not just the filename.
        $this->assertIsArray($userContent);
        $types = collect($userContent)->pluck('type')->all();
        $this->assertContains('image_url', $types);
        $this->assertStringStartsWith('data:image/', collect($userContent)->firstWhere('type', 'image_url')['image_url']['url']);
    }

    public function test_attachments_are_private_to_their_owner(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');

        $owner = $this->createCustomer('Attachment Owner', 'attachment-owner@example.com');
        $stranger = $this->createCustomer('Attachment Stranger', 'attachment-stranger@example.com');

        $uploaded = $this->actingAs($owner, 'sanctum')->post('/api/v1/messages/assistant/attachments', [
            'file' => \Illuminate\Http\UploadedFile::fake()->image('private.png'),
        ]);
        $uploaded->assertOk();
        $attachmentId = (int) $uploaded->json('data.id');
        $signedUrl = (string) $uploaded->json('data.url');

        // The link is signed, so it loads in an <img> tag, but cannot be forged or guessed.
        // It must also be relative: APP_URL may point at a different host than the SPA, and the
        // page CSP only allows same-origin images.
        $this->assertStringStartsWith('/api/v1/messages/assistant/attachments/', $signedUrl);
        $this->assertStringContainsString('signature=', $signedUrl);
        $this->get($signedUrl)->assertOk();
        $this->get("/api/v1/messages/assistant/attachments/{$attachmentId}")->assertForbidden();
        $this->get("/api/v1/messages/assistant/attachments/{$attachmentId}?signature=deadbeef&expires=9999999999")->assertForbidden();

        // A stranger also cannot attach someone else's upload to their own message.
        config()->set('services.azure_openai.endpoint', '');
        $this->actingAs($stranger, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'Read this',
            'attachment_ids' => [$attachmentId],
        ])->assertOk();

        $this->assertSame(
            $owner->id,
            (int) \Illuminate\Support\Facades\DB::table('chat_attachments')->where('id', $attachmentId)->value('user_id')
        );
    }

    public function test_executable_uploads_are_rejected(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');

        $user = $this->createCustomer('Bad Upload User', 'bad-upload@example.com');

        $this->actingAs($user, 'sanctum')->post('/api/v1/messages/assistant/attachments', [
            'file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('shell.php', '<?php echo 1;'),
        ], ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_every_tool_schema_is_valid_json_for_the_api(): void
    {
        $user = $this->createCustomer('Schema User', 'schema@example.com');
        $toolkit = new \App\Services\Assistant\AssistantToolkit($user, static fn () => []);

        $definitions = $toolkit->definitions();
        $this->assertNotEmpty($definitions);

        foreach ($definitions as $tool) {
            $name = $tool['function']['name'];
            $parameters = $tool['function']['parameters'];

            $this->assertSame('object', $parameters['type'], $name);
            // A parameterless tool must still encode properties as {}; [] is rejected outright
            // and makes the API refuse the entire request.
            $this->assertStringStartsWith(
                '{',
                json_encode($parameters['properties']),
                "{$name} must encode properties as a JSON object"
            );
        }
    }

    public function test_agent_sends_a_schema_the_api_accepts_for_parameterless_tools(): void
    {
        config()->set('services.azure_openai.endpoint', 'https://example.openai.azure.com');
        config()->set('services.azure_openai.api_key', 'test-key');
        config()->set('services.azure_openai.deployment', 'test-deployment');

        $sentTools = null;

        Http::fake(function ($request) use (&$sentTools) {
            $sentTools = data_get($request->data(), 'tools');

            return Http::response([
                'choices' => [['message' => ['content' => 'Hello.']]],
            ]);
        });

        $user = $this->createCustomer('Schema Wire User', 'schema-wire@example.com');

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'Hi',
        ])->assertOk()->assertJsonPath('data.source', 'tool_agent');

        $viewCart = collect($sentTools)->firstWhere('function.name', 'view_cart');
        $this->assertNotNull($viewCart);
        $this->assertStringContainsString('"properties":{}', json_encode($viewCart['function']['parameters']));
    }

    public function test_super_admins_can_see_escalated_chats(): void
    {
        $customer = $this->createCustomer('Escalating Customer', 'escalating@example.com');

        $sessionId = \Illuminate\Support\Facades\DB::table('chat_sessions')->insertGetId([
            'user_id' => $customer->id,
            'title' => 'Needs a human',
            'escalated_to_human' => true,
            'escalated_at' => now(),
            'resolved_at' => null,
            'last_message_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach (['super_admin', 'admin'] as $role) {
            $admin = $this->createCustomer("Chat {$role}", "chat-{$role}@example.com");
            \Illuminate\Support\Facades\DB::table('users')->where('id', $admin->id)->update(['role' => $role]);
            $admin->refresh();

            $response = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/chats?resolved=false');
            $response->assertOk();
            $this->assertContains(
                $sessionId,
                collect($response->json('data'))->pluck('id')->all(),
                "{$role} could not see the escalated chat"
            );

            $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/chats/unread-count')
                ->assertOk()
                ->assertJsonPath('count', 1);
        }

        // A normal customer must still be refused.
        $this->actingAs($customer, 'sanctum')->getJson('/api/v1/admin/chats?resolved=false')->assertForbidden();
    }

    public function test_tool_agent_cart_action_requires_a_real_catalog_product(): void
    {
        config()->set('services.azure_openai.endpoint', 'https://example.openai.azure.com');
        config()->set('services.azure_openai.api_key', 'test-key');
        config()->set('services.azure_openai.deployment', 'test-deployment');

        $round = 0;
        $toolResults = [];

        Http::fake(function ($request) use (&$round, &$toolResults) {
            foreach ((array) data_get($request->data(), 'messages', []) as $message) {
                if (($message['role'] ?? '') === 'tool') {
                    $toolResults[] = (string) $message['content'];
                }
            }

            $round++;

            if ($round === 1) {
                return $this->fakeToolCall('call_missing', 'add_to_cart', ['sku' => 'DOES-NOT-EXIST', 'quantity' => 2]);
            }

            if ($round === 2) {
                return $this->fakeToolCall('call_real', 'add_to_cart', ['product_id' => 'DOCK-1', 'quantity' => 2, 'mode' => 'cart']);
            }

            return Http::response([
                'choices' => [[
                    'message' => ['content' => 'Two Contoso Thunderbolt Docks are in your cart.'],
                ]],
            ]);
        });

        $user = $this->createCustomer('Cart Tool User', 'cart-tool@example.com');
        $this->insertCatalogProduct('DOCK-1', 'Contoso Thunderbolt Dock', 'Thunderbolt docking station.', 249, 'Docking Stations');

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'Add two of those docks to my cart.',
        ]);

        $response->assertOk();
        $response->assertJsonPath('data.source', 'tool_agent');
        $response->assertJsonPath('data.cart_operations.0.type', 'add_to_cart');
        $response->assertJsonPath('data.cart_operations.0.items.0.productId', 'DOCK-1');
        $response->assertJsonPath('data.cart_operations.0.items.0.quantity', 2);

        // The unknown SKU must be reported back as a failure so the model cannot claim success.
        $this->assertStringContainsString('"ok":false', $toolResults[0] ?? '');
        $this->assertTrue(collect($response->json('data.actions', []))->contains(
            static fn (array $action) => ($action['link'] ?? '') === '/cart'
        ));
    }

    public function test_saved_context_survives_long_chats_and_applies_corrections_and_task_resets(): void
    {
        config()->set('services.azure_openai', [
            'endpoint' => 'https://example.openai.azure.com/openai/v1',
            'api_key' => 'test-key',
            'deployment' => 'test-deployment',
        ]);
        $user = $this->createCustomer('Memory User', 'memory@example.com');
        $this->insertCatalogProduct('LAP-32', 'Lenovo Business Laptop', 'Laptop with 32 GB RAM.', 1199, 'Laptops');
        $this->insertCatalogProduct('LAP-EXPENSIVE', 'Lenovo Business Laptop Pro', 'Laptop with 32 GB RAM.', 1399, 'Laptops');
        $this->insertCatalogProduct('LAP-16', 'Lenovo Business Laptop Basic', 'Laptop with 16 GB RAM.', 799, 'Laptops');
        $this->insertCatalogProduct('PRINTER', 'Contoso Laser Printer', 'Office laser printer.', 199, 'Printers');

        $replies = [
            $this->fakeToolCall('remember', 'update_conversation_context', [
                'task' => 'Choose business laptops',
                'category' => 'laptop',
                'brand' => 'Lenovo',
                'quantity' => 3,
                'budget' => 1500,
                'budget_scope' => 'per_unit',
                'must_include' => ['32 GB RAM'],
                'summary' => 'Customer needs three Lenovo laptops with 32 GB RAM, up to 1500 USD per unit.',
            ]),
            Http::response(['choices' => [['message' => ['content' => 'I have saved your requirements.']]]]),
        ];
        $prompts = [];
        Http::preventStrayRequests();
        Http::fake(function ($request) use (&$replies, &$prompts) {
            $prompts[] = data_get($request->data(), 'messages.0.content');
            $this->assertNotEmpty($replies);

            return array_shift($replies);
        });

        $first = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'I need three Lenovo laptops with 32 GB RAM, under $1500 each.',
        ])->assertOk()->assertJsonPath('data.source', 'tool_agent');
        $sessionId = $first->json('data.chat_session.id');
        $original = ChatMessage::where('chat_session_id', $sessionId)->where('role', 'user')->first();
        $this->assertSame(3, data_get($original->metadata, 'conversation_memory.quantity'));

        for ($i = 0; $i < 24; $i++) {
            ChatMessage::create([
                'chat_session_id' => $sessionId,
                'user_id' => $user->id,
                'role' => $i % 2 === 0 ? 'user' : 'assistant',
                'content' => "Small talk message {$i}",
            ]);
        }

        $replies = [
            $this->fakeToolCall('correct', 'update_conversation_context', [
                'quantity' => 5,
                'budget' => 1200,
                'summary' => 'Customer now needs five Lenovo laptops with 32 GB RAM, up to 1200 USD per unit.',
            ]),
            $this->fakeToolCall('search', 'search_catalog', ['query' => 'business laptop', 'product_kind' => 'device']),
            $this->fakeToolCall('present_laptop', 'present_products', ['product_ids' => ['LAP-32']]),
            Http::response(['choices' => [['message' => ['content' => 'Here is the matching laptop.']]]]),
        ];
        $corrected = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'Actually make it five and reduce the budget to $1200 each. Show matches.',
            'chat_session_id' => $sessionId,
        ])->assertOk()->assertJsonPath('data.source', 'tool_agent');

        $this->assertSame(['LAP-32'], array_column($corrected->json('data.product_suggestions'), 'product_id'));
        $this->assertStringContainsString('Customer needs three Lenovo laptops', $prompts[2]);
        $checkpoint = ChatMessage::where('chat_session_id', $sessionId)->where('role', 'user')->latest('id')->first();
        $this->assertSame(5, data_get($checkpoint->metadata, 'conversation_memory.quantity'));
        $this->assertSame(1200, data_get($checkpoint->metadata, 'conversation_memory.budget'));
        $this->assertSame(['32 GB RAM'], data_get($checkpoint->metadata, 'conversation_memory.must_include'));

        $replies = [
            $this->fakeToolCall('new_task', 'update_conversation_context', [
                'reset_task' => true,
                'task' => 'Find an office printer',
                'category' => 'printer',
                'summary' => 'The customer has switched to office printers. Laptop requirements do not apply.',
            ]),
            $this->fakeToolCall('search_printer', 'search_catalog', ['query' => 'office printer', 'product_kind' => 'device']),
            $this->fakeToolCall('present_printer', 'present_products', ['product_ids' => ['PRINTER']]),
            Http::response(['choices' => [['message' => ['content' => 'Here is an office printer.']]]]),
        ];
        $printer = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'New task: show an office printer instead.',
            'chat_session_id' => $sessionId,
        ])->assertOk()->assertJsonPath('data.source', 'tool_agent');
        $this->assertSame(['PRINTER'], array_column($printer->json('data.product_suggestions'), 'product_id'));
        $latest = ChatMessage::where('chat_session_id', $sessionId)->where('role', 'user')->latest('id')->first();
        $this->assertArrayNotHasKey('brand', $latest->metadata['conversation_memory']);
        $this->assertArrayNotHasKey('must_include', $latest->metadata['conversation_memory']);
    }

    public function test_history_and_memory_are_scoped_to_one_chat_and_support_backward_paging(): void
    {
        $user = $this->createCustomer('History User', 'history@example.com');
        $other = $this->createCustomer('Other History User', 'other-history@example.com');
        $session = ChatSession::create(['user_id' => $user->id, 'title' => 'Original']);
        $first = $session->messages()->create(['user_id' => $user->id, 'role' => 'user', 'content' => 'Need five monitors.']);
        $memory = new ConversationMemory($session, $first);
        $this->assertTrue($memory->update(['quantity' => 5, 'summary' => 'Customer needs five monitors.'])['ok']);

        foreach ([$user, $other] as $owner) {
            $private = ChatSession::create(['user_id' => $owner->id, 'title' => 'Separate']);
            $message = $private->messages()->create(['user_id' => $owner->id, 'role' => 'user', 'content' => 'Separate private discussion.']);
            (new ConversationMemory($private, $message))->update(['summary' => 'Separate private summary.']);
        }
        $second = $session->messages()->create(['user_id' => $user->id, 'role' => 'assistant', 'content' => 'I can help with monitors.']);
        $third = $session->messages()->create(['user_id' => $user->id, 'role' => 'user', 'content' => 'Prefer USB-C monitors.']);
        $current = $session->messages()->create(['user_id' => $user->id, 'role' => 'user', 'content' => 'What did we discuss?']);
        $memory = new ConversationMemory($session->fresh(), $current);
        $this->assertSame(5, $memory->context()['quantity']);
        $this->assertSame('Customer needs five monitors.', $memory->context()['summary']);

        $page = $memory->history(['limit' => 2]);
        $this->assertSame([$second->id, $third->id], array_column($page['messages'], 'message_id'));
        $this->assertTrue($page['has_more']);
        $older = $memory->history(['limit' => 2, 'before_message_id' => $page['next_before_message_id']]);
        $this->assertSame([$first->id], array_column($older['messages'], 'message_id'));
        $this->assertFalse($older['has_more']);
        $this->assertSame([], $memory->history(['query' => 'Separate private'])['messages']);
        $this->assertFalse($memory->update(['quantity' => 0])['ok']);
        $this->assertSame(5, $memory->context()['quantity']);
        $this->assertFalse($memory->history(['limit' => 21])['ok']);

        $this->expectException(\InvalidArgumentException::class);
        new ConversationMemory($private, $current);
    }

    public function test_product_lookup_rechecks_current_catalogue_data_and_does_not_invent_unknowns(): void
    {
        $user = $this->createCustomer('Lookup User', 'lookup@example.com');
        $this->insertCatalogProduct('LOOKUP-1', 'Contoso Business Laptop', 'Laptop with 32 GB RAM.', 1199, 'Laptops');
        DB::table('products')->where('tdsynnex_product_id', 'LOOKUP-1')->update([
            'specifications' => json_encode(['online_specifications' => ['RAM' => '32 GB'], 'description_source' => 'ai-generated-from-title']),
            'quantity' => null,
            'is_available' => null,
        ]);
        $toolkit = new AssistantToolkit($user, fn () => []);
        $first = $toolkit->execute('get_product', ['product_id' => 'LOOKUP-1']);
        $this->assertTrue($first['ok']);
        $this->assertSame(1199.0, $first['price_usd']);
        $this->assertNull($first['quantity_available']);
        $this->assertNull($first['is_available']);
        $this->assertSame(['RAM' => '32 GB'], $first['specifications']);
        $this->assertStringContainsString('not independent specification verification', $first['note']);

        DB::table('products')->where('tdsynnex_product_id', 'LOOKUP-1')->update([
            'sale_price' => 999,
            'is_on_sale' => true,
            'offer_source' => 'manual',
        ]);
        $this->assertSame(999.0, $toolkit->execute('get_product', ['product_id' => 'LOOKUP-1'])['price_usd']);
        DB::table('products')->where('tdsynnex_product_id', 'LOOKUP-1')->update(['is_available' => false, 'quantity' => 10]);
        $this->assertFalse($toolkit->execute('get_product', ['product_id' => 'LOOKUP-1'])['is_available']);
        $this->assertSame([], $toolkit->productSuggestions());
        DB::table('products')->where('tdsynnex_product_id', 'LOOKUP-1')->update(['is_discontinued' => true, 'quantity' => 0]);
        $unavailable = $toolkit->execute('get_product', ['product_id' => 'LOOKUP-1']);
        $this->assertTrue($unavailable['is_discontinued']);
        $this->assertSame([], $toolkit->productSuggestions());
        $this->assertFalse($toolkit->execute('get_product', ['product_id' => 'MISSING'])['ok']);
        $this->assertFalse($toolkit->execute('get_product', ['product_id' => ['invalid']])['ok']);
    }

    public function test_product_lists_keep_their_order_and_multi_item_changes_remain_unambiguous(): void
    {
        $user = $this->createCustomer('List User', 'lists@example.com');
        $session = ChatSession::create(['user_id' => $user->id, 'title' => 'Comparisons']);
        foreach ([['A', 'B'], ['C', 'D']] as $ids) {
            $session->messages()->create([
                'role' => 'assistant',
                'content' => 'Compare these products.',
                'metadata' => ['product_suggestions' => array_map(static fn ($id) => ['product_id' => $id, 'name' => $id], $ids)],
            ]);
        }
        $session->messages()->create([
            'role' => 'assistant',
            'content' => 'Requested cart changes.',
            'metadata' => ['cart_operations' => [
                ['type' => 'add_to_cart', 'items' => [['productId' => 'A', 'quantity' => 2]]],
                ['type' => 'add_to_cart', 'items' => [['productId' => 'B', 'quantity' => 3]]],
            ]],
        ]);
        for ($i = 0; $i < 12; $i++) {
            $session->messages()->create(['role' => 'assistant', 'content' => "Small talk {$i}"]);
        }
        $reflection = new \ReflectionClass(MessageController::class);
        $context = $reflection->getMethod('loadRecentProductContext')
            ->invoke($reflection->newInstanceWithoutConstructor(), $session->id);
        $this->assertSame(['C', 'D'], array_column($context['product_lists'][0]['products_in_display_order'], 'product_id'));
        $this->assertSame(['A', 'B'], array_column($context['product_lists'][1]['products_in_display_order'], 'product_id'));
        $this->assertCount(2, $context['staged_items']);
        $this->assertArrayNotHasKey('staged_product_id', $context);

        $this->insertCatalogProduct('A', 'Contoso Dock A', 'USB-C dock.', 99, 'Docking Stations');
        $this->insertCatalogProduct('B', 'Contoso Dock B', 'USB-C dock.', 149, 'Docking Stations');
        $toolkit = new AssistantToolkit($user, fn () => [], $context + ['cart' => [
            ['productId' => 'A', 'quantity' => 2],
            ['productId' => 'B', 'quantity' => 3],
        ]]);
        $this->assertFalse($toolkit->execute('update_cart_quantity', ['quantity' => 5])['ok']);
        $this->assertTrue($toolkit->execute('update_cart_quantity', ['product_id' => 'B', 'quantity' => 5, 'mode' => 'cart'])['ok']);
        $this->assertSame('set_cart_quantity', $toolkit->cartOperations()[0]['type']);
        $this->assertSame(5, $toolkit->execute('view_cart', [])['lines'][1]['quantity']);

        $emptyCart = new AssistantToolkit($user, fn () => [], $context + ['cart_provided' => true, 'cart' => []]);
        $this->assertFalse($emptyCart->execute('update_cart_quantity', ['product_id' => 'B', 'quantity' => 5])['ok']);
        $this->assertSame([], $emptyCart->cartOperations());

        $session->messages()->create([
            'role' => 'assistant',
            'content' => 'Requested changes, then removed B.',
            'metadata' => ['cart_operations' => [
                ['type' => 'add_to_cart', 'items' => [['productId' => 'A', 'quantity' => 2], ['productId' => 'B', 'quantity' => 3]]],
                ['type' => 'remove_from_cart', 'items' => [['productId' => 'B']]],
            ]],
        ]);
        $context = $reflection->getMethod('loadRecentProductContext')
            ->invoke($reflection->newInstanceWithoutConstructor(), $session->id);
        $this->assertSame('A', $context['staged_product_id']);
    }

    public function test_total_budgets_and_saved_requirements_cannot_be_silently_relaxed(): void
    {
        $user = $this->createCustomer('Budget User', 'budget-memory@example.com');
        $session = ChatSession::create(['user_id' => $user->id, 'title' => 'Budget']);
        $message = $session->messages()->create(['user_id' => $user->id, 'role' => 'user', 'content' => 'Five Lenovo laptops for $3000 total.']);
        $memory = new ConversationMemory($session, $message);
        $memory->update(['brand' => 'Lenovo', 'budget' => 3000, 'budget_scope' => 'total', 'quantity' => 5, 'must_include' => ['32 GB RAM']]);
        $captured = [];
        $toolkit = new AssistantToolkit($user, function ($query, $context) use (&$captured) {
            $captured = $context;

            return ['products' => []];
        }, [], $memory);
        $toolkit->execute('search_catalog', ['query' => 'laptop', 'product_kind' => 'device', 'max_price' => 5000, 'must_include' => []]);
        $this->assertSame(600.0, $captured['max_budget']);
        $this->assertSame(['32 GB RAM'], $captured['required_specs']);
        $toolkit->execute('search_catalog', ['query' => 'laptop', 'source' => 'supplier', 'product_kind' => 'device', 'max_price' => 5000]);
        $this->assertSame('supplier', $captured['source']);
        $this->assertSame(600.0, $captured['max_budget']);
        $this->assertSame(['32 GB RAM'], $captured['required_specs']);
        $this->assertFalse($toolkit->execute('search_catalog', ['query' => 'laptop', 'product_kind' => 'device', 'brand' => 'Contoso'])['ok']);
        $this->assertFalse($toolkit->execute('update_conversation_context', ['selected_product_ids' => ['INVENTED']])['ok']);
        $memory->update(['quantity' => null]);
        $this->assertFalse($toolkit->execute('search_catalog', ['query' => 'laptop', 'product_kind' => 'device'])['ok']);
    }

    public function test_invoice_queries_filter_before_paging_and_total_all_owned_matches(): void
    {
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('invoice_number');
            $table->string('order_number')->nullable();
            $table->string('status');
            $table->decimal('total_amount', 12, 2);
            $table->decimal('paid_amount', 12, 2);
            $table->json('items')->nullable();
            $table->timestamp('issued_at');
            $table->timestamp('due_at')->nullable();
        });
        $user = $this->createCustomer('Invoice Query User', 'invoice-query@example.com');
        $other = $this->createCustomer('Other Invoice User', 'other-invoice@example.com');
        for ($i = 0; $i < 37; $i++) {
            DB::table('invoices')->insert([
                'user_id' => $user->id,
                'invoice_number' => "INV-{$i}",
                'status' => $i < 12 ? 'pending' : 'paid',
                'total_amount' => 100,
                'paid_amount' => $i < 12 ? 20 : 100,
                'issued_at' => now()->addMinutes($i),
            ]);
        }
        DB::table('invoices')->insert([
            'user_id' => $other->id,
            'invoice_number' => 'PRIVATE-INVOICE',
            'status' => 'pending',
            'total_amount' => 90000,
            'paid_amount' => 0,
            'issued_at' => now(),
        ]);
        $toolkit = new AssistantToolkit($user, fn () => []);
        $open = $toolkit->execute('list_invoices', ['status' => 'open', 'limit' => 2]);
        $this->assertSame(12, $open['matching_count']);
        $this->assertSame(2, $open['result_count']);
        $this->assertSame(960.0, $open['total_outstanding_usd']);
        $next = $toolkit->execute('list_invoices', ['status' => 'open', 'limit' => 2, 'offset' => $open['next_offset']]);
        $this->assertSame([], array_intersect(array_column($open['invoices'], 'invoice_number'), array_column($next['invoices'], 'invoice_number')));
        $this->assertSame(960.0, $next['total_outstanding_usd']);
        $last = $toolkit->execute('list_invoices', ['status' => 'open', 'limit' => 2, 'offset' => 10]);
        $this->assertFalse($last['has_more']);
        $this->assertNull($last['next_offset']);
        $this->assertSame(0, $toolkit->execute('list_invoices', ['invoice_number' => 'PRIVATE-INVOICE'])['matching_count']);
        $this->assertSame(25, $toolkit->execute('list_invoices', ['status' => 'paid'])['matching_count']);
        $this->assertFalse($toolkit->execute('list_invoices', ['offset' => -1])['ok']);
        $this->assertFalse($toolkit->execute('list_invoices', ['status' => 'unknown'])['ok']);
    }

    public function test_a_saved_checkpoint_survives_a_subsequent_agent_failure(): void
    {
        config()->set('services.azure_openai', [
            'endpoint' => 'https://example.openai.azure.com/openai/v1',
            'api_key' => 'test-key',
            'deployment' => 'test-deployment',
        ]);
        $round = 0;
        Http::fake(function () use (&$round) {
            if (++$round === 1) {
                return $this->fakeToolCall('remember_before_failure', 'update_conversation_context', [
                    'quantity' => 5, 'summary' => 'Customer needs five displays.',
                ]);
            }

            return Http::response(['error' => 'Provider unavailable'], 503);
        });
        $user = $this->createCustomer('Memory Failure User', 'memory-failure@example.com');
        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => 'Remember that I need five displays.',
        ])->assertOk()->assertJsonPath('data.degraded', true);
        $session = ChatSession::findOrFail($response->json('data.chat_session.id'));
        $next = $session->messages()->create(['user_id' => $user->id, 'role' => 'user', 'content' => 'Continue.']);
        $this->assertSame(5, (new ConversationMemory($session, $next))->context()['quantity']);
    }

    public function test_order_and_linked_quote_queries_only_return_customer_records(): void
    {
        Schema::create('quotes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('quote_id');
            $table->string('status');
            $table->decimal('total_amount', 12, 2);
            $table->timestamps();
        });
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('quote_id')->nullable();
            $table->string('order_number');
            $table->string('status');
            $table->string('payment_status');
            $table->decimal('total_amount', 12, 2);
            $table->json('items')->nullable();
            $table->json('tracking_info')->nullable();
            $table->timestamps();
        });
        $user = $this->createCustomer('Account Query User', 'account-query@example.com');
        $other = $this->createCustomer('Other Account User', 'other-account@example.com');
        foreach ([$user, $user, $other] as $index => $owner) {
            DB::table('quotes')->insert([
                'user_id' => $owner->id, 'quote_id' => "Q-{$index}", 'status' => 'approved',
                'total_amount' => 500, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('orders')->insert([
                'user_id' => $owner->id, 'quote_id' => "Q-{$index}", 'order_number' => "O-{$index}",
                'status' => 'delivered', 'payment_status' => 'paid', 'total_amount' => 500,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $toolkit = new AssistantToolkit($user, fn () => []);
        $orders = $toolkit->execute('list_orders', ['status' => 'delivered', 'limit' => 1]);
        $this->assertSame(2, $orders['matching_count']);
        $this->assertSame('O-1', $orders['orders'][0]['order_number']);
        $this->assertSame('O-0', $toolkit->execute('list_orders', ['offset' => $orders['next_offset']])['orders'][0]['order_number']);
        $quotes = $toolkit->execute('list_quotes', ['linked_order_status' => 'delivered', 'limit' => 1]);
        $this->assertSame(2, $quotes['matching_count']);
        $this->assertSame('O-1', $quotes['quotes'][0]['order_number']);
        $this->assertSame('Q-0', $toolkit->execute('list_quotes', ['offset' => $quotes['next_offset']])['quotes'][0]['quote_id']);
        $this->assertSame([], $toolkit->execute('list_orders', ['order_number' => 'O-2'])['orders']);
        $this->assertSame([], $toolkit->execute('list_quotes', ['quote_id' => 'Q-2'])['quotes']);
    }

    #[DataProvider('naturalDeviceRequests')]
    public function test_agent_can_refine_an_unsuccessful_search_without_customer_keyword_coaching(string $term, string $brand, string $name, string $request): void
    {
        config()->set('services.azure_openai', [
            'endpoint' => 'https://example.openai.azure.com/openai/v1',
            'api_key' => 'test-key',
            'deployment' => 'test-deployment',
        ]);
        $user = $this->createCustomer('Natural Search User', 'natural-search@example.com');
        for ($i = 0; $i < 130; $i++) {
            $this->insertCatalogProduct("CASE-{$i}", "Protective case for {$term} {$i}", 'Protective tablet accessory.', 49, 'Tablet Accessories', 'Accessory Supplier');
        }
        $this->insertCatalogProduct('DEVICE-NEW', $name, '11-inch tablet with 128 GB storage and USB-C.', 799, 'Handheld Computing', $brand);
        $this->insertCatalogProduct('DEVICE-OLD', "{$name} Previous Generation", '10-inch tablet with 64 GB storage.', 499, 'Handheld Computing', $brand);
        $replies = [
            $this->fakeToolCall('initial_search', 'search_catalog', ['query' => $term . 's', 'product_kind' => 'device']),
            $this->fakeToolCall('refined_search', 'search_catalog', [
                'query' => $term,
                'alternate_queries' => [$brand . ' tablet'],
                'brand' => $brand,
                'category' => 'tablet',
                'product_kind' => 'device',
            ]),
            $this->fakeToolCall('recommend', 'present_products', ['product_ids' => ['DEVICE-NEW']]),
            Http::response(['choices' => [['message' => ['content' => 'The newer model offers more storage; the older model costs less.']]]]),
        ];
        $results = [];
        Http::preventStrayRequests();
        Http::fake(function ($request) use (&$replies, &$results) {
            $messages = (array) data_get($request->data(), 'messages', []);
            $this->assertStringContainsString('Natural Search User', $messages[0]['content']);
            $lastTool = collect($messages)->last(static fn ($message) => ($message['role'] ?? '') === 'tool');
            if ($lastTool) {
                $results[] = json_decode($lastTool['content'], true);
            }
            $this->assertNotEmpty($replies);

            return array_shift($replies);
        });

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/messages/assistant/chat', [
            'message' => $request,
        ])->assertOk()->assertJsonPath('data.source', 'tool_agent')->assertJsonPath('data.degraded', false);

        $this->assertSame(0, $results[0]['result_count']);
        $this->assertSame(['DEVICE-NEW', 'DEVICE-OLD'], array_column($results[1]['products'], 'product_id'));
        $this->assertSame(['DEVICE-NEW'], array_column($response->json('data.product_suggestions'), 'product_id'));
        $this->assertSame(799.0, (float) $response->json('data.product_suggestions.0.price'));
        Http::assertSentCount(4);
    }

    public static function naturalDeviceRequests(): array
    {
        return [
            'iPad request' => ['ipad', 'Apple', 'Apple iPad A16', 'Find me the best ipads.'],
            'unlisted product family with ambiguous accessory keyword' => ['novaslate', 'Contoso', 'Contoso NovaSlate ARM Tablet', 'Find me the best Contoso novaslates.'],
        ];
    }

    public function test_candidate_search_pages_through_accessories_without_automatically_recommending_them(): void
    {
        $user = $this->createCustomer('Candidate User', 'candidates@example.com');
        for ($i = 0; $i < 25; $i++) {
            $this->insertCatalogProduct("CASE-{$i}", "NovaSlate protective case {$i}", 'Rugged case for tablets.', 49, 'Tablet Cases');
        }
        $this->insertCatalogProduct('DEVICE', 'Contoso NovaSlate Pro', 'Complete tablet computer.', 799, 'Handheld Computing');
        $reflection = new \ReflectionClass(MessageController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $search = fn ($query, $context, $limit) => $reflection->getMethod('discoverProductsForAssistant')->invoke($controller, $query, $context, $limit);
        $toolkit = new AssistantToolkit($user, $search);
        $arguments = ['query' => 'novaslate', 'product_kind' => 'device'];
        $first = $toolkit->execute('search_catalog', $arguments);
        $this->assertCount(12, $first['products']);
        $this->assertSame(12, $first['accessory_hint_count']);
        $this->assertTrue($first['has_more']);
        $this->assertFalse($toolkit->execute('present_products', ['product_ids' => ['DEVICE']])['ok']);
        $second = $toolkit->execute('search_catalog', $arguments + ['offset' => $first['next_offset']]);
        $third = $toolkit->execute('search_catalog', $arguments + ['offset' => $second['next_offset']]);
        $this->assertSame(['CASE-24', 'DEVICE'], array_column($third['products'], 'product_id'));
        $this->assertSame([], $toolkit->productSuggestions());
        $this->assertFalse($toolkit->execute('present_products', ['product_ids' => ['UNSEEN']])['ok']);
        $this->assertTrue($toolkit->execute('present_products', ['product_ids' => ['DEVICE']])['ok']);
        $this->assertSame(['DEVICE'], array_column($toolkit->productSuggestions(), 'product_id'));

        $accessories = new AssistantToolkit($user, $search);
        $found = $accessories->execute('search_catalog', ['query' => 'novaslate case', 'product_kind' => 'accessory']);
        $this->assertNotEmpty($found['products']);
        $this->assertTrue($accessories->execute('present_products', ['product_ids' => ['CASE-0']])['ok']);
        $this->assertSame(['CASE-0'], array_column($accessories->productSuggestions(), 'product_id'));
    }

    public function test_recommendations_revalidate_price_and_availability_against_search_requirements(): void
    {
        $user = $this->createCustomer('Recheck User', 'recheck@example.com');
        $this->insertCatalogProduct('LAPTOP', 'Contoso Business Laptop', 'Business notebook.', 449, 'Laptops');
        $session = ChatSession::query()->create(['user_id' => $user->id, 'title' => 'Budget']);
        $current = $session->messages()->create(['user_id' => $user->id, 'role' => 'user', 'content' => 'Find a laptop under $500.']);
        $memory = new ConversationMemory($session, $current);
        $memory->update(['budget' => 500, 'budget_scope' => 'per_unit']);
        $reflection = new \ReflectionClass(MessageController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $search = fn ($query, $context, $limit) => $reflection->getMethod('discoverProductsForAssistant')->invoke($controller, $query, $context, $limit);
        $toolkit = new AssistantToolkit($user, $search, [], $memory);
        $toolkit->execute('search_catalog', ['query' => 'business laptop', 'product_kind' => 'device', 'max_price' => 500]);
        $this->assertSame([], $toolkit->productSuggestions());
        DB::table('products')->where('tdsynnex_product_id', 'LAPTOP')->update(['base_price' => 599]);
        $this->assertFalse($toolkit->execute('present_products', ['product_ids' => ['LAPTOP']])['ok']);
        $this->assertSame([], $toolkit->productSuggestions());
        $lookup = new AssistantToolkit($user, $search, [], $memory);
        $this->assertTrue($lookup->execute('get_product', ['product_id' => 'LAPTOP'])['ok']);
        $this->assertFalse($lookup->execute('present_products', ['product_ids' => ['LAPTOP']])['ok']);
        DB::table('products')->where('tdsynnex_product_id', 'LAPTOP')->update(['base_price' => 450]);
        $this->assertTrue($toolkit->execute('present_products', ['product_ids' => ['LAPTOP']])['ok']);
        $this->assertSame(450.0, $toolkit->productSuggestions()[0]['price']);
        $memory->update(['budget' => 400]);
        $this->assertFalse($toolkit->execute('present_products', ['product_ids' => ['LAPTOP']])['ok']);
        $this->assertSame([], $toolkit->productSuggestions());
        $memory->update(['budget' => 500]);
        DB::table('products')->where('tdsynnex_product_id', 'LAPTOP')->update(['is_available' => false]);
        $this->assertFalse($toolkit->execute('present_products', ['product_ids' => ['LAPTOP']])['ok']);
        $this->assertSame([], $toolkit->productSuggestions());
    }

    public function test_chat_history_does_not_republish_known_broken_images_or_remove_the_products(): void
    {
        $user = $this->createCustomer('Image User', 'image-user@example.com');
        $session = ChatSession::query()->create(['user_id' => $user->id, 'title' => 'Product images']);
        $broken = 'https://cdn.example.com/expired.webp';
        $proxy = 'https://armely.com/store/api/v1/img-proxy?url=' . urlencode(base64_encode($broken));
        $healthy = 'https://cdn.example.com/current.jpg';
        $message = $session->messages()->create([
            'user_id' => $user->id, 'role' => 'assistant', 'content' => 'Catalogue products.',
            'metadata' => ['product_suggestions' => [
                ['product_id' => '1', 'name' => 'First', 'image_url' => $broken],
                ['product_id' => '2', 'name' => 'Second', 'image_url' => $proxy],
                ['product_id' => '3', 'name' => 'Third', 'image_url' => '/api/v1/img-proxy?url=' . base64_encode($broken)],
                ['product_id' => '4', 'name' => 'Fourth', 'image_url' => $healthy],
            ]],
        ]);
        app(RemoteProductImageFetcher::class)->markBroken($broken, now()->addDay());
        Http::preventStrayRequests();
        $this->actingAs($user, 'sanctum')->getJson('/api/v1/messages/chats/' . $session->id)
            ->assertOk()
            ->assertJsonCount(4, 'data.messages.0.product_suggestions')
            ->assertJsonPath('data.messages.0.product_suggestions.0.image_url', null)
            ->assertJsonPath('data.messages.0.product_suggestions.1.image_url', null)
            ->assertJsonPath('data.messages.0.product_suggestions.2.image_url', null)
            ->assertJsonPath('data.messages.0.product_suggestions.3.image_url', $healthy);
        $this->assertSame($proxy, data_get($message->fresh()->metadata, 'product_suggestions.1.image_url'));
        Http::assertNothingSent();
    }

    private function fakeToolCall(string $id, string $name, array $arguments): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response([
            'choices' => [[
                'message' => [
                    'content' => null,
                    'tool_calls' => [[
                        'id' => $id,
                        'type' => 'function',
                        'function' => ['name' => $name, 'arguments' => json_encode($arguments)],
                    ]],
                ],
            ]],
        ]);
    }

    private function createCustomer(string $name, string $email): User
    {
        $companyId = DB::table('companies')->insertGetId([
            'name' => $name . ' Company',
            'status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return User::query()->create([
            'name' => $name,
            'email' => $email,
            'password' => bcrypt('secret123'),
            'status' => 'active',
            'role' => 'customer',
            'company_id' => $companyId,
            'email_verified_at' => now(),
        ]);
    }

    private function insertCatalogProduct(
        string $productId,
        string $name,
        string $description,
        float $price,
        string $category,
        string $manufacturer = 'Contoso'
    ): void {
        DB::table('products')->insert([
            'tdsynnex_product_id' => $productId,
            'tdsynnex_sku_no' => $productId,
            'product_name' => $name,
            'description' => $description,
            'base_price' => $price,
            'retail_price' => $price,
            'sale_price' => 0,
            'is_on_sale' => false,
            'is_available' => true,
            'quantity' => 10,
            'is_discontinued' => false,
            'manufacturer' => $manufacturer,
            'category_segment' => $category,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
