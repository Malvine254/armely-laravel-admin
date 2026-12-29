<?php

namespace Tests;

use App\Models\Admin;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Support\IsolatedMySqlDatabase;
use Tests\Support\OfflineHttpFactory;
use Throwable;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    private ?IsolatedMySqlDatabase $isolatedDatabase = null;
    private string|false $executionTimeLimit = false;

    protected function setUp(): void
    {
        $this->executionTimeLimit = ini_get('max_execution_time');
        $settings = [
            'APP_ENV' => 'testing',
            'APP_CONFIG_CACHE' => 'bootstrap/cache/testing-config.php',
            'CACHE_STORE' => 'array',
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '3306',
            'DB_DATABASE' => 'armely_corporate_test',
            'DB_USERNAME' => 'armely_test',
            'DB_URL' => '',
            'DB_SOCKET' => '',
            'MAIL_MAILER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'SESSION_DRIVER' => 'array',
        ];

        $this->isolatedDatabase = IsolatedMySqlDatabase::prepare(
            'armely_corporate_test', $settings, __DIR__.'/../bootstrap/cache/testing-config.php'
        );
        RefreshDatabaseState::$migrated = false;
        try {
            parent::setUp();
            $this->app->bind(Client::class, fn () => new Client([
                'handler' => HandlerStack::create(new MockHandler()),
            ]));
            Http::swap(new OfflineHttpFactory($this->app['events']));
            Http::preventStrayRequests();
        } catch (Throwable $exception) {
            $this->isolatedDatabase->release();
            $this->isolatedDatabase = null;
            $this->restoreExecutionTimeLimit();
            throw $exception;
        }
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->isolatedDatabase?->release();
            $this->isolatedDatabase = null;
            $this->restoreExecutionTimeLimit();
        }
    }

    private function restoreExecutionTimeLimit(): void
    {
        if ($this->executionTimeLimit !== false && ini_set('max_execution_time', $this->executionTimeLimit) === false) {
            throw new RuntimeException('Unable to restore the test execution time limit.');
        }
    }

    protected function prepareSecurityEventSchema(): void
    {
        (require database_path('migrations/2026_12_28_000005_create_security_events_table.php'))->up();
        (require database_path('migrations/2026_12_29_000002_create_corporate_admin_sessions.php'))->up();
    }

    protected function createTestAdmin(): Admin
    {
        return Admin::create([
            'name' => 'Test Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('test-only-password'),
            'role' => 'Super Admin',
            'status' => 'active',
        ]);
    }
}
