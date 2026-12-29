<?php

namespace Tests;

require_once __DIR__.'/../../tests/Support/IsolatedMySqlDatabase.php';
require_once __DIR__.'/../../tests/Support/OfflineHttpFactory.php';

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Tests\Support\IsolatedMySqlDatabase;
use Tests\Support\OfflineHttpFactory;
use Throwable;

abstract class TestCase extends BaseTestCase
{
    private ?IsolatedMySqlDatabase $isolatedDatabase = null;

    protected function setUp(): void
    {
        $settings = [
            'APP_ENV' => 'testing',
            'APP_CONFIG_CACHE' => 'bootstrap/cache/testing-config.php',
            'CACHE_STORE' => 'array',
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '3306',
            'DB_DATABASE' => 'armely_store_test',
            'DB_USERNAME' => 'armely_test',
            'DB_URL' => '',
            'DB_SOCKET' => '',
            'MAIN_DB_DATABASE' => 'armely_corporate_test',
            'MAIL_MAILER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'SESSION_DRIVER' => 'array',
        ];

        $this->isolatedDatabase = IsolatedMySqlDatabase::prepare(
            'armely_store_test', $settings, __DIR__.'/../bootstrap/cache/testing-config.php', ['armely_corporate_test']
        );
        RefreshDatabaseState::$migrated = false;
        try {
            parent::setUp();
            Http::swap(new OfflineHttpFactory($this->app['events']));
            Http::preventStrayRequests();
        } catch (Throwable $exception) {
            $this->isolatedDatabase->release();
            $this->isolatedDatabase = null;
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
        }
    }
}
