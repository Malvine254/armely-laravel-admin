<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class ProductionDebugConfigurationTest extends TestCase
{
    public function test_both_app_configurations_disable_requested_debug_in_production(): void
    {
        $original = [];
        foreach (['APP_ENV', 'APP_DEBUG'] as $name) {
            $original[$name] = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
        }

        try {
            foreach (['production' => false, 'Production ' => false, '' => false, 'local' => true] as $environment => $expected) {
                foreach (['APP_ENV' => $environment, 'APP_DEBUG' => 'true'] as $name => $value) {
                    putenv("{$name}={$value}");
                    $_ENV[$name] = $value;
                    $_SERVER[$name] = $value;
                }
                foreach ([config_path('app.php'), base_path('store'.DIRECTORY_SEPARATOR.'config'.DIRECTORY_SEPARATOR.'app.php')] as $path) {
                    $config = require $path;
                    $this->assertSame($expected, $config['debug'], $path.' '.$environment);
                    $this->assertTrue($config['debug_requested']);
                }
            }
        } finally {
            foreach ($original as $name => [$process, $env, $server]) {
                $process === false ? putenv($name) : putenv("{$name}={$process}");
                if ($env === null) {
                    unset($_ENV[$name]);
                } else {
                    $_ENV[$name] = $env;
                }
                if ($server === null) {
                    unset($_SERVER[$name]);
                } else {
                    $_SERVER[$name] = $server;
                }
            }
        }
    }

    public function test_provider_disables_cached_production_debug_and_logs_it(): void
    {
        config(['app.env' => 'production', 'app.debug' => true, 'app.debug_requested' => false]);
        Log::spy();
        (new AppServiceProvider($this->app))->boot();

        $this->assertFalse(config('app.debug'));
        Log::shouldHaveReceived('critical')->with('Production debug mode was requested and has been disabled.')->once();
    }
}
