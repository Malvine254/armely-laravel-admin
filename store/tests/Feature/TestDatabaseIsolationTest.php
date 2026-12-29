<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Depends;
use Tests\TestCase;

class TestDatabaseIsolationTest extends TestCase
{
    public function test_schema_can_be_created_for_one_test(): void
    {
        Schema::create('isolation_probe', fn (Blueprint $table) => $table->id());
        DB::statement('CREATE TABLE `armely_corporate_test`.`isolation_probe` (`id` BIGINT NOT NULL)');

        $this->assertTrue(Schema::hasTable('isolation_probe'));
    }

    #[Depends('test_schema_can_be_created_for_one_test')]
    public function test_schema_does_not_leak_into_the_next_test(): void
    {
        $this->assertFalse(Schema::hasTable('isolation_probe'));
        $this->assertSame(0, (int) DB::scalar(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?',
            ['armely_corporate_test', 'isolation_probe']
        ));
    }

    public function test_database_is_locked_against_other_test_processes(): void
    {
        $result = DB::selectOne('SELECT GET_LOCK(?, 0) AS acquired', ['armely-tests:armely_store_test']);

        $this->assertSame(0, (int) $result->acquired);
        $result = DB::selectOne('SELECT GET_LOCK(?, 0) AS acquired', ['armely-tests:armely_corporate_test']);
        $this->assertSame(0, (int) $result->acquired);
    }
}
