<?php

namespace App\Services;

class MatchClassificationService
{
    public const SCORE_THRESHOLD = 80.0;

    /**
     * @return array{rawSimilarityScore: ?float, finalMatchScore: ?float, classification: string, scoreThreshold: float}
     */
    public function classify(
        ?float $rawSimilarityScore,
        bool $hasCandidate,
        bool $hasBlockingConflict,
        bool $isManuallyConfirmed = false
    ): array {
        $threshold = self::SCORE_THRESHOLD;
        $rawSimilarityScore = $rawSimilarityScore === null
            ? null
            : max(0.0, min(100.0, $rawSimilarityScore));

        $finalMatchScore = $hasCandidate ? $rawSimilarityScore : null;
        if ($finalMatchScore !== null && $hasBlockingConflict) {
            // Blocking conflicts must keep the final score below the automatic-match threshold.
            $finalMatchScore = min($finalMatchScore, $threshold - 0.01);
        }

        $isAutomaticMatch = $hasCandidate
            && ! $hasBlockingConflict
            && $finalMatchScore !== null
            && $finalMatchScore >= $threshold;

        $isValidManualConfirmation = $isManuallyConfirmed && $hasCandidate;

        return [
            'rawSimilarityScore' => $rawSimilarityScore,
            'finalMatchScore' => $finalMatchScore,
            'classification' => ($isValidManualConfirmation || $isAutomaticMatch)
                ? 'Matched'
                : 'Needs Review',
            'scoreThreshold' => $threshold,
        ];
    }
}
