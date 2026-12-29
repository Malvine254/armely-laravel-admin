<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Services\TDSynnexService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TDSynnexStaleProductSyncTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('tdsynnex.price_availability.final_retry_delay_ms', 0);
        config()->set('tdsynnex.price_availability.customer_no', 'test-customer');
        config()->set('tdsynnex.price_availability.username', 'test-user');
        config()->set('tdsynnex.price_availability.password', 'test-password');

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('tdsynnex_product_id')->unique();
            $table->string('tdsynnex_sku_no')->nullable();
            $table->string('vendor_id');
            $table->string('product_name');
            $table->string('mfg_part_no')->nullable();
            $table->decimal('base_price', 15, 2)->nullable();
            $table->decimal('supplier_regular_price', 15, 2)->nullable();
            $table->decimal('retail_price', 15, 2)->nullable();
            $table->decimal('sale_price', 15, 2)->nullable();
            $table->boolean('is_on_sale')->default(false);
            $table->string('offer_source')->nullable();
            $table->timestamp('sale_started_at')->nullable();
            $table->timestamp('sale_ended_at')->nullable();
            $table->integer('quantity')->default(0);
            $table->boolean('is_available')->default(true);
            $table->boolean('is_discontinued')->default(false);
            $table->decimal('live_price', 15, 2)->nullable();
            $table->decimal('live_retail_price', 15, 2)->nullable();
            $table->integer('live_quantity')->nullable();
            $table->boolean('live_is_available')->nullable();
            $table->boolean('live_is_discontinued')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamp('live_checked_at')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('products');

        parent::tearDown();
    }

    public function test_not_found_product_id_fallback_is_quarantined_from_storefront(): void
    {
        $product = $this->createProduct();

        Http::fake([
            '*' => Http::response($this->priceAvailabilityResponse('Not found'), 200, [
                'Content-Type' => 'application/xml',
            ]),
        ]);

        $result = app(TDSynnexService::class)->refreshLivePricesInDatabase(['1900150025']);

        $product->refresh();
        $this->assertSame(1, $result['checked'], json_encode($result));
        $this->assertFalse((bool) $product->is_available);
        $this->assertTrue((bool) $product->is_discontinued);
        $this->assertSame(0, $product->quantity);
        $this->assertFalse($product->live_is_available);
        $this->assertTrue($product->live_is_discontinued);
        $this->assertNotNull($product->live_checked_at);
    }

    public function test_api_error_response_does_not_quarantine_product(): void
    {
        $product = $this->createProduct();

        Http::fake([
            '*' => Http::response(
                '<?xml version="1.0"?><priceResponse><errorMessage>Client.InvalidRequest</errorMessage></priceResponse>',
                200,
                ['Content-Type' => 'application/xml']
            ),
        ]);

        $result = app(TDSynnexService::class)->refreshLivePricesInDatabase(['1900150025']);

        $product->refresh();
        $this->assertSame(0, $result['checked']);
        $this->assertCount(1, $result['batch_errors']);
        $this->assertTrue((bool) $product->is_available);
        $this->assertFalse((bool) $product->is_discontinued);
        $this->assertSame(10, $product->quantity);
        $this->assertNull($product->live_checked_at);
    }

    public function test_placeholder_row_without_live_price_is_quarantined_from_storefront(): void
    {
        $product = $this->createProduct();

        Http::fake([
            '*' => Http::response($this->priceAvailabilityResponse('-'), 200, [
                'Content-Type' => 'application/xml',
            ]),
        ]);

        $result = app(TDSynnexService::class)->refreshLivePricesInDatabase(['1900150025']);

        $product->refresh();
        $this->assertSame(1, $result['checked'], json_encode($result));
        $this->assertFalse((bool) $product->is_available);
        $this->assertTrue((bool) $product->is_discontinued);
        $this->assertSame(0, $product->quantity);
        $this->assertFalse($product->live_is_available);
        $this->assertTrue($product->live_is_discontinued);
    }

    public function test_successful_final_retry_clears_the_batch_error(): void
    {
        $this->createProduct();

        Http::fakeSequence()
            ->push('<?xml version="1.0"?><priceResponse><errorMessage>Client.InvalidRequest</errorMessage></priceResponse>', 200)
            ->push($this->priceAvailabilityResponse('Available'), 200);

        $result = app(TDSynnexService::class)->refreshLivePricesInDatabase(['1900150025']);

        $this->assertSame(1, $result['checked']);
        $this->assertSame(0, $result['failed']);
        $this->assertSame([], $result['batch_errors']);
    }

    public function test_checked_count_tracks_unique_skus_separately_from_updated_rows(): void
    {
        $this->createProduct();
        Product::create([
            'tdsynnex_product_id' => 'legacy-1900150025',
            'tdsynnex_sku_no' => '1900150025',
            'vendor_id' => 'TD SYNNEX',
            'product_name' => 'Duplicate legacy row',
            'base_price' => 825,
            'retail_price' => 907.50,
            'quantity' => 10,
            'is_available' => true,
            'is_discontinued' => false,
        ]);

        Http::fake([
            '*' => Http::response($this->priceAvailabilityResponse('Available'), 200, [
                'Content-Type' => 'application/xml',
            ]),
        ]);

        $result = app(TDSynnexService::class)->refreshLivePricesInDatabase(['1900150025']);

        $this->assertSame(1, $result['checked']);
        $this->assertSame(2, $result['updated']);
        $this->assertSame(1, $result['requested']);
    }

    public function test_missing_result_list_is_retried_in_smaller_batches(): void
    {
        $this->createProduct();
        Product::create([
            'tdsynnex_product_id' => '1900150026',
            'tdsynnex_sku_no' => '1900150026',
            'vendor_id' => 'TD SYNNEX',
            'product_name' => 'Second product',
            'base_price' => 100,
            'retail_price' => 120,
            'quantity' => 5,
            'is_available' => true,
            'is_discontinued' => false,
        ]);
        config()->set('tdsynnex.price_availability.batch_size', 2);

        Http::fakeSequence()
            ->push('<?xml version="1.0"?><priceResponse></priceResponse>', 200)
            ->push($this->priceAvailabilityResponse('Available', '1900150025'), 200)
            ->push($this->priceAvailabilityResponse('Available', '1900150026'), 200);

        $result = app(TDSynnexService::class)->refreshLivePricesInDatabase(['1900150025', '1900150026']);

        $this->assertSame(2, $result['checked']);
        $this->assertSame(0, $result['failed']);
        $this->assertSame([], $result['batch_errors']);
        Http::assertSentCount(3);
    }

    public function test_failed_final_retry_batch_is_retried_one_sku_at_a_time(): void
    {
        $this->createProduct();
        Product::create([
            'tdsynnex_product_id' => '1900150026',
            'tdsynnex_sku_no' => '1900150026',
            'vendor_id' => 'TD SYNNEX',
            'product_name' => 'Second product',
            'base_price' => 100,
            'retail_price' => 120,
            'quantity' => 5,
            'is_available' => true,
            'is_discontinued' => false,
        ]);
        config()->set('tdsynnex.price_availability.batch_size', 2);

        $runtimeError = '<?xml version="1.0"?><priceResponse><errorMessage>Server.RuntimeError</errorMessage></priceResponse>';
        Http::fakeSequence()
            ->push($runtimeError, 200)
            ->push($runtimeError, 200)
            ->push($runtimeError, 200)
            ->push($runtimeError, 200)
            ->push($this->priceAvailabilityResponse('Available', '1900150025'), 200)
            ->push($this->priceAvailabilityResponse('Available', '1900150026'), 200);

        $result = app(TDSynnexService::class)->refreshLivePricesInDatabase(['1900150025', '1900150026']);

        $this->assertSame(2, $result['checked']);
        $this->assertSame(0, $result['failed']);
        $this->assertSame([], $result['batch_errors']);
        Http::assertSentCount(6);
    }

    private function createProduct(): Product
    {
        return Product::create([
            'tdsynnex_product_id' => 1900150025,
            'tdsynnex_sku_no' => null,
            'vendor_id' => 'TD SYNNEX',
            'product_name' => 'Lenovo ThinkCentre M70s Gen 3',
            'mfg_part_no' => '11T8001VUS',
            'base_price' => 825,
            'retail_price' => 907.50,
            'quantity' => 10,
            'is_available' => true,
            'is_discontinued' => false,
        ]);
    }

    private function priceAvailabilityResponse(string $status, string $sku = '1900150025'): string
    {
        return '<?xml version="1.0"?><priceResponse><PriceAvailabilityList>'
            . '<lineNumber>1</lineNumber><synnexSKU>' . $sku . '</synnexSKU>'
            . '<status>' . $status . '</status><totalQuantity>0</totalQuantity>'
            . '</PriceAvailabilityList></priceResponse>';
    }
}
