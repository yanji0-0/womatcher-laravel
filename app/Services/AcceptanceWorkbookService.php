<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use RuntimeException;
use Throwable;
use ZipArchive;

class AcceptanceWorkbookService
{
    public function __construct(private AcceptanceMappingService $mappingService) {}

    /** @return array<string, mixed> */
    public function store(UploadedFile $file, int $userId): array
    {
        $this->cleanupExpired();
        $identifier = (string) Str::uuid();
        $storagePath = "acceptance/{$userId}/{$identifier}.xlsx";
        $stored = Storage::disk('local')->putFileAs("acceptance/{$userId}", $file, "{$identifier}.xlsx");
        if ($stored === false) {
            throw new RuntimeException('The workbook could not be stored securely.');
        }

        try {
            $absolutePath = Storage::disk('local')->path($storagePath);
            $this->assertSafeArchive($absolutePath);
            $reader = IOFactory::createReaderForFile($absolutePath);
            $reader->setReadDataOnly(true);
            $worksheetInfo = $reader->listWorksheetInfo($absolutePath);
            if ($worksheetInfo === [] || count($worksheetInfo) > config('acceptance.max_worksheets')) {
                throw new InvalidArgumentException('The workbook has no usable worksheets or exceeds the worksheet limit.');
            }

            $reader->setReadFilter(new class implements IReadFilter
            {
                public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                {
                    return $row === 1;
                }
            });
            $metadataWorkbook = $reader->load($absolutePath);
            $visibility = [];
            foreach ($metadataWorkbook->getAllSheets() as $sheet) {
                $visibility[$sheet->getTitle()] = $sheet->getSheetState();
            }
            $metadataWorkbook->disconnectWorksheets();
            unset($metadataWorkbook);

            $worksheets = [];
            foreach ($worksheetInfo as $index => $info) {
                if (($info['totalRows'] ?? 0) > config('acceptance.max_rows') || ($info['totalColumns'] ?? 0) > config('acceptance.max_columns')) {
                    throw new InvalidArgumentException('A worksheet exceeds the configured row or column limit.');
                }
                $worksheets[] = [
                    'id' => "sheet-{$index}",
                    'name' => (string) $info['worksheetName'],
                    'rows' => (int) ($info['totalRows'] ?? 0),
                    'columns' => (int) ($info['totalColumns'] ?? 0),
                    'visibility' => $visibility[(string) $info['worksheetName']] ?? 'visible',
                ];
            }

            return [
                'id' => $identifier,
                'owner_id' => $userId,
                'original_name' => $file->getClientOriginalName(),
                'size' => $file->getSize(),
                'storage_path' => $storagePath,
                'created_at' => now()->toIso8601String(),
                'expires_at' => now()->addMinutes(config('acceptance.temporary_ttl_minutes'))->toIso8601String(),
                'worksheets' => $worksheets,
            ];
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($storagePath);
            if ($exception instanceof InvalidArgumentException) {
                throw $exception;
            }
            report($exception);
            throw new InvalidArgumentException('The workbook is corrupted, encrypted, or could not be read.');
        }
    }

    /** @param array<string, mixed> $workbook @return array<string, mixed> */
    public function inspect(array $workbook, string $worksheetId, string $role, ?int $headerRow = null): array
    {
        $this->assertAvailable($workbook);
        $worksheet = collect($workbook['worksheets'])->firstWhere('id', $worksheetId);
        if (! is_array($worksheet)) {
            throw new InvalidArgumentException('The selected worksheet is not available.');
        }

        $scanLimit = config('acceptance.header_scan_rows');
        $selectedHeaderRow = $headerRow ?? 0;
        if ($selectedHeaderRow < 0 || $selectedHeaderRow > (int) $worksheet['rows']) {
            throw new InvalidArgumentException('The selected header row is outside the worksheet.');
        }
        $readThrough = min((int) $worksheet['rows'], max($scanLimit, $selectedHeaderRow) + config('acceptance.sample_rows'));
        $reader = IOFactory::createReaderForFile(Storage::disk('local')->path($workbook['storage_path']));
        $reader->setReadDataOnly(true);
        $reader->setReadEmptyCells(false);
        $reader->setLoadSheetsOnly([$worksheet['name']]);
        $reader->setReadFilter(new class($readThrough) implements IReadFilter
        {
            public function __construct(private int $lastRow) {}

            public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
            {
                return $row <= $this->lastRow;
            }
        });
        $spreadsheet = $reader->load(Storage::disk('local')->path($workbook['storage_path']));
        try {
            $sheet = $spreadsheet->getSheetByName($worksheet['name']);
            if ($sheet === null) {
                throw new InvalidArgumentException('The selected worksheet could not be loaded.');
            }
            $rows = [];
            $maxColumn = min((int) $worksheet['columns'], config('acceptance.max_columns'));
            for ($row = 1; $row <= $readThrough; $row++) {
                $values = [];
                for ($column = 1; $column <= $maxColumn; $column++) {
                    $cell = $sheet->getCell([$column, $row]);
                    $value = $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();
                    $values[Coordinate::stringFromColumnIndex($column)] = $this->safeValue($value);
                }
                $rows[$row] = $values;
            }
            $candidateRows = $this->candidateHeaderRows($rows, $role);
            if ($selectedHeaderRow === 0 && count($candidateRows) === 1) {
                $selectedHeaderRow = $candidateRows[0];
            }
            $columns = $selectedHeaderRow > 0 ? $this->columns($rows[$selectedHeaderRow] ?? [], $maxColumn) : [];
            $suggestions = $this->mappingService->suggest($role, $columns);
            $samples = [];
            if ($selectedHeaderRow > 0) {
                for ($row = $selectedHeaderRow + 1; $row <= min($readThrough, $selectedHeaderRow + config('acceptance.sample_rows')); $row++) {
                    $samples[] = ['row' => $row, 'values' => $rows[$row] ?? []];
                }
            }

            return [
                'workbook_id' => $workbook['id'], 'worksheet' => $worksheet,
                'candidate_header_rows' => $candidateRows, 'header_row' => $selectedHeaderRow ?: null,
                'columns' => $columns, 'samples' => $samples,
                'suggested_mappings' => $suggestions['mappings'], 'ambiguous_mappings' => $suggestions['ambiguous'],
                'warnings' => $selectedHeaderRow === 0 ? ['Select the worksheet header row to continue.'] : [],
            ];
        } finally {
            $spreadsheet->disconnectWorksheets();
            unset($spreadsheet);
        }
    }

    /** @param array<string, mixed> $workbook */
    public function delete(array $workbook): void
    {
        Storage::disk('local')->delete((string) $workbook['storage_path']);
    }

    public function cleanupExpired(): void
    {
        $cutoff = now()->subMinutes(config('acceptance.temporary_ttl_minutes'))->getTimestamp();
        foreach (array_slice(Storage::disk('local')->allFiles('acceptance'), 0, 100) as $path) {
            if (Storage::disk('local')->lastModified($path) < $cutoff) {
                Storage::disk('local')->delete($path);
            }
        }
    }

    /** @param array<string, mixed> $workbook */
    public function assertAvailable(array $workbook): void
    {
        if (now()->greaterThanOrEqualTo($workbook['expires_at']) || ! Storage::disk('local')->exists($workbook['storage_path'])) {
            throw new InvalidArgumentException('This temporary workbook has expired. Upload it again.');
        }
    }

    /** @param array<int, array<string, string>> $rows @return array<int, int> */
    private function candidateHeaderRows(array $rows, string $role): array
    {
        $candidates = [];
        foreach (array_slice($rows, 0, config('acceptance.header_scan_rows'), true) as $number => $values) {
            $columns = $this->columns($values, count($values));
            $suggestion = $this->mappingService->suggest($role, $columns);
            $mapped = count(array_filter($suggestion['mappings']));
            if ($mapped >= 2 && $suggestion['ambiguous'] === []) {
                $candidates[$number] = $mapped;
            }
        }
        if ($candidates === []) {
            return [];
        }
        $highest = max($candidates);

        return array_map('intval', array_keys(array_filter($candidates, fn (int $score): bool => $score === $highest)));
    }

    /** @param array<string, string> $headers @return array<int, array{reference: string, header: string, label: string}> */
    private function columns(array $headers, int $maxColumn): array
    {
        $columns = [];
        for ($index = 1; $index <= $maxColumn; $index++) {
            $reference = Coordinate::stringFromColumnIndex($index);
            $header = trim((string) ($headers[$reference] ?? ''));
            $columns[] = ['reference' => $reference, 'header' => $header, 'label' => $reference.' — '.($header !== '' ? $header : 'Unnamed column')];
        }

        return $columns;
    }

    private function safeValue(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        return mb_substr(is_scalar($value) ? (string) $value : '', 0, 500);
    }

    private function assertSafeArchive(string $path): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new InvalidArgumentException('The uploaded file is not a readable XLSX workbook.');
        }
        try {
            if ($zip->numFiles > config('acceptance.max_archive_entries')) {
                throw new InvalidArgumentException('The workbook archive contains too many entries.');
            }
            $uncompressed = 0;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $uncompressed += (int) ($zip->statIndex($index)['size'] ?? 0);
                if ($uncompressed > config('acceptance.max_uncompressed_bytes')) {
                    throw new InvalidArgumentException('The workbook expands beyond the configured inspection limit.');
                }
            }
        } finally {
            $zip->close();
        }
    }
}
