<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\User;
use App\Services\MatchingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class MatchingControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_records_return_200_with_matches_and_performance(): void
    {
        $this->actingAs(User::factory()->create());
        $records = $this->matchingRecords();

        $response = $this->postJson('/api/match', ['records' => $records]);

        $response
            ->assertOk()
            ->assertExactJsonStructure([
                'ok',
                'matches' => ['*' => ['id', 'sequence', 'elb', 'score', 'status', 'explanation', 'evidence']],
                'performance' => ['totalMs', 'prepareMs', 'indexMs', 'matchingMs', 'possiblePairs', 'candidatePairs', 'shortlistedPairs', 'fuzzyComparisons', 'confirmedCount', 'reviewQueueCount', 'blockedReasons', 'peakMemoryBytes'],
            ])
            ->assertJsonPath('ok', true)
            ->assertJsonPath('matches.0.sequence', '4726170')
            ->assertJsonPath('matches.0.elb', '103030092')
            ->assertJsonPath('matches.0.status', 'Confirmed')
            ->assertJsonPath('performance.possiblePairs', 1)
            ->assertJsonPath('performance.confirmedCount', 1);
    }

    public function test_missing_records_return_400_with_original_error(): void
    {
        $this->actingAs(User::factory()->create());
        $response = $this->postJson('/api/match');

        $response
            ->assertBadRequest()
            ->assertExactJson([
                'ok' => false,
                'error' => 'No extracted records were supplied.',
            ]);
    }

    public function test_non_array_record_returns_400_instead_of_reaching_matcher(): void
    {
        $this->actingAs(User::factory()->create());
        $response = $this->postJson('/api/match', ['records' => ['invalid-record']]);

        $response
            ->assertBadRequest()
            ->assertExactJson([
                'ok' => false,
                'error' => 'No extracted records were supplied.',
            ]);
    }

    public function test_empty_record_array_preserves_original_successful_response(): void
    {
        $this->actingAs(User::factory()->create());
        $response = $this->postJson('/api/match', ['records' => []]);

        $response
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonCount(0, 'matches')
            ->assertJsonPath('performance.possiblePairs', 0)
            ->assertJsonPath('performance.confirmedCount', 0)
            ->assertJsonPath('performance.reviewQueueCount', 0);
    }

    public function test_unexpected_matching_failure_returns_500_with_original_error(): void
    {
        $this->actingAs(User::factory()->create());
        $this->mock(MatchingService::class)
            ->shouldReceive('matchRecordsDetailed')
            ->once()
            ->andThrow(new RuntimeException('Unexpected failure'));

        $response = $this->postJson('/api/match', ['records' => $this->matchingRecords()]);

        $response
            ->assertInternalServerError()
            ->assertExactJson([
                'ok' => false,
                'error' => 'The matching service encountered an internal error. Check the PHP error log for details.',
            ]);
    }

    private function matchingRecords(): array
    {
        return [
            ['identifier' => '4726170', 'type' => 'Sequence', 'date' => '2026-11-01', 'description' => 'WINDOW SHADE LOCATED AT 2D IS MISSING', 'closingSign' => 'PILOT', 'closingStation' => 'ILO', 'aircraft' => '7295', 'ata' => '25-20'],
            ['identifier' => '103030092', 'type' => 'ELB WO', 'date' => '2026-11-01', 'description' => '4726170 WINDOW SHADE LOCARED AT 2D IS MISSING', 'closingSign' => 'PILOT', 'closingStation' => 'ILO', 'aircraft' => '7295', 'ata' => '25-20'],
        ];
    }
}
