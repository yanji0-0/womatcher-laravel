<?php

namespace Tests\Unit\Services;

use App\Services\MatchingService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MatchingServiceTest extends TestCase
{
    #[DataProvider('mandatoryFieldCases')]
    public function test_returns_expected_status_for_mandatory_field_conditions(array $sequenceChanges, array $elbChanges, string $expectedStatus): void
    {
        $match = $this->strictPair($sequenceChanges, $elbChanges);

        $this->assertSame($expectedStatus, $match['status']);
    }

    public static function mandatoryFieldCases(): array
    {
        return [
            'all mandatory fields match' => [[], [], 'Confirmed'],
            'date mismatch' => [[], ['date' => '2026-10-29'], 'Needs Review'],
            'closing sign mismatch' => [[], ['closingSign' => 'A+02571'], 'Needs Review'],
            'closing station mismatch' => [[], ['closingStation' => 'MNL'], 'Needs Review'],
            'description mismatch' => [[], ['description' => 'UNRELATED ENGINE OIL FILTER REPLACEMENT'], 'Unmatched'],
            'minor spelling mistake' => [[], [], 'Confirmed'],
            'missing closing sign' => [[], ['closingSign' => ''], 'Needs Review'],
            'missing closing station' => [[], ['closingStation' => ''], 'Needs Review'],
            'direct reference conflicting date' => [[], ['date' => '2026-10-29'], 'Needs Review'],
            'direct reference conflicting sign' => [[], ['closingSign' => 'A+02571'], 'Needs Review'],
        ];
    }

    #[DataProvider('mismatchEvidenceCases')]
    public function test_reports_mandatory_mismatch_evidence(array $elbChanges, string $expectedFailure): void
    {
        $match = $this->strictPair([], $elbChanges);

        $this->assertContains($expectedFailure, $match['evidence']['mandatoryFailures']);
    }

    public static function mismatchEvidenceCases(): array
    {
        return [
            'date mismatch' => [['date' => '2026-10-29'], 'Date mismatch'],
            'closing sign mismatch' => [['closingSign' => 'A+02571'], 'Closing sign mismatch'],
            'closing station mismatch' => [['closingStation' => 'MNL'], 'Closing station mismatch'],
        ];
    }

    public function test_reports_all_blocking_reasons_for_reported_example(): void
    {
        $match = $this->strictPair([], ['date' => '2026-10-29', 'closingSign' => 'A+02571']);

        $this->assertSame('Needs Review', $match['status']);
        $this->assertContains('Date mismatch', $match['evidence']['mandatoryFailures']);
        $this->assertContains('Closing sign mismatch', $match['evidence']['mandatoryFailures']);
    }

    public function test_blocks_automatic_selection_when_multiple_candidates_are_valid(): void
    {
        $records = [
            ['identifier' => '7000001', 'type' => 'Sequence', 'date' => '2026-08-12', 'description' => 'CHECK LEFT LANDING LIGHT', 'closingSign' => 'TECH-1', 'closingStation' => 'MNL'],
            ['identifier' => '100000010', 'type' => 'ELB WO', 'date' => '2026-08-12', 'description' => 'CHECK LEFT LANDING LIGHT', 'closingSign' => 'TECH-1', 'closingStation' => 'MNL'],
            ['identifier' => '100000011', 'type' => 'ELB WO', 'date' => '2026-08-12', 'description' => 'CHECK LEFT LANDING LIGHT', 'closingSign' => 'TECH-1', 'closingStation' => 'MNL'],
        ];

        $matches = (new MatchingService)->matchRecords($records);

        $this->assertSame('Needs Review', $matches[0]['status']);
    }

    public function test_does_not_assign_an_elb_work_order_twice(): void
    {
        $records = [
            ['identifier' => '7000001', 'type' => 'Sequence', 'date' => '2026-08-12', 'description' => 'CHECK LANDING LIGHT', 'closingSign' => 'TECH-1', 'closingStation' => 'MNL'],
            ['identifier' => '7000002', 'type' => 'Sequence', 'date' => '2026-08-12', 'description' => 'CHECK LANDING LIGHT', 'closingSign' => 'TECH-1', 'closingStation' => 'MNL'],
            ['identifier' => '100000010', 'type' => 'ELB WO', 'date' => '2026-08-12', 'description' => 'CHECK LANDING LIGHT', 'closingSign' => 'TECH-1', 'closingStation' => 'MNL'],
        ];

        $matches = (new MatchingService)->matchRecords($records);
        $confirmed = array_filter($matches, fn (array $match): bool => $match['status'] === 'Confirmed');

        $this->assertCount(1, $confirmed);
    }

    public function test_does_not_confirm_conflicting_direct_references(): void
    {
        $records = [
            ['identifier' => '7000001', 'type' => 'Sequence', 'date' => '2026-08-12', 'description' => 'CHECK LIGHTS', 'closingSign' => 'TECH-1', 'closingStation' => 'MNL'],
            ['identifier' => '7000002', 'type' => 'Sequence', 'date' => '2026-08-12', 'description' => 'CHECK LIGHTS', 'closingSign' => 'TECH-1', 'closingStation' => 'MNL'],
            ['identifier' => '100000010', 'type' => 'ELB WO', 'date' => '2026-08-12', 'description' => 'REFER 7000001 AND 7000002 CHECK LIGHTS', 'closingSign' => 'TECH-1', 'closingStation' => 'MNL'],
        ];

        $matches = (new MatchingService)->matchRecords($records);
        $confirmed = array_filter($matches, fn (array $match): bool => $match['status'] === 'Confirmed');

        $this->assertCount(0, $confirmed);
    }

    public function test_uses_mandatory_metadata_to_resolve_identical_descriptions(): void
    {
        $records = [
            ['identifier' => '7000003', 'type' => 'Sequence', 'date' => '2026-08-12', 'description' => 'INSPECT CABIN DOOR', 'closingSign' => 'TECH-2', 'closingStation' => 'CEB'],
            ['identifier' => '100000012', 'type' => 'ELB WO', 'date' => '2026-08-12', 'description' => 'INSPECT CABIN DOOR', 'closingSign' => 'TECH-9', 'closingStation' => 'CEB'],
            ['identifier' => '100000013', 'type' => 'ELB WO', 'date' => '2026-08-12', 'description' => 'INSPECT CABIN DOOR', 'closingSign' => 'TECH-2', 'closingStation' => 'CEB'],
        ];

        $matches = (new MatchingService)->matchRecords($records);

        $this->assertSame('100000013', $matches[0]['elb']);
    }

    public function test_bounds_fuzzy_comparisons_for_large_datasets(): void
    {
        $records = [];
        for ($index = 0; $index < 220; $index++) {
            $sequence = str_pad((string) (7100000 + $index), 7, '0', STR_PAD_LEFT);
            $date = '2026-08-'.str_pad((string) (($index % 20) + 1), 2, '0', STR_PAD_LEFT);
            $records[] = ['identifier' => $sequence, 'type' => 'Sequence', 'date' => $date, 'description' => "MULTILINE INSPECTION\nHYDRAULIC PANEL UNIT {$index}", 'closingSign' => $index % 3 ? 'TECH-9' : '', 'closingStation' => $index % 4 ? 'MNL' : '', 'aircraft' => 'RP-C900', 'ata' => '29-10'];
            $records[] = ['identifier' => (string) (101000000 + $index), 'type' => 'ELB WO', 'date' => $date, 'description' => "MULTILINE INSPECTION HYDRAULIC PANNEL UNIT {$index} SEQ {$sequence}", 'closingSign' => $index % 3 ? 'TECH-9' : '', 'closingStation' => $index % 4 ? 'MNL' : '', 'aircraft' => 'RP-C900', 'ata' => '29-10'];
            $records[] = ['identifier' => (string) (102000000 + $index), 'type' => 'ELB WO', 'date' => $date, 'description' => "DUPLICATE GENERAL INSPECTION ITEM {$index}", 'closingSign' => '', 'closingStation' => '', 'aircraft' => 'RP-C901', 'ata' => ''];
        }

        $result = (new MatchingService)->matchRecordsDetailed($records);

        $this->assertSame(220 * 440, $result['performance']['possiblePairs']);
        $this->assertLessThanOrEqual(220 * 12, $result['performance']['fuzzyComparisons']);
        $this->assertGreaterThanOrEqual(220, count($result['matches']));
    }

    private function strictPair(array $sequenceChanges = [], array $elbChanges = []): array
    {
        $sequence = array_merge(['identifier' => '4726170', 'type' => 'Sequence', 'date' => '2026-11-01', 'description' => 'WINDOW SHADE LOCATED AT 2D IS MISSING', 'closingSign' => 'PILOT', 'closingStation' => 'ILO', 'aircraft' => '7295', 'ata' => '25-20'], $sequenceChanges);
        $elb = array_merge(['identifier' => '103030092', 'type' => 'ELB WO', 'date' => '2026-11-01', 'description' => '4726170 WINDOW SHADE LOCARED AT 2D IS MISSING', 'closingSign' => 'PILOT', 'closingStation' => 'ILO', 'aircraft' => '7295', 'ata' => '25-20'], $elbChanges);

        return (new MatchingService)->matchRecords([$sequence, $elb])[0];
    }
}
