<?php

namespace App\Services;

use DateTimeImmutable;

class MatchingService
{
    private const DESCRIPTION_STOP_WORDS = [
        'the' => true,
        'and' => true,
        'for' => true,
        'with' => true,
        'from' => true,
        'this' => true,
        'that' => true,
        'will' => true,
        'per' => true,
        'ref' => true,
        'refer' => true,
        'work' => true,
        'order' => true,
    ];

    /** @var array<string, array<string, true>> */
    private array $descriptionTokenCache = [];

    private MatchClassificationService $classificationService;

    public function __construct(private ?WorkOrderReferenceService $referenceData = null)
    {
        $this->classificationService = new MatchClassificationService;
    }

    /** @param array<int, array<string, mixed>> $records */
    public function matchRecords(array $records): array
    {
        return $this->matchRecordsDetailed($records)['matches'];
    }

    /** @param array<int, array<string, mixed>> $records */
    public function matchRecordsDetailed(array $records): array
    {
        $this->descriptionTokenCache = [];
        $started = hrtime(true);
        $referenceData = $this->referenceData();
        $referenceData->diagnostics();
        $records = $this->prepareMatchingRecords($records);
        $preparedAt = hrtime(true);
        $sequences = array_filter($records, static fn (array $record): bool => $record['_kind'] === 'Sequence');
        $elbs = array_filter($records, static fn (array $record): bool => $record['_kind'] === 'ELB WO');
        unset($records);
        $sequenceCounts = array_count_values(array_column($sequences, 'identifier'));
        $elbCounts = array_count_values(array_column($elbs, 'identifier'));
        $sequenceIdentifiers = array_fill_keys(array_keys($sequenceCounts), true);
        $indexes = [
            'issueDate' => [],
            'closingDate' => [],
            'aircraftRegistration' => [],
            'issueStation' => [],
            'closingStation' => [],
            'closingSign' => [],
            'token' => [],
            'woReference' => [],
        ];
        $directBySequence = [];
        foreach ($elbs as $index => &$elb) {
            $elb['_validReferences'] = array_values(array_filter(
                $elb['_references'],
                static fn (string $reference): bool => isset($sequenceIdentifiers[$reference])
            ));
            $elb['_directReferenceConflict'] = count($elb['_validReferences']) > 1;
            foreach (array_keys($indexes) as $field) {
                if ($field === 'token' || $field === 'woReference') {
                    continue;
                }
                $value = $field === 'issueDate' || $field === 'closingDate'
                    ? $elb[$field]
                    : mb_strtoupper(trim((string) $elb[$field]), 'UTF-8');
                if ($value !== '' && $value !== null) {
                    $indexes[$field][$value][] = $index;
                }
            }
            foreach ($elb['_tokens'] as $token => $_) {
                $indexes['token'][$token][] = $index;
            }
            foreach ($elb['_woReferences'] as $woReference) {
                $indexes['woReference'][$woReference][] = $index;
            }
            foreach ($elb['_validReferences'] as $reference) {
                $directBySequence[$reference][] = $index;
            }
        }
        unset($elb);
        $indexedAt = hrtime(true);
        $dateWindow = $this->dateSearchWindowDays();
        $descriptionThreshold = $this->descriptionSimilarityThreshold();
        $maximumPostingSize = max(80, (int) ceil(count($elbs) * 0.18));
        $maxFuzzy = 12;
        $candidatePairs = 0;
        $shortlistedPairs = 0;
        $fuzzyComparisons = 0;
        $analyses = [];
        $eligibleByElb = [];

        foreach ($sequences as $sequence) {
            $directIndexes = $directBySequence[$sequence['identifier']] ?? [];
            $candidateScores = [];
            foreach ($directIndexes as $index) {
                $candidateScores[$index] = 10000.0;
            }

            foreach (['aircraftRegistration' => 12.0, 'issueStation' => 6.0, 'closingStation' => 6.0, 'closingSign' => 6.0] as $field => $weight) {
                $value = mb_strtoupper(trim((string) $sequence[$field]), 'UTF-8');
                $posting = $indexes[$field][$value] ?? [];
                if ($value === '' || count($posting) > $maximumPostingSize) {
                    continue;
                }
                foreach ($posting as $index) {
                    $candidateScores[$index] = ($candidateScores[$index] ?? 0.0) + $weight;
                }
            }
            foreach (['issueDate', 'closingDate'] as $field) {
                $date = $sequence[$field];
                if ($date === null) {
                    continue;
                }
                $timestamp = strtotime($date.' UTC');
                if ($timestamp === false) {
                    continue;
                }
                for ($offset = -$dateWindow; $offset <= $dateWindow; $offset++) {
                    $nearDate = gmdate('Y-m-d', $timestamp + ($offset * 86400));
                    $weight = 15.0 / (1 + abs($offset));
                    $posting = $indexes[$field][$nearDate] ?? [];
                    if (count($posting) > $maximumPostingSize) {
                        continue;
                    }
                    foreach ($posting as $index) {
                        $candidateScores[$index] = ($candidateScores[$index] ?? 0.0) + $weight;
                    }
                }
            }
            foreach ($sequence['_tokens'] as $token => $_) {
                $posting = $indexes['token'][$token] ?? [];
                if (count($posting) > $maximumPostingSize) {
                    continue;
                }
                foreach ($posting as $index) {
                    $candidateScores[$index] = ($candidateScores[$index] ?? 0.0) + 10.0;
                }
            }
            foreach ($sequence['_woReferences'] as $woReference) {
                foreach ($indexes['woReference'][$woReference] ?? [] as $index) {
                    $candidateScores[$index] = ($candidateScores[$index] ?? 0.0) + 500.0;
                }
            }

            $candidatePairs += count($candidateScores);

            $nonDirectScores = array_diff_key($candidateScores, array_fill_keys($directIndexes, true));
            arsort($nonDirectScores, SORT_NUMERIC);
            $remainingFuzzyComparisons = max(0, $maxFuzzy - count($directIndexes));
            $truncatedScores = array_slice($nonDirectScores, $remainingFuzzyComparisons, null, true);
            $topScores = array_slice($nonDirectScores, 0, $remainingFuzzyComparisons, true);
            $candidateLimitMayHideAlternatives = $topScores !== []
                && $truncatedScores !== []
                && reset($truncatedScores) >= reset($topScores) * 0.8;
            $selectedIndexes = array_values(array_unique(array_merge($directIndexes, array_keys($topScores))));
            $shortlistedPairs += count($selectedIndexes);

            $candidates = [];
            foreach ($selectedIndexes as $index) {
                $elb = $elbs[$index];
                $directReference = in_array($index, $directIndexes, true);
                $evidence = $this->candidateEvidence($sequence, $elb, $directReference, $dateWindow, $descriptionThreshold);
                $fuzzyComparisons++;
                $failures = [];
                if (($sequenceCounts[$sequence['identifier']] ?? 0) > 1) {
                    $failures[] = 'Duplicate Sequence number makes the candidate ambiguous';
                }
                if (($elbCounts[$elb['identifier']] ?? 0) > 1) {
                    $failures[] = 'Duplicate ELB work-order number makes the candidate ambiguous';
                }
                if ($evidence['aircraft'] === 'differs') {
                    $failures[] = 'Aircraft registration conflict';
                }
                if ($evidence['conflictingTechnicalReferences'] !== []) {
                    $failures[] = 'Conflicting technical references';
                }

                if ($directReference) {
                    if (count($directBySequence[$sequence['identifier']] ?? []) > 1) {
                        $failures[] = 'Multiple ELB records reference this Sequence number';
                    }
                    if ($elb['_directReferenceConflict']) {
                        $failures[] = 'ELB contains multiple current Sequence references';
                    }
                } else {
                    if ($elb['_validReferences'] !== []) {
                        $failures[] = 'ELB explicitly references a different Sequence number';
                    }
                    if ($evidence['descriptionSimilarity'] < $descriptionThreshold && ($evidence['sharedWoReferences'] ?? []) === []) {
                        $failures[] = 'Description below similarity threshold';
                    }
                    if ($evidence['supportingEvidenceCount'] === 0) {
                        $failures[] = 'Description similarity alone is insufficient';
                    }
                }

                $score = $this->candidateScore($evidence, $directReference);
                $candidates[] = [
                    'elb' => $elb['identifier'],
                    'elbIndex' => $index,
                    'score' => $score,
                    'directReference' => $directReference,
                    'eligible' => $failures === [],
                    'failures' => array_values(array_unique($failures)),
                    'descriptionEvidence' => [
                        'headerSimilarity' => $evidence['headerSimilarity'],
                        'textSimilarity' => $evidence['textSimilarity'],
                        'crossFieldSimilarity' => $evidence['crossFieldSimilarity'],
                        'combinedDescriptionSimilarity' => $evidence['combinedDescriptionSimilarity'],
                        'descriptionSimilarity' => $evidence['descriptionSimilarity'],
                    ],
                ];
            }

            usort($candidates, static fn (array $left, array $right): int => ($right['score'] <=> $left['score']) ?: strnatcmp($left['elb'], $right['elb']));
            foreach ($candidates as $candidate) {
                if ($candidate['eligible']) {
                    $eligibleByElb[$candidate['elbIndex']][] = $sequence['_index'];
                }
            }
            $analyses[$sequence['_index']] = [
                'sequence' => $sequence,
                'candidates' => $candidates,
                'directReferenceFound' => $directIndexes !== [],
                'candidateLimitMayHideAlternatives' => $candidateLimitMayHideAlternatives,
            ];
        }

        foreach ($analyses as &$analysis) {
            foreach ($analysis['candidates'] as &$candidate) {
                if (! $candidate['eligible']) {
                    continue;
                }
                if (count(array_unique($eligibleByElb[$candidate['elbIndex']] ?? [])) > 1) {
                    $candidate['eligible'] = false;
                    $candidate['failures'][] = 'ELB work order competes with multiple Sequence records';
                }
            }
            unset($candidate);
        }
        unset($analysis);

        $matches = [];
        $referencedElbIndexes = [];
        foreach ($analyses as $analysis) {
            $sequence = $analysis['sequence'];
            $candidates = $analysis['candidates'];
            $passing = array_values(array_filter($candidates, static fn (array $candidate): bool => $candidate['eligible']));
            $best = $passing[0] ?? $candidates[0] ?? null;
            if ($best !== null) {
                $referencedElbIndexes[$best['elbIndex']] = true;
            }

            if ($best === null) {
                $decision = $this->classificationService->classify(null, false, false);
                $matches[] = $this->makeMatch(
                    'm-sequence-'.$sequence['identifier'].'-'.$sequence['_index'],
                    $sequence['identifier'],
                    null,
                    $decision,
                    'Unmatched',
                    'No plausible ELB WO candidate was found.',
                    [],
                    $this->sourceOccurrence($sequence, null)
                );

                continue;
            }

            $evidence = $this->candidateEvidence(
                $sequence,
                $elbs[$best['elbIndex']],
                $best['directReference'],
                $dateWindow,
                $descriptionThreshold,
                $best['descriptionEvidence']
            );

            $failures = $best['failures'];
            if (count($passing) > 1) {
                $failures[] = 'Multiple candidates satisfy mandatory fields';
            }
            if ($analysis['candidateLimitMayHideAlternatives']) {
                $failures[] = 'The bounded candidate search found additional competitive candidates';
            }
            $failures = array_values(array_unique($failures));
            $hasBlockingConflict = $failures !== [] || count($passing) !== 1 || $analysis['candidateLimitMayHideAlternatives'];
            $decision = $this->classificationService->classify($best['score'], true, $hasBlockingConflict);
            $evidence['mandatoryFailures'] = $failures;
            $evidence['conflictWarnings'] = $this->conflictWarnings($evidence, $failures);
            $classificationReasons = $failures;
            if ($decision['finalMatchScore'] !== null && $decision['finalMatchScore'] < $decision['scoreThreshold']) {
                $classificationReasons[] = 'Final match score is below the fixed threshold';
            }
            if ($classificationReasons !== []) {
                $evidence['classificationReasons'] = array_values(array_unique($classificationReasons));
            }

            if ($decision['classification'] === 'Matched') {
                $selected = $best;
                $matches[] = $this->makeMatch(
                    'm-sequence-'.$sequence['identifier'].'-'.$sequence['_index'],
                    $sequence['identifier'],
                    $selected['elb'],
                    $decision,
                    'Confirmed',
                    $selected['directReference']
                        ? 'A unique direct Sequence reference was found with no aircraft or technical-reference conflict.'
                        : 'Description similarity and independent supporting evidence establish a unique one-to-one candidate.',
                    $evidence,
                    $this->sourceOccurrence($sequence, $elbs[$selected['elbIndex']])
                );

                continue;
            }

            $isPlausible = $best['directReference']
                || $best['descriptionEvidence']['descriptionSimilarity'] >= $descriptionThreshold;
            $status = $isPlausible ? 'Needs Review' : 'Unmatched';
            $prefix = $best['directReference']
                ? 'Direct Sequence reference detected, but automatic confirmation was blocked'
                : 'Candidate needs review';
            $explanation = $prefix.($classificationReasons === [] ? ' because competing evidence remains.' : ' because '.mb_strtolower(implode('; ', $classificationReasons), 'UTF-8').'.');
            $matches[] = $this->makeMatch(
                'm-sequence-'.$sequence['identifier'].'-'.$sequence['_index'],
                $sequence['identifier'],
                $best['elb'],
                $decision,
                $status,
                $explanation,
                $evidence,
                $this->sourceOccurrence($sequence, $elbs[$best['elbIndex']])
            );
        }

        foreach ($elbs as $elb) {
            if (! isset($referencedElbIndexes[$elb['_index']])) {
                $decision = $this->classificationService->classify(null, false, false);
                $matches[] = $this->makeMatch(
                    'm-elb-'.$elb['identifier'].'-'.$elb['_index'],
                    null,
                    $elb['identifier'],
                    $decision,
                    'Unmatched',
                    'ELB WO has no confident Sequence candidate.',
                    [],
                    $this->sourceOccurrence(null, $elb)
                );
            }
        }

        $matches = $this->coalesceDuplicateResults($matches);
        $blockedReasons = [];
        foreach ($matches as $match) {
            if ($match['classification'] === 'Matched') {
                continue;
            }
            foreach (array_unique($match['evidence']['mandatoryFailures'] ?? []) as $failure) {
                $blockedReasons[$failure] = ($blockedReasons[$failure] ?? 0) + 1;
            }
        }
        arsort($blockedReasons, SORT_NUMERIC);
        $finished = hrtime(true);

        return ['matches' => $matches, 'performance' => [
            'totalMs' => round(($finished - $started) / 1e6, 1),
            'prepareMs' => round(($preparedAt - $started) / 1e6, 1),
            'referenceDataLoadMs' => $referenceData->loadMilliseconds(),
            'indexMs' => round(($indexedAt - $preparedAt) / 1e6, 1),
            'matchingMs' => round(($finished - $indexedAt) / 1e6, 1),
            'possiblePairs' => count($sequences) * count($elbs),
            'candidatePairs' => $candidatePairs,
            'shortlistedPairs' => $shortlistedPairs,
            'fuzzyComparisons' => $fuzzyComparisons,
            'confirmedCount' => count(array_filter($matches, static fn (array $match): bool => $match['classification'] === 'Matched')),
            'reviewQueueCount' => count(array_filter($matches, static fn (array $match): bool => $match['classification'] !== 'Matched')),
            'blockedReasons' => $blockedReasons,
            'peakMemoryBytes' => memory_get_peak_usage(true),
        ]];
    }

    /** @param array<string, mixed> $sequence @param array<string, mixed> $elb @return array<string, mixed> */
    private function candidateEvidence(
        array $sequence,
        array $elb,
        bool $directReference,
        int $dateWindow,
        float $descriptionThreshold,
        ?array $descriptionEvidence = null
    ): array {
        $description = $descriptionEvidence ?? $this->descriptionEvidence($sequence, $elb, $sequence['identifier']);
        $states = [];
        foreach (['issueDate', 'closingDate', 'aircraftRegistration', 'issueStation', 'closingStation', 'closingSign'] as $field) {
            $states[$field] = $this->comparableEvidence($sequence, $elb, $field);
        }
        $issueDateDifference = $this->dateDifferenceDays($sequence['issueDate'], $elb['issueDate']);
        $closingDateDifference = $this->dateDifferenceDays($sequence['closingDate'], $elb['closingDate']);
        $sharedReferences = array_values(array_intersect($sequence['_technicalReferences']['codes'], $elb['_technicalReferences']['codes']));
        $sharedWoReferences = array_values(array_intersect($sequence['_woReferences'] ?? [], $elb['_woReferences'] ?? []));
        $conflictingReferences = [];
        foreach (['partNumber', 'serialNumber'] as $field) {
            $left = $sequence['_technicalReferences'][$field];
            $right = $elb['_technicalReferences'][$field];
            if ($left !== [] && $right !== [] && array_intersect($left, $right) === []) {
                $conflictingReferences[] = $field === 'partNumber' ? 'P/N' : 'S/N';
            }
        }
        $supportingEvidence = [];
        foreach (['issueDate', 'closingDate'] as $field) {
            $difference = $field === 'issueDate' ? $issueDateDifference : $closingDateDifference;
            if ($difference !== null && $difference <= $dateWindow) {
                $supportingEvidence[] = $field === 'issueDate' ? 'issueDate' : 'closingDate';
            }
        }
        foreach (['aircraftRegistration', 'issueStation', 'closingStation', 'closingSign'] as $field) {
            if ($states[$field] === 'matches') {
                $supportingEvidence[] = $field;
            }
        }
        if ($sharedReferences !== []) {
            $supportingEvidence[] = 'technicalReferences';
        }
        if ($sharedWoReferences !== []) {
            $supportingEvidence[] = 'woReference';
        }
        $directReferenceFields = $elb['_referenceFields'][$sequence['identifier']] ?? [];

        return [
            'directReference' => $directReference,
            'directReferenceFields' => $directReferenceFields,
            'directReferences' => $elb['_validReferences'],
            'headerSimilarity' => $description['headerSimilarity'],
            'textSimilarity' => $description['textSimilarity'],
            'crossFieldSimilarity' => $description['crossFieldSimilarity'],
            'combinedDescriptionSimilarity' => $description['combinedDescriptionSimilarity'],
            'descriptionSimilarity' => $description['descriptionSimilarity'],
            'descriptionThreshold' => $descriptionThreshold,
            'issueDate' => $states['issueDate'],
            'issueDateDifferenceDays' => $issueDateDifference,
            'closingDate' => $states['closingDate'],
            'closingDateDifferenceDays' => $closingDateDifference,
            'date' => $states['issueDate'],
            'aircraft' => $states['aircraftRegistration'],
            'aircraftAgreement' => $states['aircraftRegistration'],
            'issueStation' => $states['issueStation'],
            'issueStationAgreement' => $states['issueStation'],
            'closingStation' => $states['closingStation'],
            'closingStationAgreement' => $states['closingStation'],
            'sequenceClosingStationReferenceStatus' => $sequence['closingStationReferenceStatus'],
            'elbClosingStationReferenceStatus' => $elb['closingStationReferenceStatus'],
            'closingSign' => $states['closingSign'],
            'closingSignAgreement' => $states['closingSign'],
            'sequenceClosingSignReferenceStatus' => $sequence['closingSignReferenceStatus'],
            'elbClosingSignReferenceStatus' => $elb['closingSignReferenceStatus'],
            'sharedTechnicalReferences' => $sharedReferences,
            'sharedWoReferences' => $sharedWoReferences,
            'conflictingTechnicalReferences' => $conflictingReferences,
            'technicalReferenceAgreement' => $conflictingReferences !== [] ? 'differs' : ($sharedReferences !== [] ? 'matches' : 'unavailable'),
            'supportingEvidence' => $supportingEvidence,
            'supportingEvidenceCount' => count($supportingEvidence),
            'mandatoryFailures' => [],
        ];
    }

    /** @param array<string, mixed> $record @return array<string, mixed> */
    private function normalizeRecordShape(array $record): array
    {
        $identifier = trim((string) ($record['woNumber'] ?? $record['identifier'] ?? ''));
        $aircraft = trim((string) ($record['aircraftRegistration'] ?? $record['aircraft'] ?? $record['ac'] ?? ''));
        $issueDate = trim((string) ($record['issueDate'] ?? ''));
        if ($issueDate === '') {
            $issueDate = trim((string) ($record['date'] ?? ''));
        }
        $header = trim((string) ($record['header'] ?? ''));
        $text = trim((string) ($record['text'] ?? ''));
        $legacyDescription = trim((string) ($record['description'] ?? ''));
        if ($header === '' && $text === '') {
            $text = $legacyDescription;
        }
        $description = $this->combinedDescription($header, $text);
        if ($description === '') {
            $description = $legacyDescription;
        }
        $normalizedIssueDate = $this->normalizeMatchDate($issueDate);
        $normalizedClosingDate = $this->normalizeMatchDate((string) ($record['closingDate'] ?? ''));
        $kind = preg_match('/^\d{7}$/', $identifier) === 1
            ? 'Sequence'
            : (preg_match('/^\d{9}$/', $identifier) === 1 ? 'ELB WO' : 'Unclassified');

        return array_merge([
            'identifier' => $identifier,
            'woNumber' => $identifier,
            'recordType' => $kind,
            'type' => $kind,
            'aircraftRegistration' => $aircraft,
            'aircraft' => $aircraft,
            'ac' => $aircraft,
            'defectId' => '',
            'state' => '',
            'header' => $header,
            'text' => $text,
            'issueDate' => $issueDate,
            'issueStation' => '',
            'closingDate' => trim((string) ($record['closingDate'] ?? '')),
            'closingDateOriginal' => trim((string) ($record['closingDateOriginal'] ?? $record['closingDate'] ?? '')),
            'closingSign' => trim((string) ($record['closingSign'] ?? '')),
            'closingStation' => trim((string) ($record['closingStation'] ?? '')),
            'esignDoc' => '',
            'closedUsingDesktop' => '',
            'closedUsingAme' => '',
            'date' => $issueDate,
            'description' => $description,
            'ata' => '',
            'page' => $record['sourcePage'] ?? $record['page'] ?? null,
            'row' => $record['sourceRow'] ?? $record['row'] ?? null,
            'sourcePage' => $record['sourcePage'] ?? $record['page'] ?? null,
            'sourceRow' => $record['sourceRow'] ?? $record['row'] ?? null,
        ], $record, [
            'identifier' => $identifier,
            'woNumber' => $identifier,
            'recordType' => $kind,
            'type' => $kind,
            'aircraftRegistration' => $aircraft,
            'aircraft' => $aircraft,
            'ac' => $aircraft,
            'header' => $header,
            'text' => $text,
            'issueDate' => $normalizedIssueDate ?? $issueDate,
            'closingDate' => $normalizedClosingDate ?? trim((string) ($record['closingDate'] ?? '')),
            'date' => $normalizedIssueDate ?? $issueDate,
            'description' => $description,
        ]);
    }

    /** @param array<int, array<string, mixed>> $records @return array<int, array<string, mixed>> */
    private function prepareMatchingRecords(array $records): array
    {
        $records = array_map($this->normalizeRecordShape(...), array_values($records));
        foreach ($records as $index => &$record) {
            $record['_index'] = $index;
            $record['_kind'] = $record['type'];
            $record['closingStationReferenceStatus'] = $this->referenceData()->closingStationStatus((string) $record['closingStation']);
            $record['closingSignReferenceStatus'] = $this->referenceData()->userSignStatus((string) $record['closingSign']);
            $record['_normalizedHeader'] = $this->normalizeText((string) $record['header']);
            $record['_normalizedText'] = $this->normalizeText((string) $record['text']);
            $record['_normalizedDescription'] = mb_substr($this->normalizeText((string) $record['description']), 0, 10000, 'UTF-8');
            $record['_tokens'] = $this->descriptionTokens($record['_normalizedDescription']);
            $record['issueDate'] = $this->normalizeMatchDate((string) $record['issueDate']);
            $record['closingDate'] = $this->normalizeMatchDate((string) $record['closingDate']);
            $record['_technicalReferences'] = $this->technicalReferences(implode("\n", [
                (string) $record['header'],
                (string) $record['text'],
            ]));
            $record['_woReferences'] = $this->woReferences(implode("\n", [
                (string) $record['header'],
                (string) $record['text'],
                (string) $record['description'],
            ]), (string) $record['identifier']);
            $record['_references'] = [];
            $record['_referenceFields'] = [];
            $referenceFields = ['header' => (string) $record['header'], 'text' => (string) $record['text']];
            if ($referenceFields['header'] === '' && $referenceFields['text'] === '') {
                $referenceFields['text'] = (string) $record['description'];
            }
            foreach ($referenceFields as $field => $value) {
                foreach ($this->currentSequenceReferences($value) as $reference) {
                    $record['_references'][$reference] = true;
                    $record['_referenceFields'][$reference][] = $field;
                }
            }
            $record['_references'] = array_keys($record['_references']);
            foreach ($record['_referenceFields'] as &$fields) {
                $fields = array_values(array_unique($fields));
            }
            unset($fields);
        }
        unset($record);

        return $records;
    }

    private function currentSequenceReferences(string $value): array
    {
        preg_match_all('/(?<!\d)(\d{7})(?!\d)/', $value, $matches, PREG_OFFSET_CAPTURE);
        $references = [];
        foreach ($matches[1] ?? [] as [$reference, $offset]) {
            $before = substr($value, max(0, $offset - 40), min(40, $offset));
            $after = substr($value, $offset + strlen($reference), 40);
            $historical = preg_match('/\b(?:MEL|RESEQ|RESQ|HISTORICAL|HISTORY|PREVIOUS|PRIOR|SUPERSEDED|OLD)\b[^.!;\n]*$/i', $before) === 1
                || preg_match('/^[^.!;\n]*\b(?:MEL|RESEQ|RESQ|HISTORICAL|HISTORY|PREVIOUS|PRIOR|SUPERSEDED|OLD)\b/i', $after) === 1;
            if (! $historical) {
                $references[] = $reference;
            }
        }

        return array_values(array_unique($references));
    }

    /** @return array{headerSimilarity: float, textSimilarity: float, crossFieldSimilarity: float, combinedDescriptionSimilarity: float, descriptionSimilarity: float} */
    private function descriptionEvidence(array $left, array $right, string $sequenceIdentifier): array
    {
        $leftHeader = $this->removeIdentifier($left['_normalizedHeader'], $sequenceIdentifier);
        $rightHeader = $this->removeIdentifier($right['_normalizedHeader'], $sequenceIdentifier);
        $leftText = $this->removeIdentifier($left['_normalizedText'], $sequenceIdentifier);
        $rightText = $this->removeIdentifier($right['_normalizedText'], $sequenceIdentifier);
        $leftCombined = $this->removeIdentifier($left['_normalizedDescription'], $sequenceIdentifier);
        $rightCombined = $this->removeIdentifier($right['_normalizedDescription'], $sequenceIdentifier);
        $headerSimilarity = $this->textSimilarity($leftHeader, $rightHeader);
        $textSimilarity = $this->textSimilarity($leftText, $rightText);
        $crossFieldSimilarity = max(
            $this->textSimilarity($leftHeader, $rightText),
            $this->textSimilarity($leftText, $rightHeader)
        );
        $combinedSimilarity = $leftCombined === $leftText && $rightCombined === $rightText
            ? $textSimilarity
            : ($leftCombined === $leftHeader && $rightCombined === $rightHeader
                ? $headerSimilarity
                : $this->textSimilarity($leftCombined, $rightCombined));
        $fieldScores = array_values(array_filter(
            [$headerSimilarity, $textSimilarity],
            static fn (float $score): bool => $score > 0
        ));
        $independentScore = $fieldScores === [] ? 0.0 : array_sum($fieldScores) / count($fieldScores);
        $descriptionSimilarity = round(max($combinedSimilarity, $independentScore, $crossFieldSimilarity * 0.85), 1);

        return [
            'headerSimilarity' => $headerSimilarity,
            'textSimilarity' => $textSimilarity,
            'crossFieldSimilarity' => round($crossFieldSimilarity, 1),
            'combinedDescriptionSimilarity' => $combinedSimilarity,
            'descriptionSimilarity' => $descriptionSimilarity,
        ];
    }

    private function textSimilarity(string $left, string $right): float
    {
        if ($left === '' || $right === '') {
            return 0.0;
        }
        if ($left === $right) {
            return 100.0;
        }
        $leftTokens = $this->descriptionTokens($left);
        $rightTokens = $this->descriptionTokens($right);
        $common = count(array_intersect_key($leftTokens, $rightTokens));
        $totalTokenCount = count($leftTokens) + count($rightTokens);
        $tokenScore = $totalTokenCount === 0 ? 0.0 : 200.0 * $common / $totalTokenCount;
        $minimumTokenCount = min(count($leftTokens), count($rightTokens));
        $containmentScore = $minimumTokenCount === 0 ? 0.0 : 100.0 * $common / $minimumTokenCount;
        $leftBounded = substr($left, 0, 800);
        $rightBounded = substr($right, 0, 800);
        $maxLength = max(strlen($leftBounded), strlen($rightBounded));
        $leftLength = strlen($leftBounded);
        $rightLength = strlen($rightBounded);
        $prefixLength = 0;
        $commonLength = min($leftLength, $rightLength);

        while ($prefixLength < $commonLength && $leftBounded[$prefixLength] === $rightBounded[$prefixLength]) {
            $prefixLength++;
        }

        if ($prefixLength > 0) {
            $leftBounded = substr($leftBounded, $prefixLength);
            $rightBounded = substr($rightBounded, $prefixLength);
            $leftLength -= $prefixLength;
            $rightLength -= $prefixLength;
        }

        $suffixLength = 0;
        $commonLength = min($leftLength, $rightLength);
        while ($suffixLength < $commonLength
            && $leftBounded[$leftLength - $suffixLength - 1] === $rightBounded[$rightLength - $suffixLength - 1]) {
            $suffixLength++;
        }

        if ($suffixLength > 0) {
            $leftBounded = substr($leftBounded, 0, -$suffixLength);
            $rightBounded = substr($rightBounded, 0, -$suffixLength);
        }

        $editScore = $maxLength === 0
            ? 0.0
            : max(0.0, 100.0 * (1 - levenshtein($leftBounded, $rightBounded) / $maxLength));

        return round(min(100.0, max(($tokenScore * 0.55) + ($editScore * 0.25), ($containmentScore * 0.75) + ($editScore * 0.25))), 1);
    }

    private function candidateScore(array $evidence, bool $directReference): float
    {
        if ($directReference) {
            return 99.0;
        }
        $score = $evidence['descriptionSimilarity'] * 0.72;
        $score += min(5, $evidence['supportingEvidenceCount']) * 4.0;
        if ($evidence['technicalReferenceAgreement'] === 'matches') {
            $score += 5.0;
        }
        if (($evidence['sharedWoReferences'] ?? []) !== []) {
            $score = max($score, 95.0);
        }

        return round(min(99.0, $score), 1);
    }

    private function normalizeText(string $value): string
    {
        $value = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = mb_strtolower($value, 'UTF-8');
        $value = preg_replace('/[^\p{L}\p{N}\s+#_.\/-]+/u', ' ', $value) ?? $value;

        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }

    private function descriptionTokens(string $normalized): array
    {
        if (isset($this->descriptionTokenCache[$normalized])) {
            return $this->descriptionTokenCache[$normalized];
        }

        preg_match_all('/[\p{L}\p{N}]+(?:[+#_.\/-][\p{L}\p{N}]+)*/u', $normalized, $matches);
        $tokens = [];
        foreach ($matches[0] ?? [] as $token) {
            if (mb_strlen($token, 'UTF-8') < 2 || isset(self::DESCRIPTION_STOP_WORDS[$token])) {
                continue;
            }
            $tokens[$token] = true;
        }

        return $this->descriptionTokenCache[$normalized] = $tokens;
    }

    private function descriptionSimilarityThreshold(): float
    {
        return max(60.0, min(100.0, (float) $this->configuredValue(
            'womatcher.description_similarity_threshold',
            'WOM_DESCRIPTION_SIMILARITY_THRESHOLD',
            78
        )));
    }

    private function dateSearchWindowDays(): int
    {
        return max(0, min(365, (int) $this->configuredValue(
            'womatcher.date_search_window_days',
            'WOM_DATE_SEARCH_WINDOW_DAYS',
            2
        )));
    }

    private function configuredValue(string $key, string $environmentKey, int|float $default): int|float
    {
        if (function_exists('app') && app()->bound('config')) {
            return is_float($default)
                ? (float) config($key, $default)
                : (int) config($key, $default);
        }

        $environmentValue = getenv($environmentKey);

        return $environmentValue !== false && is_numeric($environmentValue)
            ? $environmentValue + 0
            : $default;
    }

    private function removeIdentifier(string $value, string $identifier): string
    {
        $value = preg_replace('/(?<!\d)'.preg_quote($identifier, '/').'(?!\d)/', ' ', $value) ?? $value;

        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }

    private function combinedDescription(string $header, string $text): string
    {
        if ($header === '') {
            return $text;
        }
        if ($text === '') {
            return $header;
        }
        $normalize = static fn (string $value): string => trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($value, 'UTF-8')) ?? $value);

        return $normalize($header) === $normalize($text) ? $header : $header."\n".$text;
    }

    private function comparableEvidence(array $left, array $right, string $field): string
    {
        $leftValue = trim((string) ($left[$field] ?? ''));
        $rightValue = trim((string) ($right[$field] ?? ''));
        if ($leftValue === '' || $rightValue === '') {
            return 'unavailable';
        }
        $references = $this->referenceData();
        if ($field === 'closingStation') {
            $leftNormalized = $references->normalizeClosingStation($leftValue);
            $rightNormalized = $references->normalizeClosingStation($rightValue);
            if ($leftNormalized === '' || $rightNormalized === '') {
                return 'unavailable';
            }

            return $leftNormalized === $rightNormalized ? 'matches' : 'differs';
        }
        if ($field === 'closingSign') {
            $leftNormalized = $references->normalizeUserSign($leftValue);
            $rightNormalized = $references->normalizeUserSign($rightValue);
            if ($leftNormalized === '' || $rightNormalized === '') {
                return 'unavailable';
            }

            return $leftNormalized === $rightNormalized ? 'matches' : 'differs';
        }
        if ($field === 'issueStation') {
            $leftNormalized = $references->normalizeClosingStation($leftValue);
            $rightNormalized = $references->normalizeClosingStation($rightValue);
            if ($leftNormalized === '' || $rightNormalized === '') {
                return 'unavailable';
            }

            return $leftNormalized === $rightNormalized ? 'matches' : 'differs';
        }
        $normalize = static fn (string $value): string => mb_strtoupper(preg_replace('/\s+/u', '', trim($value)) ?? trim($value), 'UTF-8');

        return $normalize($leftValue) === $normalize($rightValue) ? 'matches' : 'differs';
    }

    /** @return array<int, string> */
    private function woReferences(string $text, string $ownIdentifier = ''): array
    {
        $references = [];
        $ownNormalized = mb_strtoupper(trim($ownIdentifier), 'UTF-8');

        $addReference = static function (string $candidate) use (&$references, $ownNormalized): void {
            $normalized = mb_strtoupper(trim($candidate), 'UTF-8');
            if ($normalized === '' || $normalized === $ownNormalized) {
                return;
            }
            // Exclude YYYYMMDD date-like 8-digit numbers.
            if (preg_match('/^(?:19|20)\d{2}(?:0[1-9]|1[0-2])(?:0[1-9]|[12]\d|3[01])$/', $normalized) === 1) {
                return;
            }
            $references[$normalized] = $normalized;
        };

        // Prefixed references: WO, W.O., W/O, JO, J.O. with optional NO./NUMBER/# and punctuation.
        if (preg_match_all('/\b(?:W\.?\s*\/?\s*O\.?|J\.?\s*\/?\s*O\.?)\s*(?:NO\.?|NUMBER|#)?\s*[:#-]?\s*([A-Z]{0,4}\d{5,9}|\d{7,9})\b/i', $text, $prefixedMatches)) {
            foreach ($prefixedMatches[1] as $match) {
                $addReference($match);
            }
        }

        // Standalone alphanumeric references (e.g. JO018648).
        if (preg_match_all('/(?<![A-Z0-9-])([A-Z]{2,4}\d{5,9})(?![A-Z0-9-])/i', $text, $alphaMatches)) {
            foreach ($alphaMatches[1] as $match) {
                $addReference($match);
            }
        }

        // Standalone 7-9 digit numeric references (preserving leading zeros).
        if (preg_match_all('/(?<![\d-])(\d{7,9})(?![\d-])/', $text, $numericMatches)) {
            foreach ($numericMatches[1] as $match) {
                $addReference($match);
            }
        }

        return array_values($references);
    }

    private function referenceData(): WorkOrderReferenceService
    {
        return $this->referenceData ??= new WorkOrderReferenceService;
    }

    private function normalizeMatchDate(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        try {
            return (new DateTimeImmutable($value))->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    private function dateDifferenceDays(?string $left, ?string $right): ?int
    {
        if ($left === null || $right === null) {
            return null;
        }
        $leftDate = DateTimeImmutable::createFromFormat('!Y-m-d', $left);
        $rightDate = DateTimeImmutable::createFromFormat('!Y-m-d', $right);
        if ($leftDate === false || $rightDate === false) {
            return null;
        }

        return (int) $leftDate->diff($rightDate)->format('%a');
    }

    /** @return array{partNumber: array<int, string>, serialNumber: array<int, string>, codes: array<int, string>} */
    private function technicalReferences(string $text): array
    {
        $references = ['partNumber' => [], 'serialNumber' => [], 'codes' => []];
        foreach (['partNumber' => 'P\\s*\\/?\\s*N', 'serialNumber' => 'S\\s*\\/?\\s*N'] as $field => $label) {
            preg_match_all('/\b'.$label.'\b\s*[:#-]?\s*([A-Z0-9][A-Z0-9._\/-]{2,})/i', $text, $matches);
            $references[$field] = array_values(array_unique(array_map(
                static fn (string $value): string => mb_strtoupper($value, 'UTF-8'),
                $matches[1] ?? []
            )));
        }
        preg_match_all('/\b(?=[A-Z0-9._\/-]*\d)[A-Z0-9]+(?:[-\/.][A-Z0-9]+)+\b/i', $text, $codes);
        $references['codes'] = array_values(array_unique(array_map(
            static fn (string $value): string => mb_strtoupper($value, 'UTF-8'),
            $codes[0] ?? []
        )));

        return $references;
    }

    private function conflictWarnings(array $evidence, array $mandatoryFailures): array
    {
        $warnings = array_values(array_filter(
            $mandatoryFailures,
            static fn (string $failure): bool => preg_match('/conflict|duplicate|multiple|competes|different Sequence|competitive candidates/i', $failure) === 1
        ));
        foreach ([
            'issueDate' => 'Issue date differs',
            'closingDate' => 'Closing date differs',
            'aircraft' => 'Aircraft registration differs',
            'issueStation' => 'Issue station differs',
            'closingStation' => 'Closing station differs',
            'closingSign' => 'Closing sign differs',
        ] as $field => $warning) {
            if (($evidence[$field] ?? null) === 'differs') {
                $warnings[] = $warning;
            }
        }
        if (($evidence['conflictingTechnicalReferences'] ?? []) !== []) {
            $warnings[] = 'Conflicting technical references';
        }

        return array_values(array_unique($warnings));
    }

    private function sourceOccurrence(?array $sequence, ?array $elb): array
    {
        $source = static fn (?array $record): ?array => $record === null ? null : [
            'identifier' => $record['identifier'],
            'recordIndex' => $record['_index'],
            'page' => $record['sourcePage'],
            'row' => $record['sourceRow'],
        ];
        $elbSource = $source($elb);
        if ($elbSource !== null) {
            $elbSource += [
                'aircraftRegistration' => (string) ($elb['aircraftRegistration'] ?? ''),
                'defectId' => (string) ($elb['defectId'] ?? ''),
                'closingDate' => (string) ($elb['closingDate'] ?? $elb['closingDateOriginal'] ?? ''),
                'closingStation' => (string) ($elb['closingStation'] ?? ''),
                'state' => (string) ($elb['state'] ?? ''),
                'esignDoc' => (string) ($elb['esignDoc'] ?? ''),
            ];
        }

        return [
            'sequence' => $source($sequence),
            'elb' => $elbSource,
        ];
    }

    /** @param array<int, array<string, mixed>> $matches @return array<int, array<string, mixed>> */
    private function coalesceDuplicateResults(array $matches): array
    {
        $grouped = [];
        foreach ($matches as $match) {
            $key = json_encode([
                $match['sequence'],
                $match['elb'],
            ], JSON_THROW_ON_ERROR);
            if (! isset($grouped[$key])) {
                $match['sourceOccurrenceCount'] = 1;
                $grouped[$key] = $match;

                continue;
            }

            $existing = &$grouped[$key];
            if (! isset($existing['sourceOccurrences'])) {
                $existing['sourceOccurrences'] = [$this->matchOccurrence($existing)];
            }
            $existing['sourceOccurrences'][] = $this->matchOccurrence($match);
            $existing['sourceOccurrenceCount']++;
            $existing['rawSimilarityScore'] = $this->lowestScore($existing['rawSimilarityScore'], $match['rawSimilarityScore']);
            $existing['finalMatchScore'] = $this->lowestScore($existing['finalMatchScore'], $match['finalMatchScore']);
            $classificationDisagrees = $existing['classification'] !== $match['classification'];
            $statusDisagrees = $existing['status'] !== $match['status'];
            if ($classificationDisagrees || $statusDisagrees) {
                $existing['classification'] = 'Needs Review';
                $existing['status'] = 'Needs Review';
                $existing['explanation'] = 'Duplicate source occurrences disagree; the combined result remains in review.';
            }
            if (
                $existing['classification'] === 'Needs Review'
                && $existing['finalMatchScore'] !== null
                && $existing['finalMatchScore'] >= MatchClassificationService::SCORE_THRESHOLD
            ) {
                $existing['finalMatchScore'] = MatchClassificationService::SCORE_THRESHOLD - 0.01;
            }
            $existing['score'] = $existing['finalMatchScore'];
            foreach (['mandatoryFailures', 'conflictWarnings', 'classificationReasons'] as $field) {
                $existing['evidence'][$field] = array_values(array_unique(array_merge(
                    $existing['evidence'][$field] ?? [],
                    $match['evidence'][$field] ?? []
                )));
            }
            unset($existing);
        }

        return array_values($grouped);
    }

    private function matchOccurrence(array $match): array
    {
        return [
            'id' => $match['id'],
            'source' => $match['sourceOccurrence'],
            'rawSimilarityScore' => $match['rawSimilarityScore'],
            'finalMatchScore' => $match['finalMatchScore'],
            'classification' => $match['classification'],
            'status' => $match['status'],
            'evidence' => $match['evidence'],
            'explanation' => $match['explanation'],
        ];
    }

    private function lowestScore(?float $left, ?float $right): ?float
    {
        if ($left === null) {
            return $right;
        }
        if ($right === null) {
            return $left;
        }

        return min($left, $right);
    }

    private function makeMatch(
        string $id,
        ?string $sequence,
        ?string $elb,
        array $decision,
        string $status,
        string $explanation,
        array $evidence = [],
        array $sourceOccurrence = []
    ): array {
        return [
            'id' => $id,
            'sequence' => $sequence,
            'elb' => $elb,
            'rawSimilarityScore' => $decision['rawSimilarityScore'],
            'finalMatchScore' => $decision['finalMatchScore'],
            'score' => $decision['finalMatchScore'],
            'scoreThreshold' => $decision['scoreThreshold'],
            'classification' => $decision['classification'],
            'status' => $status,
            'explanation' => $explanation,
            'evidence' => $evidence,
            'sourceOccurrence' => $sourceOccurrence,
        ];
    }
}
