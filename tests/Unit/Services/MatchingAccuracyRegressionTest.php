<?php

namespace Tests\Unit\Services;

use App\Services\MatchingService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MatchingAccuracyRegressionTest extends TestCase
{
    #[DataProvider('pairCases')]
    public function test_classifies_verified_pairs_without_changing_matching_rules(array $sequenceChanges, array $elbChanges, string $expectedStatus): void
    {
        $sequence = array_merge($this->sequence(), $sequenceChanges);
        $elb = array_merge($this->elb(), $elbChanges);

        $match = (new MatchingService)->matchRecords([$sequence, $elb])[0];

        $this->assertSame('7000101', $match['sequence']);
        $this->assertSame($expectedStatus, $match['status']);
        if ($expectedStatus !== 'Unmatched') {
            $this->assertSame('100000101', $match['elb']);
        }
    }

    public static function pairCases(): array
    {
        return [
            'exact Sequence reference and same date' => [[], [], 'Confirmed'],
            'one-day date difference does not block a direct reference' => [[], ['date' => '2026-08-13'], 'Confirmed'],
            'date outside search window does not block a direct reference' => [[], ['date' => '2027-09-16'], 'Confirmed'],
            'different closing sign does not block a direct reference' => [[], ['closingSign' => 'TECH-99'], 'Confirmed'],
            'different closing station does not block a direct reference' => [[], ['closingStation' => 'CEB'], 'Confirmed'],
            'typographical description error' => [[], ['description' => '7000101 REPLCAE HYDRAULIC PUMP P/N 65-1234'], 'Confirmed'],
            'shared technical reference' => [
                ['description' => 'INSPECT ACTUATOR P/N 65-1234 S/N ZX-88'],
                ['description' => '7000101 INSPECT ACTUATOR PN 65-1234 SN ZX-88'],
                'Confirmed',
            ],
            'unrelated technical reference' => [
                [],
                ['description' => 'INSTALL CABIN LIGHT P/N 99-9999'],
                'Unmatched',
            ],
        ];
    }

    public function test_conflicting_direct_references_are_not_false_positive_confirmations(): void
    {
        $records = [
            $this->sequence(),
            array_merge($this->sequence(), ['identifier' => '7000102', 'woNumber' => '7000102']),
            array_merge($this->elb(), ['description' => 'REFER 7000101 AND 7000102 REPLACE HYDRAULIC PUMP']),
        ];

        $matches = (new MatchingService)->matchRecords($records);

        $this->assertCount(0, array_filter($matches, fn (array $match): bool => $match['status'] === 'Confirmed'));
        $this->assertContains('Needs Review', array_column($matches, 'status'));
        $this->assertSame(['Needs Review'], array_values(array_unique(array_column($matches, 'classification'))));
        $this->assertLessThan(80, max(array_column($matches, 'finalMatchScore')));
    }

    public function test_multiple_competing_candidates_remain_uncertain(): void
    {
        $records = [
            $this->sequence(),
            array_merge($this->elb(), ['identifier' => '100000101', 'woNumber' => '100000101', 'description' => 'REPLACE HYDRAULIC PUMP P/N 65-1234']),
            array_merge($this->elb(), ['identifier' => '100000102', 'woNumber' => '100000102', 'description' => 'REPLACE HYDRAULIC PUMP P/N 65-1234']),
        ];

        $match = (new MatchingService)->matchRecords($records)[0];

        $this->assertSame('Needs Review', $match['status']);
        $this->assertSame('Needs Review', $match['classification']);
        $this->assertLessThan(80, $match['finalMatchScore']);
        $this->assertContains('Multiple candidates satisfy mandatory fields', $match['evidence']['mandatoryFailures']);
    }

    public function test_direct_reference_in_header_overrides_date_and_sign_differences(): void
    {
        $result = (new MatchingService)->matchRecordsDetailed([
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
                'header' => '4726170 WINDOW SHADE LOCARED AT 2D IS MISSING',
                'text' => 'Sequence reference 4726170.',
                'issueDate' => '2026-11-21',
                'issueStation' => 'CEB',
                'closingDate' => '2026-11-22',
                'closingStation' => 'MNL',
                'closingSign' => 'A+TRN',
            ],
        ]);
        $match = $result['matches'][0];

        $this->assertSame('Confirmed', $match['status']);
        $this->assertTrue($match['evidence']['directReference']);
        $this->assertContains('header', $match['evidence']['directReferenceFields']);
        $this->assertSame(20, $match['evidence']['issueDateDifferenceDays']);
        $this->assertSame(20, $match['evidence']['closingDateDifferenceDays']);
        $this->assertSame('differs', $match['evidence']['issueStation']);
        $this->assertSame('differs', $match['evidence']['closingStation']);
        $this->assertSame('differs', $match['evidence']['closingSign']);
    }

    public function test_direct_reference_in_text_is_discovered_without_dates(): void
    {
        $match = (new MatchingService)->matchRecords([
            [
                'identifier' => '4726170',
                'type' => 'Sequence',
                'aircraft' => 'RP-C123',
                'header' => 'WINDOW SHADE LOCATED AT 2D',
                'text' => 'IS MISSING',
            ],
            [
                'identifier' => '103030092',
                'type' => 'ELB WO',
                'aircraft' => 'RP-C123',
                'header' => 'REPLACE WINDOW SHADE',
                'text' => '4726170 WINDOW SHADE LOCATED AT 2D IS MISSING',
            ],
        ])[0];

        $this->assertSame('Confirmed', $match['status']);
        $this->assertTrue($match['evidence']['directReference']);
        $this->assertContains('text', $match['evidence']['directReferenceFields']);
        $this->assertNull($match['evidence']['issueDateDifferenceDays']);
        $this->assertNull($match['evidence']['closingDateDifferenceDays']);
    }

    public function test_aircraft_conflict_blocks_direct_reference_auto_confirmation(): void
    {
        $match = (new MatchingService)->matchRecords([
            $this->sequence(),
            array_merge($this->elb(), ['aircraftRegistration' => 'RP-C999']),
        ])[0];

        $this->assertSame('Needs Review', $match['status']);
        $this->assertSame('Needs Review', $match['classification']);
        $this->assertSame(99.0, $match['rawSimilarityScore']);
        $this->assertSame(79.99, $match['finalMatchScore']);
        $this->assertContains('Aircraft registration conflict', $match['evidence']['mandatoryFailures']);
        $this->assertContains('Aircraft registration conflict', $match['evidence']['conflictWarnings']);
    }

    public function test_conflicting_technical_references_block_direct_reference_auto_confirmation(): void
    {
        $match = (new MatchingService)->matchRecords([
            array_merge($this->sequence(), ['description' => 'REPLACE PUMP P/N 65-1234']),
            array_merge($this->elb(), ['description' => '7000101 REPLACE PUMP P/N 99-9999']),
        ])[0];

        $this->assertSame('Needs Review', $match['status']);
        $this->assertSame('Needs Review', $match['classification']);
        $this->assertLessThan(80, $match['finalMatchScore']);
        $this->assertContains('Conflicting technical references', $match['evidence']['mandatoryFailures']);
    }

    public function test_historical_sequence_numbers_are_not_treated_as_direct_references(): void
    {
        $elb = array_merge($this->elb(), [
            'description' => 'MEL 7000101: INSTALL CABIN LIGHT ASSEMBLY',
            'header' => 'MEL 7000101',
            'text' => 'INSTALL CABIN LIGHT ASSEMBLY',
        ]);
        $match = (new MatchingService)->matchRecords([$this->sequence(), $elb])[0];

        $this->assertFalse($match['evidence']['directReference']);
        $this->assertNotSame('Confirmed', $match['status']);
    }

    public function test_identical_descriptions_without_independent_evidence_need_review(): void
    {
        $sequence = array_merge($this->sequence(), [
            'description' => 'INSPECT CABIN DOOR',
            'closingSign' => '',
            'closingStation' => '',
            'aircraft' => '',
            'date' => '',
        ]);
        $elb = array_merge($this->elb(), [
            'description' => 'INSPECT CABIN DOOR',
            'closingSign' => '',
            'closingStation' => '',
            'aircraft' => '',
            'date' => '',
        ]);
        $match = (new MatchingService)->matchRecords([$sequence, $elb])[0];

        $this->assertSame('Needs Review', $match['status']);
        $this->assertContains('Description similarity alone is insufficient', $match['evidence']['mandatoryFailures']);
    }

    private function sequence(): array
    {
        return [
            'identifier' => '7000101',
            'woNumber' => '7000101',
            'type' => 'Sequence',
            'date' => '2026-08-12',
            'description' => 'REPLACE HYDRAULIC PUMP P/N 65-1234',
            'closingSign' => 'TECH-1',
            'closingStation' => 'MNL',
            'aircraft' => 'RP-C123',
            'ata' => '29-10',
        ];
    }

    private function elb(): array
    {
        return [
            'identifier' => '100000101',
            'woNumber' => '100000101',
            'type' => 'ELB WO',
            'date' => '2026-08-12',
            'description' => '7000101 REPLACE HYDRAULIC PUMP P/N 65-1234',
            'closingSign' => 'TECH-1',
            'closingStation' => 'MNL',
            'aircraft' => 'RP-C123',
            'ata' => '29-10',
        ];
    }
}
