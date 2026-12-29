<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\IsolatedMySqlDatabase;

class IsolatedMySqlDatabaseTest extends TestCase
{
    public function test_unapproved_database_is_rejected_before_connection(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The requested database is not an approved test database.');

        IsolatedMySqlDatabase::prepare('application_database', [], __DIR__.'/missing-cache.php');
    }

    public function test_missing_test_key_is_rejected_before_connection(): void
    {
        $previousKey = getenv('ARMELY_TEST_APP_KEY');
        $previousOptIn = getenv('ARMELY_DISPOSABLE_MYSQL');
        $previousPassword = getenv('DB_PASSWORD');

        try {
            putenv('ARMELY_TEST_APP_KEY');
            putenv('ARMELY_DISPOSABLE_MYSQL=1');
            putenv('DB_PASSWORD=synthetic-test-password');
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Tests require isolated MySQL credentials, a test application key and no cached test configuration.');
            IsolatedMySqlDatabase::prepare('armely_store_test', [], __DIR__.'/missing-cache.php');
        } finally {
            $previousKey === false ? putenv('ARMELY_TEST_APP_KEY') : putenv('ARMELY_TEST_APP_KEY='.$previousKey);
            $previousOptIn === false ? putenv('ARMELY_DISPOSABLE_MYSQL') : putenv('ARMELY_DISPOSABLE_MYSQL='.$previousOptIn);
            $previousPassword === false ? putenv('DB_PASSWORD') : putenv('DB_PASSWORD='.$previousPassword);
        }
    }

    public function test_unexpected_host_is_rejected_before_connection(): void
    {
        $previous = [];
        foreach (['ARMELY_DISPOSABLE_MYSQL', 'DB_PASSWORD', 'DB_HOST', 'ARMELY_TEST_APP_KEY'] as $name) {
            $previous[$name] = getenv($name);
        }

        try {
            putenv('ARMELY_DISPOSABLE_MYSQL=1');
            putenv('DB_PASSWORD=synthetic-test-password');
            putenv('DB_HOST=not-local');
            putenv('ARMELY_TEST_APP_KEY=base64:'.base64_encode(random_bytes(32)));

            try {
                $configCache = sys_get_temp_dir().DIRECTORY_SEPARATOR.'armely-guard-'.bin2hex(random_bytes(8))
                    .DIRECTORY_SEPARATOR.'bootstrap'.DIRECTORY_SEPARATOR.'cache'.DIRECTORY_SEPARATOR.'testing-config.php';
                IsolatedMySqlDatabase::prepare('armely_store_test', ['DB_HOST' => '127.0.0.1'], $configCache);
                $this->fail('An unexpected host must be rejected.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Unsafe test configuration: DB_HOST.', $exception->getMessage());
            }
        } finally {
            foreach ($previous as $name => $value) {
                $value === false ? putenv($name) : putenv($name.'='.$value);
            }
        }

    }

    public function test_working_copy_with_environment_file_is_rejected_before_connection(): void
    {
        $previousOptIn = getenv('ARMELY_DISPOSABLE_MYSQL');
        $previousPassword = getenv('DB_PASSWORD');
        $previousKey = getenv('ARMELY_TEST_APP_KEY');
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'armely-test-'.bin2hex(random_bytes(8));
        mkdir($root.DIRECTORY_SEPARATOR.'bootstrap'.DIRECTORY_SEPARATOR.'cache', 0700, true);
        file_put_contents($root.DIRECTORY_SEPARATOR.'.env', 'APP_ENV=testing');

        try {
            putenv('ARMELY_DISPOSABLE_MYSQL=1');
            putenv('DB_PASSWORD=synthetic-test-password');
            putenv('ARMELY_TEST_APP_KEY=base64:'.base64_encode(random_bytes(32)));

            try {
                IsolatedMySqlDatabase::prepare(
                    'armely_store_test',
                    [],
                    $root.DIRECTORY_SEPARATOR.'bootstrap'.DIRECTORY_SEPARATOR.'cache'.DIRECTORY_SEPARATOR.'testing-config.php'
                );
                $this->fail('A working copy containing an environment file must be rejected.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Run tests in a working copy without environment files.', $exception->getMessage());
            }
        } finally {
            $previousOptIn === false ? putenv('ARMELY_DISPOSABLE_MYSQL') : putenv('ARMELY_DISPOSABLE_MYSQL='.$previousOptIn);
            $previousPassword === false ? putenv('DB_PASSWORD') : putenv('DB_PASSWORD='.$previousPassword);
            $previousKey === false ? putenv('ARMELY_TEST_APP_KEY') : putenv('ARMELY_TEST_APP_KEY='.$previousKey);
            unlink($root.DIRECTORY_SEPARATOR.'.env');
            rmdir($root.DIRECTORY_SEPARATOR.'bootstrap'.DIRECTORY_SEPARATOR.'cache');
            rmdir($root.DIRECTORY_SEPARATOR.'bootstrap');
            rmdir($root);
        }
    }
}
