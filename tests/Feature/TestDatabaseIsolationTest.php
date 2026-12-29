<?php

namespace Tests\Feature;

use GuzzleHttp\Client;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Depends;
use RuntimeException;
use Tests\TestCase;

class TestDatabaseIsolationTest extends TestCase
{
    public function test_schema_can_be_created_for_one_test(): void
    {
        Schema::create('isolation_probe', fn (Blueprint $table) => $table->id());

        $this->assertTrue(Schema::hasTable('isolation_probe'));
    }

    #[Depends('test_schema_can_be_created_for_one_test')]
    public function test_schema_does_not_leak_into_the_next_test(): void
    {
        $this->assertFalse(Schema::hasTable('isolation_probe'));
    }

    public function test_database_is_locked_against_other_test_processes(): void
    {
        $result = DB::selectOne('SELECT GET_LOCK(?, 0) AS acquired', ['armely-tests:armely_corporate_test']);

        $this->assertSame(0, (int) $result->acquired);
    }

    public function test_http_fakes_work_but_unmatched_requests_are_blocked(): void
    {
        Http::fake(['example.test/*' => Http::response(['ok' => true])]);

        $this->assertTrue(Http::get('https://example.test/')->json('ok'));
        $this->expectException(RuntimeException::class);
        Http::get('https://unmatched.test/');
    }

    public function test_injected_guzzle_clients_cannot_make_live_requests(): void
    {
        $this->expectException(\OutOfBoundsException::class);
        $this->app->make(Client::class)->get('https://unmatched.test/');
    }
}
