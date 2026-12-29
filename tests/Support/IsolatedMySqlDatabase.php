<?php

namespace Tests\Support;

use PDO;
use RuntimeException;

final class IsolatedMySqlDatabase
{
    private function __construct(private PDO $connection, private array $lockNames) {}

    public static function prepare(string $database, array $settings, string $configCache, array $additionalDatabases = []): self
    {
        $databases = array_values(array_unique([$database, ...$additionalDatabases]));
        foreach ($databases as $name) {
            if (!in_array($name, ['armely_corporate_test', 'armely_store_test'], true)) {
                throw new RuntimeException('The requested database is not an approved test database.');
            }
        }
        $testKey = getenv('ARMELY_TEST_APP_KEY');
        $decodedKey = is_string($testKey) && str_starts_with($testKey, 'base64:')
            ? base64_decode(substr($testKey, 7), true) : false;
        if (getenv('ARMELY_DISPOSABLE_MYSQL') !== '1'
            || is_file($configCache)
            || getenv('DB_PASSWORD') === false
            || getenv('DB_PASSWORD') === ''
            || $decodedKey === false
            || strlen($decodedKey) !== 32) {
            throw new RuntimeException('Tests require isolated MySQL credentials, a test application key and no cached test configuration.');
        }

        $applicationRoot = dirname($configCache, 3);
        foreach (['.env', '.env.testing'] as $environmentFile) {
            if (is_file($applicationRoot.DIRECTORY_SEPARATOR.$environmentFile)) {
                throw new RuntimeException('Run tests in a working copy without environment files.');
            }
        }

        foreach ($settings as $key => $value) {
            if (getenv($key) !== $value) {
                throw new RuntimeException("Unsafe test configuration: {$key}.");
            }
            $_SERVER[$key] = $value;
            $_ENV[$key] = $value;
        }
        $_SERVER['DB_PASSWORD'] = getenv('DB_PASSWORD');
        $_ENV['DB_PASSWORD'] = getenv('DB_PASSWORD');
        putenv('APP_KEY='.$testKey);
        $_SERVER['APP_KEY'] = $testKey;
        $_ENV['APP_KEY'] = $testKey;

        $connection = new PDO(
            "mysql:host=127.0.0.1;port=3306;dbname={$database};charset=utf8mb4",
            'armely_test',
            getenv('DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3]
        );

        if ($connection->query('SELECT DATABASE()')->fetchColumn() !== $database
            || $connection->query('SELECT CURRENT_USER()')->fetchColumn() !== 'armely_test@localhost') {
            throw new RuntimeException('Unexpected test database or account identity.');
        }

        $role = $connection->query('SELECT CURRENT_ROLE()')->fetchColumn();
        if ($role !== null && $role !== false && strtoupper((string) $role) !== 'NONE') {
            throw new RuntimeException('The test account must not have an active database role.');
        }

        $grants = $connection->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN);
        $usage = array_filter($grants, static fn (string $grant): bool =>
            str_starts_with($grant, 'GRANT USAGE ON *.* TO `armely_test`@`localhost`')
            && !preg_match('/\bWITH\b/i', $grant)
        );
        $expected = [
            'GRANT ALL PRIVILEGES ON `armely\_corporate\_test`.* TO `armely_test`@`localhost`',
            'GRANT ALL PRIVILEGES ON `armely\_store\_test`.* TO `armely_test`@`localhost`',
        ];
        if (count($grants) !== 3 || count($usage) !== 1 || array_diff($expected, $grants) !== []) {
            throw new RuntimeException('The test account has unexpected database privileges.');
        }

        sort($databases);
        $lockNames = [];
        foreach ($databases as $name) {
            $lockName = 'armely-tests:'.$name;
            $lock = $connection->prepare('SELECT GET_LOCK(?, 0)');
            $lock->execute([$lockName]);
            if ((int) $lock->fetchColumn() !== 1) {
                throw new RuntimeException('The test database is already in use by another test process.');
            }
            $lockNames[] = $lockName;
        }

        $isolated = new self($connection, $lockNames);
        foreach ($databases as $name) {
            $isolated->clearSchema($name);
        }

        return $isolated;
    }

    public function release(): void
    {
        foreach ($this->lockNames as $lockName) {
            $release = $this->connection->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lockName]);
            if ((int) $release->fetchColumn() !== 1) {
                throw new RuntimeException('The test database lock was not held.');
            }
        }
    }

    private function clearSchema(string $database): void
    {
        foreach (['ROUTINES' => 'ROUTINE_SCHEMA', 'EVENTS' => 'EVENT_SCHEMA'] as $table => $column) {
            $query = $this->connection->prepare("SELECT COUNT(*) FROM information_schema.{$table} WHERE {$column} = ?");
            $query->execute([$database]);
            if ((int) $query->fetchColumn() !== 0) {
                throw new RuntimeException('The test database contains unsupported schema objects.');
            }
        }

        $query = $this->connection->prepare(
            'SELECT TABLE_NAME, TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY TABLE_TYPE DESC'
        );
        $query->execute([$database]);
        $tables = $query->fetchAll(PDO::FETCH_ASSOC);

        $this->connection->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($tables as $table) {
                if (!in_array($table['TABLE_TYPE'], ['BASE TABLE', 'VIEW'], true)) {
                    throw new RuntimeException('The test database contains an unsupported table type.');
                }
                $type = $table['TABLE_TYPE'] === 'VIEW' ? 'VIEW' : 'TABLE';
                $name = str_replace('`', '``', $table['TABLE_NAME']);
                $this->connection->exec("DROP {$type} `{$database}`.`{$name}`");
            }
        } finally {
            $this->connection->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }
}
