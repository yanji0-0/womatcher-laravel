<?php

namespace Tests\Unit\Services;

use App\Services\MatchClassificationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MatchClassificationServiceTest extends TestCase
{
    #[DataProvider('scoreBoundaryCases')]
    public function test_classifies_candidate_at_actual_score_threshold(?float $rawScore, string $expectedClassification): void
    {
        $decision = (new MatchClassificationService)->classify($rawScore, true, false);

        $this->assertSame($expectedClassification, $decision['classification']);
        $this->assertSame($rawScore, $decision['finalMatchScore']);
    }

    public static function scoreBoundaryCases(): array
    {
        return [
            '100 percent' => [100.0, 'Matched'],
            '99 percent' => [99.0, 'Matched'],
            '90 percent' => [90.0, 'Matched'],
            '80.1 percent' => [80.1, 'Matched'],
            'exactly 80 percent' => [80.0, 'Matched'],
            '79.99 percent' => [79.99, 'Needs Review'],
            '79.9 percent' => [79.9, 'Needs Review'],
            '79 percent' => [79.0, 'Needs Review'],
            '76.1 percent' => [76.1, 'Needs Review'],
            'zero percent' => [0.0, 'Needs Review'],
            'missing score' => [null, 'Needs Review'],
        ];
    }

    public function test_caps_scores_with_blocking_conflicts_below_the_fixed_threshold(): void
    {
        $decision = (new MatchClassificationService)->classify(99.0, true, true);

        $this->assertSame(99.0, $decision['rawSimilarityScore']);
        $this->assertSame(79.99, $decision['finalMatchScore']);
        $this->assertSame('Needs Review', $decision['classification']);
    }

    public function test_missing_elb_candidate_has_no_final_score_and_needs_review(): void
    {
        $decision = (new MatchClassificationService)->classify(99.0, false, false);

        $this->assertSame(99.0, $decision['rawSimilarityScore']);
        $this->assertNull($decision['finalMatchScore']);
        $this->assertSame('Needs Review', $decision['classification']);
    }

    public function test_valid_scores_are_bounded_to_zero_through_one_hundred(): void
    {
        $decision = (new MatchClassificationService)->classify(101.0, true, false);

        $this->assertSame(100.0, $decision['rawSimilarityScore']);
        $this->assertSame(100.0, $decision['finalMatchScore']);
        $this->assertSame('Matched', $decision['classification']);
    }

    #[DataProvider('manualConfirmationCases')]
    public function test_manual_confirmation_classifies_valid_candidate_as_matched_and_preserves_scores(
        float $rawScore,
        bool $hasBlockingConflict,
        float $expectedFinalScore
    ): void {
        $decision = (new MatchClassificationService)->classify($rawScore, true, $hasBlockingConflict, true);

        $this->assertSame('Matched', $decision['classification']);
        $this->assertSame($rawScore, $decision['rawSimilarityScore']);
        $this->assertSame($expectedFinalScore, $decision['finalMatchScore']);
    }

    public static function manualConfirmationCases(): array
    {
        return [
            '79.99 percent without conflict' => [79.99, false, 79.99],
            '65 percent without conflict' => [65.0, false, 65.0],
            '45 percent without conflict' => [45.0, false, 45.0],
            '99 percent with blocking conflict' => [99.0, true, 79.99],
        ];
    }

    public function test_manual_confirmation_without_elb_candidate_remains_needs_review(): void
    {
        $decision = (new MatchClassificationService)->classify(75.0, false, false, true);

        $this->assertSame('Needs Review', $decision['classification']);
        $this->assertNull($decision['finalMatchScore']);
    }
}
