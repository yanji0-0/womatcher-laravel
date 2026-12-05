<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\User;
use App\Services\MatchingService;
use App\Services\WorkOrderReferenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class MatchingControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_records_return_200_with_matches_and_performance(): void
    {
        $this->actingAs(User::factory()->create());
        $this->app->instance(
            WorkOrderReferenceService::class,
            new WorkOrderReferenceService(base_path('tests/Fixtures/reference-data.json'))
        );
        $records = $this->matchingRecords();

        $response = $this->postJson('/api/match', ['records' => $records]);

        $response
            ->assertOk()
            ->assertExactJsonStructure([
                'ok',
                'matches' => ['*' => ['id', 'sequence', 'elb', 'score', 'status', 'explanation', 'evidence']],
                'performance' => ['totalMs', 'prepareMs', 'referenceDataLoadMs', 'indexMs', 'matchingMs', 'possiblePairs', 'candidatePairs', 'shortlistedPairs', 'fuzzyComparisons', 'confirmedCount', 'reviewQueueCount', 'blockedReasons', 'peakMemoryBytes'],
            ])
            ->assertJsonPath('ok', true)
            ->assertJsonPath('matches.0.sequence', '4726170')
            ->assertJsonPath('matches.0.elb', '103030092')
            ->assertJsonPath('matches.0.status', 'Confirmed')
            ->assertJsonPath('matches.0.evidence.sequenceClosingStationReferenceStatus', 'UNKNOWN')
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

    public function test_standardized_work_order_fields_are_accepted_by_the_matching_endpoint(): void
    {
        $this->actingAs(User::factory()->create());

        $response = $this->postJson('/api/match', ['records' => [
            [
                'woNumber' => '4726170',
                'recordType' => 'Sequence',
                'aircraftRegistration' => 'RP-C123',
                'header' => 'WINDOW SHADE LOCATED AT 2D',
                'text' => 'IS MISSING',
                'issueDate' => '2026-11-01',
                'issueStation' => 'MNL',
                'closingDate' => '2026-11-02',
                'closingStation' => 'ILO',
                'closingSign' => 'PILOT',
            ],
            [
                'woNumber' => '103030092',
                'recordType' => 'ELB WO',
                'aircraftRegistration' => 'RP-C123',
                'header' => '4726170 WINDOW SHADE LOCATED AT 2D',
                'text' => 'IS MISSING',
                'issueDate' => '2026-11-01',
                'issueStation' => 'MNL',
                'closingDate' => '2026-11-02',
                'closingStation' => 'ILO',
                'closingSign' => 'PILOT',
            ],
        ]]);

        $response
            ->assertOk()
            ->assertJsonPath('matches.0.status', 'Confirmed')
            ->assertJsonPath('matches.0.evidence.directReference', true)
            ->assertJsonPath('matches.0.evidence.directReferenceFields.0', 'header');
    }

    public function test_unexpected_matching_failure_returns_500_with_original_error(): void
    {
        $this->actingAs(User::factory()->create());
        Log::spy();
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

        Log::shouldHaveReceived('warning')
            ->once()
            ->with('Work order matching request was slow or unsuccessful.', \Mockery::on(
                static fn (array $context): bool => $context['status'] === 500
                    && isset($context['duration_ms'], $context['peak_memory_bytes'])
                    && array_keys($context) === ['status', 'duration_ms', 'peak_memory_bytes']
            ));
    }

    private function matchingRecords(): array
    {
        return [
            ['identifier' => '4726170', 'type' => 'Sequence', 'date' => '2026-11-01', 'description' => 'WINDOW SHADE LOCATED AT 2D IS MISSING', 'closingSign' => 'PILOT', 'closingStation' => 'ILO', 'aircraft' => '7295', 'ata' => '25-20'],
            ['identifier' => '103030092', 'type' => 'ELB WO', 'date' => '2026-11-01', 'description' => '4726170 WINDOW SHADE LOCARED AT 2D IS MISSING', 'closingSign' => 'PILOT', 'closingStation' => 'ILO', 'aircraft' => '7295', 'ata' => '25-20'],
        ];
    }
}
