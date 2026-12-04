<?php

namespace App\Services;

use App\Exceptions\ExtractionException;
use DateTimeImmutable;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Smalot\PdfParser\Parser;
use Throwable;

class ExtractionService
{
    public function __construct(private ?WorkOrderReferenceService $referenceData = null) {}

    public function extractPdf(string $path): array
    {
        try {
            $pdf = (new Parser)->parseFile($path);
        } catch (Throwable $error) {
            throw new ExtractionException('The PDF could not be read. It may be encrypted, corrupt, or scanned.', previous: $error);
        }

        $pages = $pdf->getPages();
        [$splitRecords, $splitRejected] = $this->parseSplitLayoutDocument($pages);
        if ($splitRecords !== []) {
            $allText = implode("\n", array_map(static fn (object $page): string => $page->getText(), $pages));
            $characters = mb_strlen($allText, 'UTF-8');
            preg_match_all('/(?<!\d)(\d{7}|\d{9})(?!\d)/', $allText, $identifierMatches);

            return [$splitRecords, $this->diagnostics('pdf', $characters, count($identifierMatches[1] ?? []), $splitRecords, $splitRejected, ['Split PDF columns were paired by page and row position.'])];
        }

        $records = [];
        $partial = [];
        $rejected = [];
        $warnings = [];
        $characters = 0;
        $detected = 0;
        $development = [];
        $isDevelopment = filter_var(getenv('WOM_DEV_DIAGNOSTICS') ?: 'false', FILTER_VALIDATE_BOOL);
        foreach ($pages as $pageNumber => $page) {
            $text = $page->getText();
            $characters += mb_strlen($text, 'UTF-8');
            preg_match_all('/(?<!\d)(\d{7}|\d{9})(?!\d)/', $text, $identifierMatches);
            $detected += count($identifierMatches[1] ?? []);
            [$pageRecords, $pagePartial, $pageRejected, $pageInfo] = $this->parseLayoutPage($page, $text, $pageNumber + 1);
            if ($pageRecords === [] && $pagePartial === []) {
                [$fallbackRecords, $fallbackRejected] = $this->parseTextOrderPage($text, $pageNumber + 1);
                if ($fallbackRecords !== []) {
                    $pageRecords = $fallbackRecords;
                    $pageRejected = $fallbackRejected;
                    $pageInfo = ['mode' => 'text-order-fallback'];
                }
            }
            if (isset($pageInfo['ambiguities'])) {
                foreach (array_keys($pageInfo['ambiguities']) as $field) {
                    $warnings[] = 'PDF page '.($pageNumber + 1).": {$field} column mapping is ambiguous and was left unassigned.";
                }
            }
            $records = array_merge($records, $pageRecords, $pagePartial);
            $partial = array_merge($partial, $pagePartial);
            $rejected = array_merge($rejected, $pageRejected);
            if ($isDevelopment) {
                $sampleId = $identifierMatches[1][0] ?? null;
                $rawLines = preg_split('/\R/u', $text) ?: [];
                $development[] = [
                    'page' => $pageNumber + 1,
                    'lineCount' => count($rawLines),
                    'layout' => $pageInfo,
                    'firstLines' => array_map(fn (string $line): string => mb_substr($line, 0, 500, 'UTF-8'), array_slice($rawLines, 0, 50)),
                    'identifierContext' => $sampleId ? $this->redactedContext($text, $sampleId) : [],
                ];
            }
        }
        if ($characters === 0) {
            throw new ExtractionException(
                'No text was extracted from this PDF. It may be scanned or image-only and require OCR.',
                diagnostics: $this->diagnostics('pdf', 0, 0, [], [], $warnings),
            );
        }
        if ($records === []) {
            throw new ExtractionException(
                'Text was extracted, but the W/O table structure could not be reconstructed reliably.',
                diagnostics: $this->diagnostics('pdf', $characters, $detected, [], $rejected, $warnings, 0, $development),
            );
        }

        return [$records, $this->diagnostics('pdf', $characters, $detected, $records, $rejected, $warnings, count($partial), $development)];
    }

    public function extractXlsx(string $path): array
    {
        $records = [];
        $rejected = [];
        try {
            $workbook = IOFactory::load($path);
        } catch (Throwable $error) {
            throw new ExtractionException(
                'The XLSX workbook could not be read.',
                diagnostics: $this->diagnostics('xlsx', 0, 0, [], [$error->getMessage()]),
                previous: $error,
            );
        }
        $sheet = $workbook->getActiveSheet();
        $headerMapping = $this->mapXlsxHeaders($sheet);
        $inference = null;
        if (isset($headerMapping['ambiguities']['woNumber'])) {
            throw new ExtractionException(
                'The standardized WO_NUMBER column is ambiguous.',
                diagnostics: $this->diagnostics('xlsx', 0, 0, [], ['WO_NUMBER appears in more than one column.']),
            );
        }
        if ($headerMapping['recognized'] > 0 && $headerMapping['assignments']['woNumber'] !== null) {
            $columns = $headerMapping['assignments'];
            $headerRow = $headerMapping['row'];
            $ambiguities = $headerMapping['ambiguities'];
            $mappingMethod = 'headers';
        } else {
            $inference = $this->inferXlsxColumns($sheet);
            $legacyColumns = $inference['assignments'];
            $columns = [
                'aircraftRegistration' => $legacyColumns['aircraft'],
                'woNumber' => $legacyColumns['woNumber'],
                'defectId' => null,
                'state' => null,
                'header' => null,
                'text' => $legacyColumns['description'],
                'issueDate' => $legacyColumns['date'],
                'issueStation' => null,
                'closingDate' => null,
                'closingSign' => $legacyColumns['closingSign'],
                'closingStation' => $legacyColumns['closingStation'],
                'esignDoc' => null,
                'closedUsingDesktop' => null,
                'closedUsingAme' => null,
                'ata' => $legacyColumns['ata'],
            ];
            $headerRow = null;
            $ambiguities = $inference['ambiguities'];
            $mappingMethod = 'content-inference';
        }
        if ($columns['woNumber'] === null) {
            $details = isset($ambiguities['woNumber'])
                ? ['WO_NUMBER is ambiguous in the available column data.']
                : ['WO_NUMBER was not detected in the source columns.'];
            throw new ExtractionException(
                'The required work-order number column could not be identified safely.',
                diagnostics: $this->diagnostics('xlsx', 0, 0, [], $details),
            );
        }
        $warnings = array_map(
            fn (string $field): string => "{$field} was ambiguous and was left unassigned for manual review.",
            array_keys($ambiguities)
        );
        $highestRow = $sheet->getHighestDataRow();
        $highestColumn = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
        $detected = 0;
        for ($rowNumber = 1; $rowNumber <= $highestRow; $rowNumber++) {
            if ($headerRow !== null && $rowNumber <= $headerRow) {
                continue;
            }
            $valueAt = static function (?int $column) use ($sheet, $rowNumber): string {
                return $column === null ? '' : trim((string) $sheet->getCell([$column, $rowNumber])->getFormattedValue());
            };
            $identifier = preg_replace('/\s+/u', '', $valueAt($columns['woNumber'])) ?? '';
            if (! preg_match('/^\d{7}$|^\d{9}$/', $identifier)) {
                if ($identifier !== '') {
                    $rejected[] = "Row {$rowNumber}: W/O '{$identifier}' is not exactly 7 or 9 digits.";
                }

                continue;
            }
            $detected++;
            $values = [];
            foreach ([
                'aircraftRegistration', 'woNumber', 'defectId', 'state', 'header', 'text',
                'issueDate', 'issueStation', 'closingDate', 'closingSign', 'closingStation',
                'esignDoc', 'closedUsingDesktop', 'closedUsingAme', 'ata',
            ] as $field) {
                $values[$field] = $valueAt($columns[$field] ?? null);
            }
            $values['issueDateOriginal'] = $values['issueDate'];
            $values['closingDateOriginal'] = $values['closingDate'];
            $values['issueDateNormalized'] = $columns['issueDate'] === null
                ? null
                : $this->xlsxCellDate($sheet, $columns['issueDate'], $rowNumber);
            $values['closingDateNormalized'] = $columns['closingDate'] === null
                ? null
                : $this->xlsxCellDate($sheet, $columns['closingDate'], $rowNumber);
            $values['header'] = $this->decodeCellText($values['header']);
            $values['text'] = $this->decodeCellText($values['text']);
            $reviewReasons = array_map(
                fn (string $field): string => "Ambiguous {$field} column.",
                array_keys($ambiguities)
            );
            $record = $this->normalizedRecord($values, null, $rowNumber, $reviewReasons);
            if (! $record['valid']) {
                $rejected[] = "Row {$rowNumber}: ".implode(' ', $record['reviewReasons']);
            }
            $records[] = $record;
        }
        $characters = array_sum(array_map(
            fn (array $record): int => mb_strlen(implode(' ', array_map(
                static fn (string $field): string => (string) ($record[$field] ?? ''),
                ['identifier', 'aircraftRegistration', 'issueDate', 'closingDate', 'header', 'text']
            )), 'UTF-8'),
            $records
        ));
        $previewRowsLimit = min(100, $highestRow);
        $previewColumnsLimit = min(30, $highestColumn);
        $previewRows = [];
        for ($rowNumber = 1; $rowNumber <= $previewRowsLimit; $rowNumber++) {
            $previewRow = [];
            for ($columnNumber = 1; $columnNumber <= $previewColumnsLimit; $columnNumber++) {
                $previewRow[] = (string) $sheet->getCell([$columnNumber, $rowNumber])->getFormattedValue();
            }
            $previewRows[] = $previewRow;
        }
        $preview = [
            'sheet' => $sheet->getTitle(),
            'rows' => $previewRows,
            'totalRows' => $sheet->getHighestDataRow(),
            'totalColumns' => Coordinate::columnIndexFromString($sheet->getHighestDataColumn()),
            'truncated' => $highestRow > $previewRowsLimit || $highestColumn > $previewColumnsLimit,
        ];
        $columnDiagnostics = [];
        foreach ($columns as $field => $column) {
            $columnDiagnostics[$field] = $column === null ? null : [
                'column' => Coordinate::stringFromColumnIndex($column),
                'confidence' => $mappingMethod === 'headers'
                    ? 1.0
                    : round($inference['profiles'][$column]['scores'][$field === 'issueDate' ? 'date' : ($field === 'text' ? 'description' : $field)] ?? 0, 3),
            ];
        }
        $resultDiagnostics = $this->diagnostics('xlsx', $characters, $detected, $records, $rejected, $warnings, count(array_filter($records, fn (array $record): bool => ! $record['valid'])));
        $resultDiagnostics['columnInference'] = [
            'method' => $mappingMethod,
            'fields' => $columnDiagnostics,
            'ambiguities' => $ambiguities,
        ];

        return [$records, $resultDiagnostics, $preview];
    }

    public function inferXlsxColumns(Worksheet $sheet): array
    {
        $columnCount = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
        $lastRow = min($sheet->getHighestDataRow(), 1001);
        $profiles = [];
        $referenceData = $this->referenceData();
        $referenceData->diagnostics();
        for ($column = 1; $column <= $columnCount; $column++) {
            $values = [];
            $dateHits = 0;
            for ($row = 1; $row <= $lastRow; $row++) {
                $value = trim((string) $sheet->getCell([$column, $row])->getFormattedValue());
                if ($value === '' || $this->isMissingMarker($value)) {
                    continue;
                }
                $values[] = $value;
                if ($this->xlsxCellDate($sheet, $column, $row) !== null) {
                    $dateHits++;
                }
            }
            $count = count($values);
            if ($count === 0) {
                continue;
            }
            $unique = count(array_unique(array_map('strtoupper', $values)));
            $frequencies = array_count_values(array_map('strtoupper', $values));
            $modeRate = max($frequencies) / $count;
            $rate = static fn (callable $predicate): float => count(array_filter($values, $predicate)) / $count;
            $averageLength = array_sum(array_map(fn (string $value): int => mb_strlen($value, 'UTF-8'), $values)) / $count;
            $upper3Rate = $rate(static fn (string $value): bool => preg_match('/^[A-Z]{3}$/i', $value) === 1);
            $stationRefRate = $rate(fn (string $value): bool => $referenceData->closingStationStatus($value) === 'RECOGNIZED');
            $signRefRate = $rate(fn (string $value): bool => $referenceData->userSignStatus($value) === 'RECOGNIZED');
            $overlappingReferenceRate = $rate(fn (string $value): bool => $referenceData->closingStationStatus($value) === 'RECOGNIZED'
                && $referenceData->userSignStatus($value) === 'RECOGNIZED');
            $signMean = array_sum(array_map($this->closingSignValueScore(...), $values)) / $count;
            $structuredSignRate = $rate(fn (string $value): bool => $this->closingSignValueScore($value) >= 0.9);
            $wordRate = $rate(static fn (string $value): bool => preg_match('/\s/u', $value) === 1);
            $identifierRate = $rate(static fn (string $value): bool => preg_match('/^(?:\d{7}|\d{9})$/', $value) === 1);
            $ataRate = $rate(static fn (string $value): bool => preg_match('/^\d{2}(?:[-.]\d{1,2}){0,2}$/', $value) === 1);
            $aircraftRate = $rate(static fn (string $value): bool => preg_match('/^(?=.{2,10}$)(?=.*\d)[A-Z0-9-]+$/i', $value) === 1);
            $registrationRate = $rate(static fn (string $value): bool => preg_match('/^[A-Z]{1,3}-[A-Z0-9]{3,6}$/i', $value) === 1);
            $uniqueRatio = $unique / $count;
            $signDiversity = min(1.0, $uniqueRatio / 0.08) * (1 - max(0.0, ($uniqueRatio - 0.55) / 0.45));
            $profiles[$column] = [
                'sampleCount' => $count,
                'uniqueCount' => $unique,
                'scores' => [
                    'woNumber' => $this->bounded($identifierRate * 1.12),
                    'date' => $this->bounded(($dateHits / $count) * 1.08),
                    'description' => $this->bounded(($wordRate * 0.48) + (min($averageLength, 80) / 80 * 0.42) + ($uniqueRatio * 0.10) - ($identifierRate * 0.6)),
                    'closingSign' => $this->bounded(($signMean * 0.30) + ($signRefRate * 0.35) + ($structuredSignRate * 0.07) + ($signDiversity * 0.45) + ((1 - $modeRate) * 0.15) - ($upper3Rate * 0.5) - ($overlappingReferenceRate * 0.15)),
                    'closingStation' => $this->bounded(($upper3Rate * 0.58) + ($stationRefRate * 0.34) + (min($uniqueRatio, 0.35) * 0.23) - ($signMean * 0.25) - ($overlappingReferenceRate * 0.15)),
                    'aircraft' => $this->bounded(($aircraftRate * 0.50) + ($modeRate * 0.25) + ($registrationRate * 0.30) - ($identifierRate * 0.8) - (($dateHits / $count) * 0.8)),
                    'ata' => $this->bounded(($ataRate * 0.82) + ((1 - min($uniqueRatio, 1)) * 0.10) - ($identifierRate * 0.8)),
                ],
                'sampleValues' => array_slice($values, 0, 5),
            ];
        }
        $thresholds = ['woNumber' => 0.55, 'date' => 0.72, 'description' => 0.48, 'closingStation' => 0.58, 'aircraft' => 0.46, 'ata' => 0.58, 'closingSign' => 0.50];
        $assignments = array_fill_keys(array_keys($thresholds), null);
        $ambiguities = [];
        $used = [];
        foreach (array_keys($thresholds) as $field) {
            $ranked = [];
            foreach ($profiles as $column => $profile) {
                $ranked[$column] = $profile['scores'][$field];
            }
            arsort($ranked, SORT_NUMERIC);
            $ranked = array_filter($ranked, fn (float $score): bool => $score >= $thresholds[$field]);
            foreach (array_keys($used) as $column) {
                unset($ranked[$column]);
            }
            $columns = array_keys($ranked);
            $best = $columns[0] ?? null;
            $second = $columns[1] ?? null;
            if ($best === null) {
                continue;
            }
            if ($second !== null && ($ranked[$best] - $ranked[$second]) < 0.08) {
                $ambiguities[$field] = array_map(
                    fn (int $candidateColumn): array => ['column' => $candidateColumn, 'score' => round($ranked[$candidateColumn], 3)],
                    array_slice($columns, 0, 3)
                );

                continue;
            }
            $assignments[$field] = $best;
            $used[$best] = true;
        }

        return ['assignments' => $assignments, 'ambiguities' => $ambiguities, 'profiles' => $profiles];
    }

    /**
     * @return array{
     *     row: int|null,
     *     recognized: int,
     *     assignments: array<string, int|null>,
     *     ambiguities: array<string, array<int, int>>
     * }
     */
    private function mapXlsxHeaders(Worksheet $sheet): array
    {
        $fields = [
            'aircraftRegistration', 'woNumber', 'defectId', 'state', 'header', 'text',
            'issueDate', 'issueStation', 'closingDate', 'closingSign', 'closingStation',
            'esignDoc', 'closedUsingDesktop', 'closedUsingAme', 'ata',
        ];
        $highestColumn = min(50, Coordinate::columnIndexFromString($sheet->getHighestDataColumn()));
        $highestRow = min(20, $sheet->getHighestDataRow());
        $best = ['row' => null, 'recognized' => 0, 'assignments' => array_fill_keys($fields, null), 'ambiguities' => []];
        for ($row = 1; $row <= $highestRow; $row++) {
            $columnsByField = [];
            for ($column = 1; $column <= $highestColumn; $column++) {
                $field = $this->standardizedHeaderField((string) $sheet->getCell([$column, $row])->getFormattedValue());
                if ($field !== null) {
                    $columnsByField[$field][] = $column;
                }
            }
            $recognized = array_sum(array_map('count', $columnsByField));
            if ($recognized <= $best['recognized']) {
                continue;
            }
            $best = [
                'row' => $row,
                'recognized' => $recognized,
                'assignments' => array_fill_keys($fields, null),
                'ambiguities' => [],
            ];
            foreach ($columnsByField as $field => $columns) {
                if (count($columns) > 1) {
                    $best['ambiguities'][$field] = $columns;

                    continue;
                }
                $best['assignments'][$field] = $columns[0];
            }
        }

        return $best;
    }

    private function standardizedHeaderField(string $header): ?string
    {
        $label = preg_replace('/[^A-Z0-9]/u', '', mb_strtoupper(trim($header), 'UTF-8')) ?? '';

        return match ($label) {
            'ACREG', 'AIRCRAFTREGISTRATION', 'AIRCRAFT', 'TAIL', 'AC' => 'aircraftRegistration',
            'WONUMBER', 'WORKORDERNUMBER', 'WORKORDERNO', 'WORKORDER', 'WO', 'ITEM' => 'woNumber',
            'DEFECTID' => 'defectId',
            'STATE' => 'state',
            'HEADER' => 'header',
            'TEXT', 'DESCRIPTION', 'DETAILS' => 'text',
            'ISSUEDATE', 'DATE', 'WHEN' => 'issueDate',
            'ISSUESTATION' => 'issueStation',
            'CLOSINGDATE' => 'closingDate',
            'CLOSINGSIGN', 'USERSIGN', 'USERSIGNS', 'LOGGEDBY' => 'closingSign',
            'CLOSINGSTATION', 'STATION', 'LOCATION' => 'closingStation',
            'ESIGNDOC' => 'esignDoc',
            'CLOSEDUSINGDESKTOP' => 'closedUsingDesktop',
            'CLOSEDUSINGAME' => 'closedUsingAme',
            'ATA', 'CHAPTER' => 'ata',
            default => null,
        };
    }

    private function decodeCellText(string $value): string
    {
        $value = preg_replace('/<br\s*\/?>/i', "\n", $value) ?? $value;

        return trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * @param  array<string, string|null>  $values
     * @param  array<int, string>  $reviewReasons
     * @return array<string, mixed>
     */
    private function normalizedRecord(array $values, ?int $page, ?int $row, array $reviewReasons = [], string $sourceText = ''): array
    {
        $identifier = preg_replace('/\s+/u', '', trim((string) ($values['woNumber'] ?? ''))) ?? '';
        $recordType = strlen($identifier) === 7 ? 'Sequence' : 'ELB WO';
        $aircraft = trim((string) ($values['aircraftRegistration'] ?? ''));
        $header = $this->cleanCell((string) ($values['header'] ?? ''));
        $text = $this->cleanCell((string) ($values['text'] ?? ''));
        $description = $this->combinedDescription($header, $text);
        $issueDate = $values['issueDateNormalized'] ?? $this->normalizeDate((string) ($values['issueDate'] ?? ''));
        $closingDate = $values['closingDateNormalized'] ?? $this->normalizeDate((string) ($values['closingDate'] ?? ''));
        $closingSign = trim((string) ($values['closingSign'] ?? ''));
        $closingStation = trim((string) ($values['closingStation'] ?? ''));
        $closingSignAmbiguous = in_array('Ambiguous closingSign column.', $reviewReasons, true);
        $closingStationAmbiguous = in_array('Ambiguous closingStation column.', $reviewReasons, true);
        if ($description === '') {
            $reviewReasons[] = 'Missing HEADER and TEXT descriptions.';
        }

        return [
            'identifier' => $identifier,
            'woNumber' => $identifier,
            'type' => $recordType,
            'recordType' => $recordType,
            'aircraftRegistration' => $aircraft,
            'aircraft' => $aircraft,
            'ac' => $aircraft,
            'defectId' => trim((string) ($values['defectId'] ?? '')),
            'state' => trim((string) ($values['state'] ?? '')),
            'header' => $header,
            'text' => $text,
            'issueDate' => $issueDate,
            'issueDateOriginal' => trim((string) ($values['issueDateOriginal'] ?? $values['issueDate'] ?? '')),
            'issueStation' => trim((string) ($values['issueStation'] ?? '')),
            'closingDate' => $closingDate,
            'closingDateOriginal' => trim((string) ($values['closingDateOriginal'] ?? $values['closingDate'] ?? '')),
            'closingSign' => $closingSign,
            'closingSignReferenceStatus' => $this->referenceData()->userSignStatus($closingSign, $closingSignAmbiguous),
            'closingStation' => $closingStation,
            'closingStationReferenceStatus' => $this->referenceData()->closingStationStatus($closingStation, $closingStationAmbiguous),
            'esignDoc' => trim((string) ($values['esignDoc'] ?? '')),
            'closedUsingDesktop' => trim((string) ($values['closedUsingDesktop'] ?? '')),
            'closedUsingAme' => trim((string) ($values['closedUsingAme'] ?? '')),
            'date' => $issueDate ?? '',
            'ata' => trim((string) ($values['ata'] ?? '')),
            'description' => $description,
            'sourcePage' => $page,
            'sourceRow' => $row,
            'page' => $page,
            'row' => $row,
            'sourceText' => $sourceText,
            'valid' => $reviewReasons === [],
            'reviewReasons' => array_values(array_unique($reviewReasons)),
        ];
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
        if ($normalize($header) === $normalize($text)) {
            return $header;
        }

        return $header."\n".$text;
    }

    private function redactedContext(string $text, string $identifier, int $radius = 2): array
    {
        $lines = preg_split('/\R/u', $text) ?: [];
        $hit = 0;
        foreach ($lines as $index => $line) {
            if (str_contains($line, $identifier)) {
                $hit = $index;
                break;
            }
        }
        $result = [];
        for ($index = max(0, $hit - $radius); $index <= min(count($lines) - 1, $hit + $radius); $index++) {
            $line = $this->cleanCell($lines[$index]);
            $line = preg_replace_callback('/\d{7}|\d{9}/', fn (array $matches): string => $matches[0] === $identifier ? $matches[0] : '[NUMBER]', $line) ?? $line;
            $result[] = mb_substr($line, 0, 180, 'UTF-8');
        }

        return $result;
    }

    private function positionedLines(object $page): array
    {
        $items = [];
        foreach ($page->getDataTm() as $index => $entry) {
            $matrix = $entry[0] ?? [];
            $text = $this->cleanCellPreservingInternalSpacing((string) ($entry[1] ?? ''));
            if ($text === '' || ! isset($matrix[4], $matrix[5])) {
                continue;
            }
            $items[] = ['x' => (float) $matrix[4], 'y' => (float) $matrix[5], 'text' => $text, 'index' => $index];
        }
        usort($items, fn (array $left, array $right): int => abs($left['y'] - $right['y']) > 2.5 ? ($right['y'] <=> $left['y']) : ($left['x'] <=> $right['x']));
        $lines = [];
        foreach ($items as $item) {
            $lineIndex = null;
            foreach ($lines as $index => $line) {
                if (abs($line['y'] - $item['y']) <= 2.5) {
                    $lineIndex = $index;
                    break;
                }
            }
            if ($lineIndex === null) {
                $lines[] = ['y' => $item['y'], 'items' => [$item]];
            } else {
                $lines[$lineIndex]['items'][] = $item;
            }
        }
        usort($lines, fn (array $left, array $right): int => $right['y'] <=> $left['y']);
        foreach ($lines as &$line) {
            usort($line['items'], fn (array $left, array $right): int => $left['x'] <=> $right['x']);
            $line['text'] = $this->cleanCell(implode(' ', array_column($line['items'], 'text')));
        }
        unset($line);

        return $lines;
    }

    private function headerColumns(array $lines): ?array
    {
        foreach ($lines as $lineIndex => $line) {
            $anchors = [];
            foreach ($line['items'] as $item) {
                $label = strtolower(preg_replace('/[^a-z\/]/i', '', $item['text']) ?? '');
                if (preg_match('/^w\/?o$/i', $label)) {
                    $anchors['wo'] = $item['x'];
                } elseif (preg_match('/^a\/?c$/i', $label)) {
                    $anchors['ac'] = $item['x'];
                } elseif ($label === 'date') {
                    $anchors['date'] = $item['x'];
                } elseif ($label === 'ata') {
                    $anchors['ata'] = $item['x'];
                } elseif (str_starts_with($label, 'description')) {
                    $anchors['description'] = $item['x'];
                }
            }
            if (count($anchors) === 5) {
                $ordered = ['wo', 'ac', 'date', 'ata', 'description'];
                foreach ($ordered as $index => $name) {
                    if ($index > 0 && $anchors[$name] <= $anchors[$ordered[$index - 1]]) {
                        continue 2;
                    }
                }
                $descriptionEnd = null;
                $ignoredColumns = 0;
                foreach ($line['items'] as $item) {
                    if ($item['x'] > $anchors['description']) {
                        $ignoredColumns++;
                        if ($descriptionEnd === null || $item['x'] < $descriptionEnd) {
                            $descriptionEnd = $item['x'];
                        }
                    }
                }

                return ['line' => $lineIndex, 'anchors' => $anchors, 'bounds' => [
                    ($anchors['wo'] + $anchors['ac']) / 2,
                    ($anchors['ac'] + $anchors['date']) / 2,
                    ($anchors['date'] + $anchors['ata']) / 2,
                    ($anchors['ata'] + $anchors['description']) / 2,
                    $descriptionEnd === null ? null : ($anchors['description'] + $descriptionEnd) / 2,
                ], 'ignoredColumns' => $ignoredColumns];
            }
        }

        return null;
    }

    private function lineCells(array $line, array $bounds): array
    {
        $cells = array_fill(0, 5, '');
        foreach ($line['items'] as $item) {
            $column = 0;
            while ($column < 4 && $item['x'] >= $bounds[$column]) {
                $column++;
            }
            if ($column === 4 && $bounds[4] !== null && $item['x'] >= $bounds[4]) {
                continue;
            }
            $cells[$column] = $this->cleanCell($cells[$column].' '.$item['text']);
        }

        return $cells;
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @return array{anchors: array<string, float>, ambiguities: array<string, array<int, float>>, headerLineEnd: int}|null
     */
    private function pdfHeaderColumns(array $lines): ?array
    {
        $firstIdentifierLine = null;
        foreach ($lines as $lineIndex => $line) {
            if (preg_match('/(?<!\d)(?:\d{7}|\d{9})(?!\d)/', $line['text']) === 1) {
                $firstIdentifierLine = $lineIndex;
                break;
            }
        }
        $headerLineEnd = $firstIdentifierLine ?? min(count($lines), 12);
        $headerLines = array_slice($lines, 0, max(1, min($headerLineEnd, 20)));
        $candidates = [];
        $addCandidate = static function (string $field, float $x, int $line) use (&$candidates): void {
            $candidates[$field][] = ['x' => $x, 'line' => $line];
        };
        foreach ($headerLines as $lineIndex => $line) {
            $items = $line['items'];
            foreach ($items as $start => $item) {
                for ($end = $start; $end < min(count($items), $start + 3); $end++) {
                    $span = array_slice($items, $start, $end - $start + 1);
                    $field = $this->standardizedHeaderField(implode(' ', array_column($span, 'text')));
                    if ($field !== null) {
                        $addCandidate(
                            $field,
                            ((float) $span[0]['x'] + (float) $span[array_key_last($span)]['x']) / 2,
                            $lineIndex
                        );
                    }
                }
            }
        }

        $xGroups = [];
        foreach ($headerLines as $lineIndex => $line) {
            foreach ($line['items'] as $item) {
                $x = (float) $item['x'];
                $groupIndex = null;
                foreach ($xGroups as $index => $group) {
                    if (abs($group['x'] - $x) <= 8) {
                        $groupIndex = $index;
                        break;
                    }
                }
                if ($groupIndex === null) {
                    $xGroups[] = ['x' => $x, 'items' => []];
                    $groupIndex = array_key_last($xGroups);
                }
                $xGroups[$groupIndex]['items'][] = ['text' => $item['text'], 'line' => $lineIndex];
            }
        }
        foreach ($xGroups as $group) {
            usort($group['items'], static fn (array $left, array $right): int => $left['line'] <=> $right['line']);
            $field = $this->standardizedHeaderField(implode(' ', array_column($group['items'], 'text')));
            if ($field !== null) {
                $addCandidate($field, (float) $group['x'], max(array_column($group['items'], 'line')));
            }
        }
        if (! isset($candidates['woNumber'])) {
            return null;
        }

        $anchors = [];
        $ambiguities = [];
        $resolvedHeaderLineEnd = 0;
        foreach ($candidates as $field => $fieldCandidates) {
            usort($fieldCandidates, static fn (array $left, array $right): int => $left['x'] <=> $right['x']);
            $unique = [];
            foreach ($fieldCandidates as $candidate) {
                $last = array_key_last($unique);
                if ($last !== null && abs($unique[$last]['x'] - $candidate['x']) <= 18) {
                    $unique[$last]['line'] = max($unique[$last]['line'], $candidate['line']);

                    continue;
                }
                $unique[] = $candidate;
            }
            $resolvedHeaderLineEnd = max($resolvedHeaderLineEnd, ...array_column($unique, 'line'));
            if (count($unique) > 1) {
                $ambiguities[$field] = array_column($unique, 'x');

                continue;
            }
            $anchors[$field] = $unique[0]['x'];
        }

        return [
            'anchors' => $anchors,
            'ambiguities' => $ambiguities,
            'headerLineEnd' => $resolvedHeaderLineEnd,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>, 2: array<int, array<string, mixed>>, 3: array<string, mixed>}|null
     */
    private function parseStandardLayoutPage(array $lines, int $page): ?array
    {
        $header = $this->pdfHeaderColumns($lines);
        if ($header === null) {
            return null;
        }
        if (isset($header['ambiguities']['woNumber'])) {
            return [[], [], [['page' => $page, 'row' => null, 'reason' => 'The WO_NUMBER column is ambiguous.']], [
                'mode' => 'standard-header-ambiguous',
                'ambiguities' => $header['ambiguities'],
            ]];
        }
        $ordered = $header['anchors'];
        asort($ordered, SORT_NUMERIC);
        $fields = array_keys($ordered);
        $positions = array_values($ordered);
        $bounds = [];
        for ($index = 0; $index < count($positions) - 1; $index++) {
            $bounds[] = ($positions[$index] + $positions[$index + 1]) / 2;
        }
        $successful = $partial = $rejected = [];
        $current = null;
        $appendCells = function (array $line, bool $continuation = false) use ($fields, $bounds): array {
            $cells = array_fill_keys($fields, '');
            foreach ($line['items'] as $item) {
                $column = 0;
                while ($column < count($bounds) && $item['x'] >= $bounds[$column]) {
                    $column++;
                }
                $field = $fields[$column] ?? null;
                if ($field === null) {
                    continue;
                }
                $separator = $continuation && in_array($field, ['header', 'text'], true) ? "\n" : ' ';
                $cellValue = $cells[$field].$separator.$item['text'];
                $cells[$field] = in_array($field, ['closingSign', 'closingStation'], true)
                    ? $this->cleanCellPreservingInternalSpacing($cellValue)
                    : $this->cleanCell($cellValue);
            }

            return $cells;
        };
        $finish = function (array $raw) use (&$successful, &$partial, $page, $header): void {
            $values = $raw['cells'];
            $values['issueDateOriginal'] = $values['issueDate'] ?? '';
            $values['closingDateOriginal'] = $values['closingDate'] ?? '';
            $values['issueDateNormalized'] = $this->normalizeDate((string) $values['issueDateOriginal']);
            $values['closingDateNormalized'] = $this->normalizeDate((string) $values['closingDateOriginal']);
            $reviewReasons = array_map(
                static fn (string $field): string => "Ambiguous {$field} column.",
                array_keys($header['ambiguities'])
            );
            $record = $this->normalizedRecord($values, $page, $raw['row'], $reviewReasons, implode("\n", $raw['source']));
            if ($record['valid']) {
                $successful[] = $record;
            } else {
                $partial[] = $record;
            }
        };
        foreach ($lines as $lineIndex => $line) {
            if ($lineIndex <= $header['headerLineEnd']) {
                continue;
            }
            $cells = $appendCells($line);
            if ($this->standardizedHeaderField((string) ($cells['woNumber'] ?? '')) === 'woNumber') {
                continue;
            }
            $identifier = preg_replace('/\s+/u', '', (string) ($cells['woNumber'] ?? '')) ?? '';
            if (preg_match('/^(?:\d{7}|\d{9})$/', $identifier) === 1) {
                if ($current !== null) {
                    $finish($current);
                }
                $cells['woNumber'] = $identifier;
                $current = ['cells' => $cells, 'source' => [$line['text']], 'row' => $lineIndex + 1];

                continue;
            }
            if ($current === null) {
                continue;
            }
            if ($identifier !== '' && preg_match('/\d{7}|\d{9}/', $identifier) === 1) {
                $finish($current);
                $rejected[] = ['page' => $page, 'row' => $lineIndex + 1, 'reason' => 'Ambiguous WO_NUMBER content; record boundary was not inferred.'];
                $current = null;

                continue;
            }
            foreach ($cells as $field => $value) {
                if ($value !== '') {
                    $separator = in_array($field, ['header', 'text'], true) ? "\n" : ' ';
                    $cellValue = $current['cells'][$field].$separator.$value;
                    $current['cells'][$field] = in_array($field, ['closingSign', 'closingStation'], true)
                        ? $this->cleanCellPreservingInternalSpacing($cellValue)
                        : $this->cleanCell($cellValue);
                }
            }
            $current['source'][] = $line['text'];
        }
        if ($current !== null) {
            $finish($current);
        }

        return [$successful, $partial, $rejected, [
            'mode' => 'standard-headers',
            'ambiguities' => $header['ambiguities'],
        ]];
    }

    private function finishLayoutRecord(array $raw, int $page, array &$successful, array &$partial, array &$rejected): void
    {
        $identifier = preg_replace('/\s+/u', '', $raw['cells'][0]);
        if (! preg_match('/^(\d{7}|\d{9})$/', $identifier)) {
            $rejected[] = ['page' => $page, 'row' => $raw['row'], 'reason' => 'Missing W/O identifier or column alignment failure.'];

            return;
        }
        $dateRaw = $this->cleanCell($raw['cells'][2]);
        $date = $this->normalizeDate($dateRaw);
        $reasons = [];
        if ($date === null && $dateRaw !== '') {
            $reasons[] = 'Invalid issue date.';
        }
        $record = $this->normalizedRecord([
            'woNumber' => $identifier,
            'aircraftRegistration' => $this->cleanCell($raw['cells'][1]),
            'issueDate' => $dateRaw,
            'issueDateOriginal' => $dateRaw,
            'issueDateNormalized' => $date,
            'text' => $this->cleanCell($raw['cells'][4]),
            'ata' => $this->cleanCell($raw['cells'][3]),
        ], $page, $raw['row'], $reasons, trim(implode("\n", $raw['source'])));
        if ($record['valid']) {
            $successful[] = $record;
        } else {
            $partial[] = $record;
        }
    }

    private function parseContentInferredPage(object $pageObject, int $page): array
    {
        $lines = $this->positionedLines($pageObject);
        $anchorIndexes = [];
        foreach ($lines as $index => $line) {
            if (preg_match('/(?<!\d)(?:\d{7}|\d{9})(?!\d)/', $line['text'])) {
                $anchorIndexes[] = $index;
            }
        }
        if (count($anchorIndexes) < 2) {
            return [[], [], [], ['mode' => 'content-inference-insufficient']];
        }
        $xPositions = [];
        foreach ($anchorIndexes as $index) {
            foreach ($lines[$index]['items'] as $item) {
                $xPositions[] = (float) $item['x'];
            }
        }
        sort($xPositions, SORT_NUMERIC);
        $clusters = [];
        foreach ($xPositions as $position) {
            $last = array_key_last($clusters);
            if ($last === null || abs($position - $clusters[$last]['mean']) > 12.0) {
                $clusters[] = ['mean' => $position, 'values' => [$position]];
            } else {
                $clusters[$last]['values'][] = $position;
                $clusters[$last]['mean'] = array_sum($clusters[$last]['values']) / count($clusters[$last]['values']);
            }
        }
        if (count($clusters) < 3) {
            return [[], [], [], ['mode' => 'content-inference-insufficient']];
        }
        $means = array_column($clusters, 'mean');
        $rawRows = [];
        foreach ($anchorIndexes as $offset => $start) {
            $end = ($anchorIndexes[$offset + 1] ?? count($lines)) - 1;
            $cells = array_fill(0, count($means), '');
            for ($lineIndex = $start; $lineIndex <= $end; $lineIndex++) {
                foreach ($lines[$lineIndex]['items'] as $item) {
                    $distances = array_map(fn (float $mean): float => abs($item['x'] - $mean), $means);
                    $column = array_search(min($distances), $distances, true);
                    $cellValue = $cells[$column].($lineIndex === $start ? ' ' : "\n").$item['text'];
                    $cells[$column] = $this->cleanCellPreservingInternalSpacing($cellValue);
                }
            }
            $rawRows[] = ['line' => $start + 1, 'cells' => $cells, 'source' => $lines[$start]['text']];
        }
        $syntheticWorkbook = new Spreadsheet;
        $synthetic = $syntheticWorkbook->getActiveSheet();
        foreach ($rawRows as $rowIndex => $raw) {
            foreach ($raw['cells'] as $column => $value) {
                $synthetic->setCellValue([$column + 1, $rowIndex + 1], $value);
            }
        }
        $inference = $this->inferXlsxColumns($synthetic);
        $columns = $inference['assignments'];
        if ($columns['woNumber'] === null || $columns['description'] === null) {
            return [[], [], [['page' => $page, 'row' => null, 'reason' => 'Content-based PDF columns were missing or ambiguous.']], ['mode' => 'content-inference-ambiguous', 'ambiguities' => $inference['ambiguities']]];
        }
        $successful = $partial = $rejected = [];
        foreach ($rawRows as $raw) {
            $at = function (?int $column) use ($raw, $columns): string {
                if ($column === null) {
                    return '';
                }
                $value = $raw['cells'][$column - 1] ?? '';

                return in_array($column, [$columns['closingSign'], $columns['closingStation']], true)
                    ? $this->cleanCellPreservingInternalSpacing($value)
                    : $this->cleanCell($value);
            };
            $identifier = preg_replace('/\s+/u', '', $at($columns['woNumber']));
            if (! preg_match('/^(?:\d{7}|\d{9})$/', $identifier)) {
                $rejected[] = ['page' => $page, 'row' => $raw['line'], 'reason' => 'Inferred W/O value was invalid.'];

                continue;
            }
            $dateRaw = $at($columns['date']);
            $date = $this->normalizeDate($dateRaw);
            $reasons = [];
            if ($date === null && $dateRaw !== '') {
                $reasons[] = 'Invalid issue date.';
            }
            foreach (array_keys($inference['ambiguities']) as $field) {
                $reasons[] = "Ambiguous {$field} column.";
            }
            $aircraft = $at($columns['aircraft']);
            $record = $this->normalizedRecord([
                'woNumber' => $identifier,
                'aircraftRegistration' => $aircraft,
                'issueDate' => $dateRaw,
                'issueDateOriginal' => $dateRaw,
                'issueDateNormalized' => $date,
                'text' => $at($columns['description']),
                'closingSign' => $at($columns['closingSign']),
                'closingStation' => $at($columns['closingStation']),
                'ata' => $at($columns['ata']),
            ], $page, $raw['line'], $reasons, $raw['source']);
            if ($record['valid']) {
                $successful[] = $record;
            } else {
                $partial[] = $record;
            }
        }

        return [$successful, $partial, $rejected, ['mode' => 'content-inferred', 'ambiguities' => $inference['ambiguities']]];
    }

    private function parseLayoutPage(object $pageObject, string $text, int $page): array
    {
        $standard = $this->parseStandardLayoutPage($this->positionedLines($pageObject), $page);
        if ($standard !== null) {
            return $standard;
        }
        [$inferred, $inferredPartial, $inferredRejected, $inferredInfo] = $this->parseContentInferredPage($pageObject, $page);
        if ($inferred !== [] || $inferredPartial !== []) {
            return [$inferred, $inferredPartial, $inferredRejected, $inferredInfo];
        }
        $lines = $this->positionedLines($pageObject);
        $header = $this->headerColumns($lines);
        if ($header === null) {
            return [[], [], [['page' => $page, 'row' => null, 'reason' => 'Table header/column alignment not found.']], ['mode' => 'text-order-ambiguous']];
        }
        $successful = $partial = $rejected = [];
        $current = null;
        foreach ($lines as $lineIndex => $line) {
            $cells = $this->lineCells($line, $header['bounds']);
            $compactWo = preg_replace('/\s+/u', '', $cells[0]);
            $isHeader = preg_match('/w\s*\/?\s*o/i', $line['text']) && preg_match('/description/i', $line['text']);
            if ($isHeader) {
                continue;
            }
            $isIdentifier = preg_match('/^(\d{7}|\d{9})$/', $compactWo) === 1;
            if ($isIdentifier) {
                if ($current !== null) {
                    $this->finishLayoutRecord($current, $page, $successful, $partial, $rejected);
                }
                $current = ['cells' => $cells, 'source' => [$line['text']], 'row' => $lineIndex + 1];
            } elseif ($current !== null) {
                if ($cells[0] !== '' && preg_match('/\d{7}|\d{9}/', $cells[0])) {
                    $this->finishLayoutRecord($current, $page, $successful, $partial, $rejected);
                    $rejected[] = ['page' => $page, 'row' => $lineIndex + 1, 'reason' => 'Ambiguous W/O column content; record boundary not inferred.'];
                    $current = null;

                    continue;
                }
                foreach ($cells as $column => $cell) {
                    if ($cell !== '') {
                        $current['cells'][$column] = $this->cleanCell($current['cells'][$column].($column === 4 ? "\n" : ' ').$cell);
                    }
                }
                $current['source'][] = $line['text'];
            }
        }
        if ($current !== null) {
            $this->finishLayoutRecord($current, $page, $successful, $partial, $rejected);
        }

        return [$successful, $partial, $rejected, ['mode' => 'positioned', 'headerLine' => $header['line'] + 1, 'ignoredColumns' => $header['ignoredColumns']]];
    }

    private function parseTextOrderPage(string $text, int $page): array
    {
        $datePattern = '(?:\d{4}-\d{1,2}-\d{1,2}|\d{1,2}[\/.-]\d{1,2}[\/.-]\d{2,4}|\d{1,2}[-.]?[A-Za-z]{3}[-.]?\d{2,4})';
        $identifierPattern = '(?:\d{7}|\d{9})';
        $pattern = '/(?<!\d)(?<identifier>'.$identifierPattern.')(?!\d)\s+'
            .'(?<ac>\S+)\s+(?<date>'.$datePattern.')\s+(?<ata>\S+)\s+'
            .'(?<description>.+?)(?=\s+'.$identifierPattern.'\s+\S+\s+'.$datePattern.'\s+|\z)/isu';
        preg_match_all($pattern, $text, $matches, PREG_SET_ORDER);
        $records = [];
        $rejected = [];
        foreach ($matches as $index => $match) {
            $date = $this->normalizeDate($this->cleanCell($match['date']));
            $description = $this->cleanCell(preg_replace('/\s+/u', ' ', $match['description']) ?? $match['description']);
            if ($date === null || $description === '') {
                $rejected[] = ['page' => $page, 'row' => $index + 1, 'reason' => 'Text-order fallback found a row with an invalid date or empty description.'];

                continue;
            }
            $identifier = $match['identifier'];
            $records[] = $this->normalizedRecord([
                'woNumber' => $identifier,
                'aircraftRegistration' => $this->cleanCell($match['ac']),
                'issueDate' => $match['date'],
                'issueDateOriginal' => $match['date'],
                'issueDateNormalized' => $date,
                'text' => $description,
                'ata' => $this->cleanCell($match['ata']),
            ], $page, $index + 1, [], $this->cleanCell($match[0]));
        }

        return [$records, $rejected];
    }

    private function splitMetadataRows(object $page): array
    {
        $rows = [];
        foreach ($this->positionedLines($page) as $lineIndex => $line) {
            $items = array_values(array_filter(array_column($line['items'], 'text'), static fn (string $value): bool => $value !== ''));
            if (count($items) !== 4) {
                continue;
            }
            $identifier = preg_replace('/\s+/u', '', $items[0]);
            if (! preg_match('/^(\d{7}|\d{9})$/', $identifier)) {
                continue;
            }
            $date = $this->normalizeDate($items[2]);
            if ($date === null) {
                continue;
            }
            $rows[] = [
                'identifier' => $identifier,
                'ac' => $this->cleanCell($items[1]),
                'date' => $date,
                'ata' => $this->cleanCell($items[3]),
                'row' => $lineIndex + 1,
                'sourceText' => $line['text'],
            ];
        }

        return $rows;
    }

    private function splitDescriptionRows(object $page): array
    {
        $rows = [];
        foreach ($page->getDataTm() as $entry) {
            $text = (string) ($entry[1] ?? '');
            if (strcasecmp(trim(strip_tags($text)), 'Description') === 0) {
                continue;
            }
            $text = preg_replace('/<br\s*\/?>/i', "\n", $text) ?? $text;
            $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $rows[] = trim(preg_replace('/[ \t]+/u', ' ', $text) ?? $text);
        }

        return $rows;
    }

    private function parseSplitLayoutDocument(array $pages): array
    {
        $metadataPages = [];
        foreach ($pages as $pageIndex => $page) {
            $rows = $this->splitMetadataRows($page);
            if ($rows === []) {
                break;
            }
            $metadataPages[] = ['page' => $pageIndex + 1, 'rows' => $rows];
        }
        if ($metadataPages === []) {
            return [[], []];
        }
        $records = [];
        $rejected = [];
        $descriptionStart = count($metadataPages);
        foreach ($metadataPages as $offset => $metadataPage) {
            $descriptionPage = $pages[$descriptionStart + $offset] ?? null;
            if ($descriptionPage === null) {
                return [[], []];
            }
            $descriptions = $this->splitDescriptionRows($descriptionPage);
            if (count($descriptions) !== count($metadataPage['rows'])) {
                return [[], []];
            }
            foreach ($metadataPage['rows'] as $rowIndex => $row) {
                $description = $descriptions[$rowIndex];
                if ($description === '') {
                    $rejected[] = ['page' => $metadataPage['page'], 'row' => $row['row'], 'reason' => 'Missing description on the paired split-layout page.'];

                    continue;
                }
                $identifier = $row['identifier'];
                $records[] = $this->normalizedRecord([
                    'woNumber' => $identifier,
                    'aircraftRegistration' => $row['ac'],
                    'issueDate' => $row['date'],
                    'issueDateOriginal' => $row['date'],
                    'issueDateNormalized' => $row['date'],
                    'text' => $description,
                    'ata' => $row['ata'],
                ], $metadataPage['page'], $row['row'], [], $row['sourceText']."\n".$description);
            }
        }

        return [$records, $rejected];
    }

    private function diagnostics(string $fileType, int $characters, int $detected, array $records, array $rejected, array $warnings = [], int $partialRows = 0, array $development = []): array
    {
        return [
            'fileType' => $fileType,
            'characters' => $characters,
            'detectedIdentifiers' => $detected,
            'parsedRows' => count($records),
            'successfulRows' => count($records) - $partialRows,
            'partialRows' => $partialRows,
            'rejectedRows' => count($rejected),
            'sampleRejected' => array_slice($rejected, 0, 5),
            'warnings' => array_slice($warnings, 0, 10),
            'development' => $development,
            'referenceData' => $this->referenceData()->diagnostics(),
        ];
    }

    private function normalizeDate(string $value): ?string
    {
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y', 'm/d/Y', 'm-d-Y', 'n/j/Y', 'n-j-Y', 'd/m/y', 'd-m-y', 'n/j/y', 'n-j-y', 'd.M.Y', 'd-M-Y', 'd-M-y', 'M d, Y', 'd M Y', 'd M y'] as $format) {
            $date = DateTimeImmutable::createFromFormat('!'.$format, $value);
            if ($date instanceof DateTimeImmutable && $date->format($format) === $value) {
                return $date->format('Y-m-d');
            }
        }

        return null;
    }

    private function cleanCell(string $value): string
    {
        return trim(preg_replace('/[ \t]+/u', ' ', str_replace("\xC2\xA0", ' ', $value)) ?? $value);
    }

    private function cleanCellPreservingInternalSpacing(string $value): string
    {
        return trim(str_replace("\xC2\xA0", ' ', $value));
    }

    private function xlsxCellDate(Worksheet $sheet, int $column, int $row): ?string
    {
        $cell = $sheet->getCell([$column, $row]);
        $formatted = trim((string) $cell->getFormattedValue());
        $date = $this->normalizeDate($formatted);
        if ($date !== null) {
            return $date;
        }
        $raw = $cell->getValue();
        if (is_numeric($raw) && (float) $raw >= 20000 && (float) $raw <= 80000) {
            return Date::excelToDateTimeObject((float) $raw)->format('Y-m-d');
        }

        return null;
    }

    private function referenceData(): WorkOrderReferenceService
    {
        return $this->referenceData ??= new WorkOrderReferenceService;
    }

    private function isMissingMarker(string $value): bool
    {
        return preg_match('/^(?:N\/?A|NA|NIL|NONE|NULL|UNKNOWN|YES|NO|Y|N|-|—)$/i', trim($value)) === 1;
    }

    private function closingSignValueScore(string $value): float
    {
        $value = trim($value);
        $upper = mb_strtoupper($value, 'UTF-8');
        $length = mb_strlen($value, 'UTF-8');
        if ($this->referenceData()->userSignStatus($value) === 'RECOGNIZED') {
            return 1.0;
        }
        if ($length < 4 || $length > 48 || $this->isMissingMarker($value)) {
            return 0.0;
        }
        if (! preg_match('/^[A-Z0-9+*_.\-\s]+$/u', $upper) || ! preg_match('/[A-Z]/u', $upper)) {
            return 0.0;
        }
        if (preg_match('/^\d{7}$|^\d{9}$/', $upper) || $this->normalizeDate($upper) !== null) {
            return 0.0;
        }
        if (preg_match('/[0-9+*_.-]/', $upper)) {
            return 1.0;
        }

        return preg_match('/^[A-Z]{4,12}$/', $upper) ? 0.80 : 0.0;
    }

    private function bounded(float $value): float
    {
        return max(0.0, min(1.0, $value));
    }
}
