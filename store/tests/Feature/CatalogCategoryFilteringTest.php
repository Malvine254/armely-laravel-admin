<?php

namespace Tests\Feature;

use App\Http\Controllers\ProductController;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

class CatalogCategoryFilteringTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['tdsynnex.catalog.hardware_only' => false, 'storefront.show_products_without_images' => true]);
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('regexp', static fn (string $pattern, string $value): int => preg_match('/'.$pattern.'/i', $value), 2);
        $pdo->sqliteCreateFunction('JSON_UNQUOTE', static fn ($value) => $value, 1);
        $pdo->sqliteCreateFunction('GREATEST', static fn (...$values) => max($values), -1);
        $pdo->sqliteCreateFunction('CONCAT_WS', static fn ($separator, ...$values) => implode($separator, array_filter($values, static fn ($value) => $value !== null)), -1);
        $pdo->sqliteCreateFunction('CONCAT', static fn (...$values) => implode('', $values), -1);
        $pdo->sqliteCreateFunction('CRC32', static fn ($value) => crc32($value), 1);
        $pdo->sqliteCreateFunction('MOD', static fn ($value, $divisor) => $value % $divisor, 2);
        // SQLite raw numeric expressions have no column affinity; bind whole
        // price values as integers to reproduce MySQL numeric comparisons.
        DB::connection()->beforeExecuting(static function (string $sql, array &$bindings): void {
            foreach ($bindings as $key => $value) {
                if (is_float($value) && floor($value) === $value) {
                    $bindings[$key] = (int) $value;
                }
            }
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('tdsynnex_product_id')->nullable();
            $table->string('tdsynnex_sku_no')->nullable();
            $table->string('vendor_id')->default('TD SYNNEX');
            $table->string('product_name');
            $table->string('manufacturer')->default('Lenovo');
            $table->string('category_segment')->nullable();
            $table->string('mfg_part_no')->nullable();
            $table->text('description')->nullable();
            $table->string('billing_model')->nullable();
            $table->boolean('is_available')->default(true);
            $table->boolean('is_discontinued')->default(false);
            $table->boolean('is_hardware')->default(true);
            $table->boolean('is_storefront_pinned')->default(false);
            $table->integer('storefront_rank')->nullable();
            $table->integer('quantity')->default(10);
            $table->decimal('base_price')->default(500);
            $table->decimal('supplier_regular_price')->nullable();
            $table->boolean('is_on_sale')->default(false);
            $table->string('offer_source')->nullable();
            $table->decimal('sale_price')->nullable();
            $table->json('specifications')->nullable();
            $table->json('images')->nullable();
            $table->timestamps();
        });
        Schema::create('app_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key');
            $table->json('value')->nullable();
            $table->timestamps();
        });
        // These category tests use fixtures without photos, so they opt in the
        // way an admin would (the storefront hides photo-less products by default).
        \App\Models\AppSetting::setValue('catalog.show_products_without_images', '1');
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug');
            $table->string('segment_code');
            $table->integer('sort_order')->default(0);
            $table->integer('parent_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('show_in_menu')->default(true);
        });
    }

    private function filtered(string $category): Builder
    {
        $query = Product::query();
        (new ReflectionMethod(ProductController::class, 'applyCategorySegmentFilterToQuery'))
            ->invoke(app(ProductController::class), $query, $category);

        return $query;
    }

    public function test_main_categories_require_real_equipment_even_when_supplier_tags_are_wrong(): void
    {
        $cases = [
            '01' => [
                ['Lenovo laptop 16GB RAM 512GB SSD', 'HP EliteBook 840 16GB memory 1TB SSD'],
                ['Notebook carrying case', 'Notebook cases', 'ThinkPad docking station', 'Laptop battery', 'Laptop batteries', 'Laptop keyboard', 'Laptop HDMI cables'],
            ],
            '02' => [
                ['DESKTOP TC NEO 50S GEN 6 U7265 16G 512G', 'Dell OptiPlex desktop 16GB memory gigabit Ethernet'],
                ['CBS110 UNMANAGED 8-PORT GE, DESKTOP, EXT PS', 'Desktop gigabit Ethernet hub', 'HP all-in-one printer', 'Desktop keyboard', 'HP ZBook mobile workstation'],
            ],
            '03' => [
                ['Samsung monitor 27 inch', 'Dell UltraSharp 32 inch display'],
                ['Monitor arm', 'DisplayPort cable', 'Monitoring appliance', 'Laptop display replacement screen', 'Monitor privacy filter'],
            ],
            '04' => [
                ['Cisco managed switch 24 port', 'Wireless access-point Wi-Fi 6'],
                ['Switch cable', 'Router mounting module', 'KVM switch', 'Access point power supply', 'Nintendo Switch gaming console'],
            ],
            '06' => [
                ['HP LaserJet Pro MFP 4101', 'Canon imageFORMULA document scanner'],
                ['LaserJet toner cartridge', 'Printer paper tray', 'Scanner roller', 'Printer ribbon', 'Printhead replacement'],
            ],
        ];
        foreach ($cases as $segment => [$equipment, $accessories]) {
            DB::table('products')->delete();
            $segment = (string) $segment;
            $ids = [];
            foreach ($equipment as $name) {
                $ids[] = Product::create(['product_name' => $name, 'category_segment' => '99'])->id;
            }
            foreach ($accessories as $name) {
                Product::create(['product_name' => $name, 'category_segment' => $segment]);
            }
            Product::create(['product_name' => $equipment[0].' support license', 'category_segment' => $segment]);
            Product::create(['product_name' => $equipment[0].' software', 'category_segment' => $segment]);
            Product::create(['product_name' => $equipment[0], 'category_segment' => $segment, 'is_hardware' => false]);

            $this->assertSame($ids, $this->filtered($segment)->orderBy('id')->pluck('id')->all(), $segment);
        }
    }

    public function test_codes_names_slugs_and_category_unions_preserve_other_filters(): void
    {
        $laptop = Product::create(['product_name' => 'Lenovo ThinkPad T14', 'category_segment' => null]);
        $printer = Product::create(['product_name' => 'Canon printer', 'category_segment' => '01', 'manufacturer' => 'Canon']);
        Product::create(['product_name' => 'Printer toner', 'category_segment' => '06']);

        foreach (['01', 'Laptops & Notebooks', 'laptops-notebooks'] as $category) {
            $this->assertSame([$laptop->id], $this->filtered($category)->pluck('id')->all());
        }
        $this->assertSame([$laptop->id, $printer->id], $this->filtered('01,06')->orderBy('id')->pluck('id')->all());
        $this->assertSame([$printer->id], $this->filtered('01,06')->where('manufacturer', 'Canon')->pluck('id')->all());
        $this->assertSame(3, $this->filtered('')->count());
    }

    public function test_other_categories_keep_tagged_and_untagged_keyword_fallbacks(): void
    {
        $tagged = Product::create(['product_name' => 'Rack appliance', 'category_segment' => '05']);
        $untagged = Product::create(['product_name' => 'Dell PowerEdge server', 'category_segment' => null]);
        Product::create(['product_name' => 'Server accessory', 'category_segment' => '12']);

        $this->assertSame([$tagged->id, $untagged->id], $this->filtered('05')->orderBy('id')->pluck('id')->all());
    }

    public function test_category_filtering_happens_before_pagination_and_media_counts(): void
    {
        for ($index = 0; $index < 25; $index++) {
            Product::create(['product_name' => 'Laptop carrying bag', 'category_segment' => '01']);
        }
        $ids = [];
        for ($index = 0; $index < 3; $index++) {
            $ids[] = (string) (15349000 + $index);
            Product::create(['product_name' => 'Lenovo laptop '.$index, 'tdsynnex_product_id' => end($ids), 'category_segment' => '06']);
        }
        $method = new ReflectionMethod(ProductController::class, 'fetchPriceAvailabilityPageFromDatabaseUncached');
        $controller = app(ProductController::class);
        $first = $method->invoke($controller, '', null, null, null, true, 1, 2, [], false, false, 'hardware', '01');
        $second = $method->invoke($controller, '', null, null, null, true, 2, 2, [], false, false, 'hardware', '01');

        $this->assertSame(3, $first['total']);
        $this->assertTrue($first['has_more']);
        $this->assertCount(2, $first['records']);
        $this->assertSame(3, $second['total']);
        $this->assertFalse($second['has_more']);
        $this->assertCount(1, $second['records']);
        $this->assertSame(array_reverse($ids), array_column(array_merge($first['records'], $second['records']), 'productId'));
        $this->assertSame(['has_images' => 0, 'no_images' => 3], $first['media_counts']);
    }

    public function test_pinned_zero_stock_products_are_hidden_before_catalog_pagination(): void
    {
        Product::create(['product_name' => 'HP ZBook zero stock', 'tdsynnex_product_id' => 'zero', 'quantity' => 0, 'is_storefront_pinned' => true]);
        Product::create(['product_name' => 'HP ZBook in stock', 'tdsynnex_product_id' => 'stock', 'quantity' => 4]);
        $method = new ReflectionMethod(ProductController::class, 'fetchPriceAvailabilityPageFromDatabaseUncached');
        $result = $method->invoke(app(ProductController::class), 'HP ZBook', null, null, null, true, 1, 10, [], false, false, 'hardware', '');

        $this->assertSame(1, $result['total']);
        $this->assertSame(['stock'], array_column($result['records'], 'productId'));
    }

    public function test_category_counts_menu_and_vendor_facets_agree_with_filtered_equipment(): void
    {
        Product::create(['product_name' => 'Lenovo ThinkPad T14', 'category_segment' => '06']);
        Product::create(['product_name' => 'HP EliteBook 840', 'category_segment' => null, 'manufacturer' => 'HP']);
        Product::create(['product_name' => 'Canon printer', 'category_segment' => '01', 'manufacturer' => 'Canon']);
        Product::create(['product_name' => 'Laptop sleeve', 'category_segment' => '01', 'manufacturer' => 'Accessories Inc']);
        Product::create(['product_name' => 'LaserJet toner', 'category_segment' => '06', 'manufacturer' => 'Supplies Inc']);
        Product::create(['product_name' => 'Laptop', 'category_segment' => '01', 'is_available' => false]);
        Cache::put('storefront_capped_product_ids_v10_in-stock:all', [], 1800);
        DB::table('categories')->insert([
            ['name' => 'Laptops', 'slug' => 'laptops', 'segment_code' => '01'],
            ['name' => 'Printers', 'slug' => 'printers', 'segment_code' => '06'],
        ]);
        $controller = app(ProductController::class);
        $response = $controller->categories();
        $this->assertSame(200, $response->getStatusCode());
        $counts = collect($response->getData(true)['data']);
        $this->assertSame(2, $counts->firstWhere('value', '01')['count']);
        $this->assertSame(1, $counts->firstWhere('value', '06')['count']);

        $response = $controller->menuCategories();
        $this->assertSame(200, $response->getStatusCode());
        $menu = collect($response->getData(true)['data']);
        $laptops = $menu->firstWhere('segment_code', '01');
        $this->assertSame(2, $laptops['count']);
        $this->assertSame(['HP', 'LENOVO'], array_column($laptops['children'], 'name'));
        $this->assertSame([1, 1], array_column($laptops['children'], 'count'));
        $this->assertSame(1, $menu->firstWhere('segment_code', '06')['count']);
        $this->assertSame(2, $this->filtered('laptops')->where('is_available', true)->count());

        $vendors = (new ReflectionMethod(ProductController::class, 'getCuratedDefaultBrowseVendors'))
            ->invoke($controller, 50000, 100.0, null, true, false, 'hardware', '', '01');
        $this->assertSame(['HP' => 1, 'LENOVO' => 1], collect($vendors)->pluck('count', 'vendorName')->sortKeys()->all());
    }

    public function test_cold_menu_scans_products_once_and_reuses_cached_counts(): void
    {
        Product::create(['product_name' => 'Lenovo ThinkPad T14', 'category_segment' => '06']);
        Product::create(['product_name' => 'HP laptop', 'manufacturer' => 'HP', 'quantity' => 0]);
        Product::create(['product_name' => 'HP laptop', 'manufacturer' => 'HP', 'base_price' => 50]);
        Product::create(['product_name' => 'Laptop sleeve', 'category_segment' => '01']);
        Product::create(['product_name' => 'Canon printer', 'category_segment' => '01', 'manufacturer' => 'Canon']);
        Product::create(['product_name' => 'Dell PowerEdge server', 'category_segment' => null, 'manufacturer' => 'Dell']);
        Product::create(['product_name' => 'Rack appliance', 'category_segment' => '05', 'manufacturer' => '']);
        DB::table('categories')->insert([
            ['name' => 'Laptops', 'slug' => 'laptops', 'segment_code' => '01'],
            ['name' => 'Printers', 'slug' => 'printers', 'segment_code' => '06'],
            ['name' => 'Servers', 'slug' => 'servers', 'segment_code' => '05'],
            ['name' => 'Equipment', 'slug' => 'equipment', 'segment_code' => '01,06'],
        ]);

        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $controller = app(ProductController::class);
            $response = $controller->menuCategories();
            $this->assertSame(200, $response->getStatusCode());
            $menu = collect($response->getData(true)['data']);
            $this->assertSame(1, $menu->firstWhere('segment_code', '01')['count']);
            $this->assertSame(1, $menu->firstWhere('segment_code', '06')['count']);
            $this->assertSame(2, $menu->firstWhere('segment_code', '05')['count']);
            $this->assertSame(2, $menu->firstWhere('segment_code', '01,06')['count']);
            $this->assertCount(1, $menu->firstWhere('segment_code', '05')['children']);
            $productQueries = collect(DB::getQueryLog())->filter(
                static fn (array $entry): bool => str_contains($entry['query'], 'from "products"')
            );
            $this->assertCount(1, $productQueries, 'Cold menu must scan products once, not twice per category.');
            DB::flushQueryLog();
            $this->assertSame($response->getData(true), $controller->menuCategories()->getData(true));
            $this->assertSame([], DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    private function browse(string $search = '', string $category = ''): array
    {
        return (new ReflectionMethod(ProductController::class, 'fetchPriceAvailabilityPageFromDatabaseUncached'))
            ->invoke(app(ProductController::class), $search, null, null, null, true, 1, 10, [], false, false, 'hardware', $category);
    }

    public function test_printer_category_rejects_the_production_camera_extender_and_microphone(): void
    {
        $printer = Product::create(['product_name' => 'WASP WPL305 TT LABEL PRINTER', 'tdsynnex_product_id' => '1035358', 'category_segment' => '06']);
        foreach ([
            'CONNECT FOUR REMOTE DEVICES TO A LOCAL COMPUTER UP TO 330FT AWAY OVER A SINGLE P',
            'JABRA CAM IQ - CONNECTIVITY TECHNOLOGY: WIRED - 1920 X 1080',
            'SLX-D+ DIGITAL 2-CHANNEL WIRELESS MICROPHONE',
        ] as $name) {
            Product::create(['product_name' => $name, 'category_segment' => '06']);
        }
        $result = $this->browse('', '06');
        $this->assertSame(['1035358'], array_column($result['records'], 'productId'));
        $this->assertSame(1, $result['total']);
        $this->assertSame([$printer->id], $this->filtered('06')->pluck('id')->all());
    }

    public function test_generic_printer_search_finds_equipment_not_supplies_or_description_only_matches(): void
    {
        Product::create(['product_name' => 'HP OfficeJet Pro 9135', 'manufacturer' => 'HP', 'category_segment' => '99', 'tdsynnex_product_id' => 'officejet']);
        Product::create(['product_name' => 'Canon imageCLASS MF654', 'manufacturer' => 'Canon', 'category_segment' => '99', 'tdsynnex_product_id' => 'canon']);
        Product::create(['product_name' => 'HP LaserJet toner cartridge', 'manufacturer' => 'HP', 'category_segment' => '06']);
        Product::create(['product_name' => 'USB extender', 'description' => 'Connect printers and scanners remotely', 'category_segment' => '06']);
        Product::create(['product_name' => 'Jabra camera', 'category_segment' => '06']);

        $this->assertSame(['canon', 'officejet'], array_column($this->browse('printers')['records'], 'productId'));
        $this->assertSame(['officejet'], array_column($this->browse('HP printers')['records'], 'productId'));
    }

    public function test_multi_word_search_requires_all_terms_in_results_and_facets(): void
    {
        $wanted = Product::create(['product_name' => 'HP LaserJet Pro MFP 4101', 'manufacturer' => 'HP', 'tdsynnex_product_id' => '4101']);
        Product::create(['product_name' => 'HP OfficeJet printer 9010', 'manufacturer' => 'HP']);
        Product::create(['product_name' => 'Canon LaserJet 4101 printer', 'manufacturer' => 'Canon']);
        Product::create(['product_name' => 'HP LaserJet 4101 toner', 'manufacturer' => 'HP']);
        $result = $this->browse('HP printer 4101');
        $this->assertSame(['4101'], array_column($result['records'], 'productId'));

        $query = Product::query();
        (new ReflectionMethod(ProductController::class, 'applySearchFilterToQuery'))
            ->invoke(app(ProductController::class), $query, 'HP printer 4101');
        $this->assertSame([$wanted->id], $query->pluck('id')->all());
    }

    public function test_explicit_consumable_search_and_exact_part_numbers_remain_available(): void
    {
        Product::create(['product_name' => 'HP LaserJet 4101 toner cartridge', 'manufacturer' => 'HP', 'tdsynnex_product_id' => 'toner', 'mfg_part_no' => 'W1480A']);
        Product::create(['product_name' => 'HP LaserJet Pro MFP 4101', 'manufacturer' => 'HP', 'tdsynnex_product_id' => 'printer']);
        Product::create(['product_name' => 'Canon LaserJet toner', 'manufacturer' => 'Canon']);

        $this->assertSame(['toner'], array_column($this->browse('HP printer toner')['records'], 'productId'));
        $this->assertSame(['toner'], array_column($this->browse('W1480A')['records'], 'productId'));
        $this->assertSame([], $this->browse('HP printer toner', '06')['records']);
    }

    public function test_category_merchandising_priority_leads_images_and_newness_but_not_exact_searches(): void
    {
        Product::create(['product_name' => 'Canon printer', 'tdsynnex_product_id' => 'ranked', 'category_segment' => '06', 'storefront_rank' => 1]);
        Product::create(['product_name' => 'HP printer', 'tdsynnex_product_id' => 'pinned', 'category_segment' => '06', 'is_storefront_pinned' => true]);
        Product::create(['product_name' => 'Epson printer', 'tdsynnex_product_id' => 'new', 'category_segment' => '06', 'images' => [['imageUrl' => 'https://cdn.example.com/printer.jpg']]]);

        foreach (['06', 'printers-scanners', 'Printers & Scanners'] as $category) {
            $this->assertSame(['pinned', 'ranked', 'new'], array_column($this->browse('', $category)['records'], 'productId'));
        }
        $this->assertSame(['new'], array_column($this->browse('Epson printer', '06')['records'], 'productId'));
    }

    public function test_search_wildcards_are_literal_and_model_matches_lead_description_matches(): void
    {
        Product::create(['product_name' => 'LaserJet W1480A', 'tdsynnex_product_id' => 'model']);
        Product::create(['product_name' => 'Other item', 'description' => 'Compatible with W1480A', 'tdsynnex_product_id' => 'description', 'images' => [['imageUrl' => 'https://cdn.example.com/other.jpg']]]);
        Product::create(['product_name' => '100% printer', 'tdsynnex_product_id' => 'percent']);
        Product::create(['product_name' => '1000 printer', 'tdsynnex_product_id' => 'not-percent']);

        $this->assertSame(['model', 'description'], array_column($this->browse('W1480A')['records'], 'productId'));
        $this->assertSame(['percent'], array_column($this->browse('100%')['records'], 'productId'));
    }

    public function test_all_popular_categories_paginate_equipment_outside_the_default_browse_pool(): void
    {
        $method = new ReflectionMethod(ProductController::class, 'fetchPriceAvailabilityPageFromDatabaseUncached');
        $controller = app(ProductController::class);
        $names = ['01' => 'Lenovo laptop', '02' => 'Dell desktop', '03' => 'Samsung monitor', '04' => 'Cisco router', '06' => 'Canon printer'];
        $pool = Product::create(['product_name' => 'General browse mouse', 'category_segment' => '09']);
        Cache::put('storefront_capped_product_ids_v10_in-stock:all', [$pool->id], 1800);
        foreach ($names as $segment => $name) {
            $segment = (string) $segment;
            $expected = [];
            for ($index = 0; $index < 3; $index++) {
                $sku = $segment.'-equipment-'.$index;
                $expected[] = $sku;
                Product::create(['product_name' => $name.' '.$index, 'tdsynnex_product_id' => $sku, 'category_segment' => '99', 'storefront_rank' => $index]);
            }
            Product::create(['product_name' => $name.' unavailable', 'category_segment' => $segment, 'is_available' => false]);
            Product::create(['product_name' => $name.' discontinued', 'category_segment' => $segment, 'is_discontinued' => true]);
            Product::create(['product_name' => $name.' no stock', 'category_segment' => $segment, 'quantity' => 0]);
            Product::create(['product_name' => $name.' low price', 'category_segment' => $segment, 'base_price' => 1]);
            $first = $method->invoke($controller, '', null, null, null, true, 1, 2, [], true, true, 'hardware', $segment);
            $second = $method->invoke($controller, '', null, null, null, true, 2, 2, [], true, true, 'hardware', $segment);
            $this->assertSame(3, $first['total'], $segment);
            $this->assertSame(3, $second['total'], $segment);
            $this->assertTrue($first['has_more']);
            $this->assertFalse($second['has_more']);
            $this->assertSame($expected, array_column(array_merge($first['records'], $second['records']), 'productId'), $segment);
            $this->assertSame(['has_images' => 0, 'no_images' => 3], $first['media_counts']);
        }
    }

    public function test_unfiltered_browse_keeps_the_cap_while_brand_browsing_uses_the_full_catalog(): void
    {
        $pool = Product::create(['product_name' => 'Lenovo laptop', 'manufacturer' => 'Lenovo', 'tdsynnex_product_id' => 'pool', 'category_segment' => '01']);
        Product::create(['product_name' => 'HP LaserJet printer', 'manufacturer' => 'HP', 'tdsynnex_product_id' => 'outside', 'category_segment' => '06']);
        Cache::put('storefront_capped_product_ids_v10_in-stock:all', [$pool->id], 1800);
        $method = new ReflectionMethod(ProductController::class, 'fetchPriceAvailabilityPageFromDatabaseUncached');
        $controller = app(ProductController::class);
        $general = $method->invoke($controller, '', null, null, null, true, 1, 10, [], true, true, 'hardware', '');
        $brand = $method->invoke($controller, '', null, null, null, true, 1, 10, ['HP'], true, true, 'hardware', '');
        $this->assertSame(['pool'], array_column($general['records'], 'productId'));
        $this->assertSame(1, $general['total']);
        $this->assertSame(['outside'], array_column($brand['records'], 'productId'));
        $this->assertSame(1, $brand['total']);
    }

    public function test_search_facets_include_database_equipment_outside_the_browse_pool(): void
    {
        Product::create(['product_name' => 'HP LaserJet Pro 4101 printer', 'manufacturer' => 'HP', 'category_segment' => '06']);
        Product::create(['product_name' => 'Canon printer', 'manufacturer' => 'Canon', 'category_segment' => '06']);
        Cache::put('storefront_capped_product_ids_v10_in-stock:all', [], 1800);
        $controller = app(ProductController::class);
        $categories = (new ReflectionMethod(ProductController::class, 'computeCategoryGroupCounts'))
            ->invoke($controller, true, 100.0, null, true, 'hardware', 'HP printers');
        $this->assertSame(1, collect($categories)->firstWhere('value', '06')['count']);
        $vendors = (new ReflectionMethod(ProductController::class, 'getCuratedDefaultBrowseVendors'))
            ->invoke($controller, 50000, 100.0, null, true, true, 'hardware', 'HP printers', '06');
        $this->assertSame(['HP' => 1], collect($vendors)->pluck('count', 'vendorName')->all());
    }

    public function test_large_category_totals_and_last_page_are_not_truncated_to_the_shared_pool(): void
    {
        $rows = [];
        for ($index = 1; $index <= 1005; $index++) {
            $rows[] = [
                'product_name' => 'HP LaserJet printer '.$index,
                'tdsynnex_product_id' => 'printer-'.$index,
                'category_segment' => '06',
                'storefront_rank' => $index,
            ];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('products')->insert($chunk);
        }
        Cache::put('storefront_capped_product_ids_v10_in-stock:all', Product::orderBy('id')->limit(1000)->pluck('id')->all(), 1800);
        $method = new ReflectionMethod(ProductController::class, 'fetchPriceAvailabilityPageFromDatabaseUncached');
        $controller = app(ProductController::class);
        $first = $method->invoke($controller, '', null, null, null, true, 1, 100, [], true, true, 'hardware', '06');
        $last = $method->invoke($controller, '', null, null, null, true, 11, 100, [], true, true, 'hardware', '06');
        $this->assertSame(1005, $first['total']);
        $this->assertSame(1005, $last['total']);
        $this->assertCount(100, $first['records']);
        $this->assertCount(5, $last['records']);
        $this->assertTrue($first['has_more']);
        $this->assertFalse($last['has_more']);
        $this->assertSame(['printer-1001', 'printer-1002', 'printer-1003', 'printer-1004', 'printer-1005'], array_column($last['records'], 'productId'));
    }

    public function test_reviews_filter_returns_filtered_totals_even_with_a_populated_default_pool(): void
    {
        Schema::create('product_reviews', function (Blueprint $table) {
            $table->id();
            $table->string('product_id');
        });
        $ids = [];
        for ($index = 1; $index <= 25; $index++) {
            $ids[] = Product::create([
                'product_name' => 'HP printer '.$index,
                'tdsynnex_product_id' => 'printer-'.$index,
                'tdsynnex_sku_no' => 'sku-'.$index,
                'category_segment' => '06',
            ])->id;
        }
        Cache::put('storefront_capped_product_ids_v10_in-stock:all', $ids, 1800);
        $method = new ReflectionMethod(ProductController::class, 'fetchPriceAvailabilityPageFromDatabaseUncached');
        $controller = app(ProductController::class);
        foreach ([1, 3] as $page) {
            $result = $method->invoke($controller, '', null, null, null, true, $page, 10, [], true, true, 'hardware', '', 'Has Reviews');
            $this->assertSame([], $result['records']);
            $this->assertSame(0, $result['total']);
            $this->assertFalse($result['has_more']);
        }
        Cache::flush();
        DB::table('product_reviews')->insert([['product_id' => 'printer-1'], ['product_id' => 'sku-2']]);
        $result = $method->invoke($controller, '', null, null, null, true, 1, 10, [], true, true, 'hardware', '', 'Has Reviews');
        $this->assertSame(2, $result['total']);
        $this->assertCount(2, $result['records']);
        $this->assertFalse($result['has_more']);
        $beyond = $method->invoke($controller, '', null, null, null, true, 3, 10, [], true, true, 'hardware', '', 'Has Reviews');
        $this->assertSame([], $beyond['records']);
        $this->assertSame(2, $beyond['total']);
    }
}
