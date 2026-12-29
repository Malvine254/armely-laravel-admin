<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class ProductionDebugConfigurationTest extends TestCase
{
    public function test_provider_disables_cached_production_debug_and_logs_it(): void
    {
        config(['app.env' => 'production', 'app.debug' => true, 'app.debug_requested' => false]);
        Log::spy();
        (new AppServiceProvider($this->app))->boot();

        $this->assertFalse(config('app.debug'));
        Log::shouldHaveReceived('critical')->with('Production debug mode was requested and has been disabled.')->once();
    }
}
