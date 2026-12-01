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
            'one-day date difference' => [[], ['date' => '2026-08-13'], 'Needs Review'],
            'three-week date difference' => [[], ['date' => '2026-09-02'], 'Needs Review'],
            'different closing sign' => [[], ['closingSign' => 'TECH-99'], 'Needs Review'],
            'different closing station' => [[], ['closingStation' => 'CEB'], 'Needs Review'],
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
        $this->assertContains('Multiple candidates satisfy mandatory fields', $match['evidence']['mandatoryFailures']);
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
