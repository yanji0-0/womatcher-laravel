<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MatchingPerformanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_large_synthetic_payload_returns_matches_with_bounded_candidate_work(): void
    {
        $this->actingAs(User::factory()->create());
        $records = [];

        for ($index = 0; $index < 220; $index++) {
            $sequence = str_pad((string) (7100000 + $index), 7, '0', STR_PAD_LEFT);
            $date = '2026-08-'.str_pad((string) (($index % 20) + 1), 2, '0', STR_PAD_LEFT);
            $records[] = [
                'identifier' => $sequence,
                'type' => 'Sequence',
                'date' => $date,
                'description' => "MULTILINE INSPECTION HYDRAULIC PANEL UNIT {$index}",
                'closingSign' => $index % 3 ? 'TECH-9' : '',
                'closingStation' => $index % 4 ? 'MNL' : '',
                'aircraft' => 'RP-C900',
                'ata' => '29-10',
            ];
            $records[] = [
                'identifier' => (string) (101000000 + $index),
                'type' => 'ELB WO',
                'date' => $date,
                'description' => "MULTILINE INSPECTION HYDRAULIC PANNEL UNIT {$index} SEQ {$sequence}",
                'closingSign' => $index % 3 ? 'TECH-9' : '',
                'closingStation' => $index % 4 ? 'MNL' : '',
                'aircraft' => 'RP-C900',
                'ata' => '29-10',
            ];
            $records[] = [
                'identifier' => (string) (102000000 + $index),
                'type' => 'ELB WO',
                'date' => $date,
                'description' => "DUPLICATE GENERAL INSPECTION ITEM {$index}",
                'closingSign' => '',
                'closingStation' => '',
                'aircraft' => 'RP-C901',
                'ata' => '',
            ];
        }

        $response = $this->postJson('/api/match', ['records' => $records]);

        $response
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('performance.possiblePairs', 220 * 440);

        $performance = $response->json('performance');

        $this->assertLessThan($performance['possiblePairs'], $performance['candidatePairs']);
        $this->assertLessThanOrEqual(220 * 12, $performance['fuzzyComparisons']);
        $this->assertGreaterThan(0, $performance['peakMemoryBytes']);
    }
}
