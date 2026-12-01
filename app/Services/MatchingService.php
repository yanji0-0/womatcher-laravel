<?php

namespace App\Services;

class MatchingService
{
    /** @param array<int, array<string, mixed>> $records */
    public function matchRecords(array $records): array
    {
        return $this->matchRecordsDetailed($records)['matches'];
    }

    /** @param array<int, array<string, mixed>> $records */
    public function matchRecordsDetailed(array $records): array
    {
        $started = hrtime(true);
        $records = $this->prepareMatchingRecords($records);
        $preparedAt = hrtime(true);
        $sequences = array_values(array_filter($records, fn (array $record): bool => $record['type'] === 'Sequence'));
        $elbs = array_values(array_filter($records, fn (array $record): bool => $record['type'] === 'ELB WO'));
        $elbByIndex = [];
        $sequenceIds = [];
        foreach ($sequences as $sequence) {
            $sequenceIds[$sequence['identifier']] = true;
        }
        $indexes = ['date' => [], 'aircraft' => [], 'ata' => [], 'closingSign' => [], 'closingStation' => [], 'token' => []];
        $directBySequence = [];
        $directReferenceConflict = [];
        foreach ($elbs as $elb) {
            $index = $elb['_index'];
            $elbByIndex[$index] = $elb;
            foreach (['date', 'aircraft', 'ata', 'closingSign', 'closingStation'] as $field) {
                $value = strtoupper(trim((string) $elb[$field]));
                if ($value !== '') {
                    $indexes[$field][$value][] = $index;
                }
            }
            foreach ($elb['_tokens'] as $token => $_) {
                $indexes['token'][$token][] = $index;
            }
            $validReferences = array_values(array_filter($elb['_references'], fn (string $reference): bool => isset($sequenceIds[$reference])));
            foreach ($validReferences as $reference) {
                $directBySequence[$reference][] = $index;
            }
            if (count($validReferences) > 1) {
                $directReferenceConflict[$index] = true;
            }
        }
        $indexedAt = hrtime(true);
        $usedElbs = [];
        $matches = [];
        $candidatePairs = 0;
        $shortlistedPairs = 0;
        $fuzzyComparisons = 0;
        $maxCandidates = 60;
        $maxFuzzy = 12;
        $descriptionThreshold = $this->descriptionSimilarityThreshold();

        foreach ($sequences as $sequence) {
            $directIndexes = $directBySequence[$sequence['identifier']] ?? [];
            $poolScores = [];
            foreach ($directIndexes as $index) {
                $poolScores[$index] = 1000.0;
            }
            foreach (['date' => 24.0, 'aircraft' => 10.0, 'ata' => 8.0, 'closingSign' => 7.0, 'closingStation' => 6.0] as $field => $weight) {
                $value = strtoupper(trim((string) $sequence[$field]));
                if ($value !== '') {
                    $this->addCandidateIndexes($poolScores, $indexes[$field][$value] ?? [], $weight, $usedElbs);
                }
            }
            if ($sequence['_dateTimestamp'] !== null) {
                foreach ([-2, -1, 1, 2] as $offset) {
                    $nearDate = gmdate('Y-m-d', $sequence['_dateTimestamp'] + $offset * 86400);
                    $this->addCandidateIndexes($poolScores, $indexes['date'][$nearDate] ?? [], 5.0 - abs($offset), $usedElbs);
                }
            }
            foreach ($sequence['_tokens'] as $token => $_) {
                $posting = $indexes['token'][$token] ?? [];
                if (count($posting) > max(80, (int) ceil(count($elbs) * 0.18))) {
                    continue;
                }
                $this->addCandidateIndexes($poolScores, $posting, 4.0, $usedElbs);
            }
            $strictIndexes = null;
            foreach (['date', 'closingSign', 'closingStation'] as $field) {
                $value = strtoupper(trim((string) $sequence[$field]));
                if ($value === '') {
                    $strictIndexes = [];
                    break;
                }
                $fieldIndexes = $indexes[$field][$value] ?? [];
                $strictIndexes = $strictIndexes === null ? $fieldIndexes : array_values(array_intersect($strictIndexes, $fieldIndexes));
            }
            $strictIndexes ??= [];
            foreach ($strictIndexes as $index) {
                $poolScores[$index] = ($poolScores[$index] ?? 0.0) + 500.0;
            }
            $strictPoolExceedsFuzzyLimit = count($strictIndexes) > $maxFuzzy;
            $candidatePairs += count($poolScores);
            foreach ($poolScores as $index => &$preScore) {
                $preScore += $this->tokenDice($sequence['_tokens'], $elbByIndex[$index]['_tokens']) * 0.55;
            }
            unset($preScore);
            arsort($poolScores, SORT_NUMERIC);
            $poolScores = array_slice($poolScores, 0, $maxCandidates, true);
            $shortlistedPairs += count($poolScores);
            $fuzzyIndexes = array_slice(array_keys($poolScores), 0, $maxFuzzy);
            $candidates = [];
            foreach ($fuzzyIndexes as $elbIndex) {
                $elb = $elbByIndex[$elbIndex];
                $textScore = $this->optimizedDescriptionSimilarity($sequence, $elb, $sequence['identifier']);
                $fuzzyComparisons++;
                $states = [];
                foreach (['date', 'closingSign', 'closingStation', 'aircraft', 'ata'] as $field) {
                    $states[$field] = $this->comparableEvidence($sequence, $elb, $field);
                }
                $descriptionState = $textScore >= $descriptionThreshold ? 'similar' : 'differs';
                $directReference = in_array($elbIndex, $directIndexes, true);
                $referenceConflict = isset($directReferenceConflict[$elbIndex]);
                $alreadyAssigned = isset($usedElbs[$elbIndex]);
                $mandatoryFailures = [];
                foreach (['date' => 'Date', 'closingStation' => 'Closing station', 'closingSign' => 'Closing sign'] as $field => $label) {
                    if ($states[$field] === 'unavailable') {
                        $mandatoryFailures[] = "{$label} missing";
                    } elseif ($states[$field] === 'differs') {
                        $mandatoryFailures[] = "{$label} mismatch";
                    }
                }
                if ($descriptionState !== 'similar') {
                    $mandatoryFailures[] = 'Description below similarity threshold';
                }
                if ($states['aircraft'] === 'differs') {
                    $mandatoryFailures[] = 'Aircraft mismatch';
                }
                if ($referenceConflict) {
                    $mandatoryFailures[] = 'Conflicting direct Sequence references';
                }
                if ($alreadyAssigned) {
                    $mandatoryFailures[] = 'ELB WO already assigned';
                }
                $mandatoryPass = $mandatoryFailures === [];
                $score = round(min(99.0, $textScore * 0.70
                    + ($states['date'] === 'matches' ? 10 : 0)
                    + ($states['closingStation'] === 'matches' ? 7 : 0)
                    + ($states['closingSign'] === 'matches' ? 7 : 0)
                    + ($directReference ? 5 : 0)), 1);
                $evidence = [
                    'date' => $states['date'], 'description' => $descriptionState,
                    'descriptionSimilarity' => $textScore, 'descriptionThreshold' => $descriptionThreshold,
                    'closingStation' => $states['closingStation'], 'closingSign' => $states['closingSign'],
                    'aircraft' => $states['aircraft'], 'ata' => $states['ata'],
                    'directReference' => $directReference, 'mandatoryFailures' => $mandatoryFailures,
                ];
                $candidates[] = compact('elb', 'elbIndex', 'score', 'textScore', 'states', 'mandatoryPass', 'directReference', 'alreadyAssigned', 'evidence');
            }
            usort($candidates, fn (array $left, array $right): int => $right['score'] <=> $left['score']);
            $passing = array_values(array_filter($candidates, fn (array $candidate): bool => $candidate['mandatoryPass']));
            $best = $passing[0] ?? $candidates[0] ?? null;
            if (count($passing) === 1 && ! $strictPoolExceedsFuzzyLimit) {
                $usedElbs[$best['elbIndex']] = true;
                $matches[] = $this->makeMatch('m-'.$sequence['identifier'], $sequence['identifier'], $best['elb']['identifier'], $best['score'], 'Confirmed', 'All mandatory fields match and the candidate is unique.', $best['evidence']);
            } elseif (count($passing) > 1 || $strictPoolExceedsFuzzyLimit) {
                $evidence = $best['evidence'] ?? [];
                $evidence['mandatoryFailures'][] = 'Multiple candidates satisfy mandatory fields';
                $matches[] = $this->makeMatch('m-'.$sequence['identifier'], $sequence['identifier'], $best['elb']['identifier'] ?? null, $best['score'] ?? 0, 'Needs Review', 'Multiple candidates satisfy all mandatory conditions; automatic selection is blocked.', $evidence);
            } elseif ($best !== null && ($best['directReference'] || $best['textScore'] >= $descriptionThreshold)) {
                $failures = $best['evidence']['mandatoryFailures'];
                $prefix = $best['directReference'] ? 'Direct Sequence reference detected, but automatic confirmation was blocked' : 'Description is similar, but automatic confirmation was blocked';
                $explanation = $prefix.' because '.strtolower(implode('; ', $failures)).'.';
                $matches[] = $this->makeMatch('m-'.$sequence['identifier'], $sequence['identifier'], $best['elb']['identifier'], $best['score'], 'Needs Review', $explanation, $best['evidence']);
            } else {
                $explanation = $best === null ? 'No plausible ELB WO candidate was found.' : 'No candidate satisfied the mandatory matching conditions.';
                $matches[] = $this->makeMatch('m-'.$sequence['identifier'], $sequence['identifier'], $best['elb']['identifier'] ?? null, $best['score'] ?? 0, 'Unmatched', $explanation, $best['evidence'] ?? []);
            }
        }
        $referencedElbIdentifiers = [];
        foreach ($matches as $match) {
            if ($match['elb'] !== null) {
                $referencedElbIdentifiers[$match['elb']] = true;
            }
        }
        foreach ($elbs as $elb) {
            if (! isset($usedElbs[$elb['_index']]) && ! isset($referencedElbIdentifiers[$elb['identifier']])) {
                $matches[] = $this->makeMatch('m-elb-'.$elb['identifier'], null, $elb['identifier'], 0, 'Unmatched', 'ELB WO has no confident Sequence candidate.');
            }
        }
        $blockedReasons = [];
        foreach ($matches as $match) {
            if ($match['status'] === 'Confirmed') {
                continue;
            }
            $failures = $match['evidence']['mandatoryFailures'] ?? ($match['sequence'] !== null ? ['No suitable candidate'] : []);
            foreach (array_unique($failures) as $failure) {
                $blockedReasons[$failure] = ($blockedReasons[$failure] ?? 0) + 1;
            }
        }
        arsort($blockedReasons, SORT_NUMERIC);
        $finished = hrtime(true);

        return ['matches' => $matches, 'performance' => [
            'totalMs' => round(($finished - $started) / 1e6, 1),
            'prepareMs' => round(($preparedAt - $started) / 1e6, 1),
            'indexMs' => round(($indexedAt - $preparedAt) / 1e6, 1),
            'matchingMs' => round(($finished - $indexedAt) / 1e6, 1),
            'possiblePairs' => count($sequences) * count($elbs),
            'candidatePairs' => $candidatePairs,
            'shortlistedPairs' => $shortlistedPairs,
            'fuzzyComparisons' => $fuzzyComparisons,
            'confirmedCount' => count(array_filter($matches, fn (array $match): bool => $match['status'] === 'Confirmed')),
            'reviewQueueCount' => count(array_filter($matches, fn (array $match): bool => $match['status'] !== 'Confirmed')),
            'blockedReasons' => $blockedReasons,
            'peakMemoryBytes' => memory_get_peak_usage(true),
        ]];
    }

    private function normalizeText(string $value): string
    {
        $value = strip_tags($value);
        $value = mb_strtolower($value, 'UTF-8');
        $value = preg_replace('/[^\p{L}\p{N}\s-]+/u', ' ', $value) ?? $value;

        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }

    private function descriptionTokens(string $normalized): array
    {
        preg_match_all('/[\p{L}\p{N}]+(?:[+#_.\/-][\p{L}\p{N}]+)*/u', $normalized, $matches);
        $stop = ['the' => true, 'and' => true, 'for' => true, 'with' => true, 'from' => true, 'this' => true, 'that' => true, 'will' => true, 'per' => true, 'ref' => true, 'refer' => true, 'work' => true, 'order' => true];
        $tokens = [];
        foreach ($matches[0] ?? [] as $token) {
            if (mb_strlen($token, 'UTF-8') < 2 || isset($stop[$token])) {
                continue;
            }
            $tokens[$token] = true;
        }

        return $tokens;
    }

    private function tokenDice(array $left, array $right): float
    {
        $total = count($left) + count($right);
        if ($total === 0) {
            return 0.0;
        }
        $common = 0;
        foreach (count($left) <= count($right) ? $left : $right as $token => $_) {
            if (isset((count($left) <= count($right) ? $right : $left)[$token])) {
                $common++;
            }
        }

        return 200.0 * $common / $total;
    }

    private function descriptionSimilarityThreshold(): float
    {
        $configured = getenv('WOM_DESCRIPTION_SIMILARITY_THRESHOLD');
        if ($configured !== false && is_numeric($configured)) {
            return max(60.0, min(100.0, (float) $configured));
        }

        return 78.0;
    }

    private function comparisonDescription(array $record, string $sequenceIdentifier): array
    {
        $text = preg_replace('/(?<!\d)'.preg_quote($sequenceIdentifier, '/').'(?!\d)/', ' ', $record['_normalizedDescription']) ?? $record['_normalizedDescription'];
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        return [$text, $this->descriptionTokens($text)];
    }

    private function optimizedDescriptionSimilarity(array $left, array $right, ?string $sequenceIdentifier = null): float
    {
        $sequenceIdentifier ??= $left['identifier'];
        [$leftText, $leftTokens] = $this->comparisonDescription($left, $sequenceIdentifier);
        [$rightText, $rightTokens] = $this->comparisonDescription($right, $sequenceIdentifier);
        if ($leftText === '' || $rightText === '') {
            return 0.0;
        }
        if ($leftText === $rightText) {
            return 100.0;
        }
        $tokenScore = $this->tokenDice($leftTokens, $rightTokens);
        $maxLength = max(strlen($leftText), strlen($rightText));
        if ($maxLength === 0) {
            return $tokenScore;
        }
        $leftBounded = substr($leftText, 0, 800);
        $rightBounded = substr($rightText, 0, 800);
        $editMax = max(strlen($leftBounded), strlen($rightBounded));
        $editScore = $editMax === 0 ? 0.0 : max(0.0, 100.0 * (1 - levenshtein($leftBounded, $rightBounded) / $editMax));

        return round($tokenScore * 0.58 + $editScore * 0.42, 1);
    }

    private function makeMatch(string $id, ?string $sequence, ?string $elb, float $score, string $status, string $explanation, array $evidence = []): array
    {
        return compact('id', 'sequence', 'elb', 'score', 'status', 'explanation', 'evidence');
    }

    private function comparableEvidence(array $left, array $right, string $field): string
    {
        $leftValue = trim((string) ($left[$field] ?? ''));
        $rightValue = trim((string) ($right[$field] ?? ''));
        if ($leftValue === '' || $rightValue === '') {
            return 'unavailable';
        }

        return strcasecmp($leftValue, $rightValue) === 0 ? 'matches' : 'differs';
    }

    private function normalizeRecordShape(array $record): array
    {
        $woNumber = (string) ($record['woNumber'] ?? $record['identifier'] ?? '');
        $aircraft = (string) ($record['aircraft'] ?? $record['ac'] ?? '');

        return array_merge([
            'woNumber' => $woNumber, 'identifier' => $woNumber, 'date' => '', 'description' => '',
            'closingSign' => '', 'closingStation' => '', 'aircraft' => $aircraft, 'ac' => $aircraft, 'ata' => '',
        ], $record, ['woNumber' => $woNumber, 'identifier' => $woNumber, 'aircraft' => $aircraft, 'ac' => $aircraft]);
    }

    private function prepareMatchingRecords(array $records): array
    {
        $records = array_map($this->normalizeRecordShape(...), $records);
        foreach ($records as $index => &$record) {
            $record['_index'] = $index;
            $record['_normalizedDescription'] = mb_substr($this->normalizeText($record['description']), 0, 1200, 'UTF-8');
            $record['_tokens'] = $this->descriptionTokens($record['_normalizedDescription']);
            $record['_dateTimestamp'] = $record['date'] === '' ? null : strtotime($record['date'].' UTC');
            preg_match_all('/(?<!\d)(\d{7})(?!\d)/', $record['description'], $references);
            $record['_references'] = array_values(array_unique($references[1] ?? []));
        }
        unset($record);

        return $records;
    }

    private function addCandidateIndexes(array &$scores, array $indexes, float $weight, array $usedElbs): void
    {
        foreach ($indexes as $index) {
            if (isset($usedElbs[$index])) {
                continue;
            }
            $scores[$index] = ($scores[$index] ?? 0.0) + $weight;
        }
    }
}
