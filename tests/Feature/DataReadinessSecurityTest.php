<?php

namespace Tests\Feature;

use Egulias\EmailValidator\EmailValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Torann\GeoIP\Facades\GeoIP;
use Tests\TestCase;

class DataReadinessSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mock(EmailValidator::class, fn ($mock) => $mock->shouldReceive('isValid')->andReturn(true));
        Http::fake();
        config(['services.azure_mail.verify_dns' => false]);
    }

    public function test_consistent_bounded_scores_are_accepted(): void
    {
        GeoIP::shouldReceive('getLocation')->once()->andReturn((object) ['country' => 'Test', 'city' => 'Test']);

        $this->postJson(route('data-readiness.submit'), $this->payload())
            ->assertOk()->assertJsonPath('success', true);

        $this->assertDatabaseHas('data_readiness_leads', ['email' => 'lead@example.test', 'overall_score' => 30]);
        Http::assertNothingSent();
    }

    public function test_mismatched_and_out_of_bounds_scores_are_rejected(): void
    {
        $this->postJson(route('data-readiness.submit'), array_replace($this->payload(), ['score' => 31]))
            ->assertUnprocessable()->assertJsonValidationErrors('score');
        $this->postJson(route('data-readiness.submit'), array_replace($this->payload(), ['pScores' => [1, 1, 1, 0, 13]]))
            ->assertUnprocessable()->assertJsonValidationErrors('pScores.4');
        $this->postJson(route('data-readiness.submit'), array_replace($this->payload(), ['pScores' => ['a' => 1]]))
            ->assertUnprocessable()->assertJsonValidationErrors('pScores');

        $this->assertDatabaseMissing('data_readiness_leads', ['email' => 'lead@example.test']);
        Http::assertNothingSent();
    }

    private function payload(): array
    {
        return [
            'first' => 'Test',
            'last' => 'Lead',
            'email' => 'lead@example.test',
            'company' => 'Example',
            'role' => 'Analyst',
            'score' => 30,
            'pScores' => [1, 1, 1, 0, 0],
        ];
    }
}
