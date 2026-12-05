<?php

namespace Tests\Unit\Services;

use App\Services\MatchingService;
use App\Services\WorkOrderReferenceService;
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
            'date mismatch does not block a direct reference' => [[], ['date' => '2026-10-29'], 'Confirmed'],
            'closing sign mismatch does not block a direct reference' => [[], ['closingSign' => 'A+02571'], 'Confirmed'],
            'closing station mismatch does not block a direct reference' => [[], ['closingStation' => 'MNL'], 'Confirmed'],
            'unrelated description with no Sequence reference' => [[], ['description' => 'UNRELATED ENGINE OIL FILTER REPLACEMENT'], 'Unmatched'],
            'minor spelling mistake' => [[], [], 'Confirmed'],
            'missing closing sign does not block a direct reference' => [[], ['closingSign' => ''], 'Confirmed'],
            'missing closing station does not block a direct reference' => [[], ['closingStation' => ''], 'Confirmed'],
            'direct reference with conflicting date' => [[], ['date' => '2026-10-29'], 'Confirmed'],
            'direct reference with conflicting sign' => [[], ['closingSign' => 'A+02571'], 'Confirmed'],
        ];
    }

    #[DataProvider('mismatchEvidenceCases')]
    public function test_reports_metadata_differences_without_treating_them_as_blockers(array $elbChanges, string $expectedField): void
    {
        $match = $this->strictPair([], $elbChanges);

        $this->assertSame('Confirmed', $match['status']);
        $this->assertSame('differs', $match['evidence'][$expectedField]);
    }

    public static function mismatchEvidenceCases(): array
    {
        return [
            'issue date mismatch' => [['date' => '2026-10-29'], 'issueDate'],
            'closing sign mismatch' => [['closingSign' => 'A+02571'], 'closingSign'],
            'closing station mismatch' => [['closingStation' => 'MNL'], 'closingStation'],
        ];
    }

    public function test_reports_independent_metadata_differences_for_reported_example(): void
    {
        $match = $this->strictPair([], ['date' => '2026-10-29', 'closingSign' => 'A+02571']);

        $this->assertSame('Confirmed', $match['status']);
        $this->assertSame('differs', $match['evidence']['issueDate']);
        $this->assertSame('differs', $match['evidence']['closingSign']);
    }

    public function test_normalizes_reference_format_without_discarding_user_sign_spaces_or_punctuation(): void
    {
        $caseAndOuterWhitespaceMatch = $this->strictPair(
            ['closingSign' => 'QX CREW', 'closingStation' => 'Z Z Z'],
            ['closingSign' => ' qx crew ', 'closingStation' => 'ZZZ']
        );
        $internalSpaceDiffers = $this->strictPair(
            ['closingSign' => 'QX CREW'],
            ['closingSign' => 'QXCREW']
        );
        $punctuationDiffers = $this->strictPair(
            ['closingSign' => 'OPS.01'],
            ['closingSign' => 'OPS01']
        );

        $this->assertSame('matches', $caseAndOuterWhitespaceMatch['evidence']['closingSign']);
        $this->assertSame('matches', $caseAndOuterWhitespaceMatch['evidence']['closingStation']);
        $this->assertSame('differs', $internalSpaceDiffers['evidence']['closingSign']);
        $this->assertSame('differs', $punctuationDiffers['evidence']['closingSign']);
    }

    public function test_does_not_auto_confirm_when_recognized_station_and_sign_are_the_only_shared_evidence(): void
    {
        $references = new WorkOrderReferenceService(dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'Fixtures'.DIRECTORY_SEPARATOR.'reference-data.json');
        $matches = (new MatchingService($references))->matchRecords([
            [
                'identifier' => '7012345',
                'type' => 'Sequence',
                'description' => 'REPLACE DISPLAY MODULE',
                'closingSign' => 'SYN+00007',
                'closingStation' => 'ZZZ',
            ],
            [
                'identifier' => '101234567',
                'type' => 'ELB WO',
                'description' => 'INSPECT OXYGEN MASK',
                'closingSign' => 'syn+00007',
                'closingStation' => 'z z z',
            ],
        ]);

        $this->assertSame('Unmatched', $matches[0]['status']);
        $this->assertSame('RECOGNIZED', $matches[0]['evidence']['sequenceClosingSignReferenceStatus']);
        $this->assertSame('RECOGNIZED', $matches[0]['evidence']['elbClosingStationReferenceStatus']);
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

    public function test_keeps_indistinguishable_sequence_candidates_in_review_instead_of_double_assignment(): void
    {
        $records = [
            ['identifier' => '7000001', 'type' => 'Sequence', 'date' => '2026-08-12', 'description' => 'CHECK LANDING LIGHT', 'closingSign' => 'TECH-1', 'closingStation' => 'MNL'],
            ['identifier' => '7000002', 'type' => 'Sequence', 'date' => '2026-08-12', 'description' => 'CHECK LANDING LIGHT', 'closingSign' => 'TECH-1', 'closingStation' => 'MNL'],
            ['identifier' => '100000010', 'type' => 'ELB WO', 'date' => '2026-08-12', 'description' => 'CHECK LANDING LIGHT', 'closingSign' => 'TECH-1', 'closingStation' => 'MNL'],
        ];

        $matches = (new MatchingService)->matchRecords($records);
        $confirmed = array_filter($matches, fn (array $match): bool => $match['status'] === 'Confirmed');

        $this->assertCount(0, $confirmed);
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

    public function test_confirms_similar_descriptions_with_long_shared_prefixes_and_suffixes(): void
    {
        $prefix = str_repeat('INSPECT HYDRAULIC PANEL ', 10);
        $suffix = str_repeat('CHECK FASTENERS ', 20);
        $records = [
            [
                'identifier' => '7000991',
                'type' => 'Sequence',
                'date' => '2026-08-12',
                'description' => $prefix.'REMOVE PANEL'.$suffix,
                'closingSign' => 'TECH-1',
                'closingStation' => 'MNL',
                'aircraft' => 'RP-C123',
            ],
            [
                'identifier' => '100000991',
                'type' => 'ELB WO',
                'date' => '2026-08-12',
                'description' => $prefix.'REMOVE PANNEL'.$suffix,
                'closingSign' => 'TECH-1',
                'closingStation' => 'MNL',
                'aircraft' => 'RP-C123',
            ],
        ];

        $match = (new MatchingService)->matchRecords($records)[0];

        $this->assertSame('Confirmed', $match['status']);
        $this->assertSame('100000991', $match['elb']);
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
