<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PDO;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use RuntimeException;

class AcceptanceDatasetService
{
    public function __construct(private AcceptanceNormalizationService $normalizer, private AcceptanceMappingService $mappingService, private AcceptanceDatasetLock $lifecycleLock) {}

    /** @param array<string,mixed> $configuration @param array<string,array<string,mixed>> $workbooks @return array<string,mixed> */
    public function extract(array $configuration, array $workbooks, int $userId): array
    {
        $identifier = (string) Str::uuid();
        $relativePath = "acceptance-datasets/{$userId}/{$identifier}.sqlite";
        Storage::disk('local')->makeDirectory("acceptance-datasets/{$userId}");
        $path = Storage::disk('local')->path($relativePath);
        $startedAt = microtime(true);
        try {
            foreach (['aim', 'etl'] as $role) {
                $workbook = collect($workbooks)->first(fn (array $item): bool => $item['id'] === $configuration[$role]['workbook_id'] && $item['owner_id'] === $userId);
                if (! is_array($workbook)) {
                    throw new InvalidArgumentException('The validated workbook configuration is stale. Upload and validate it again.');
                }
                $this->assertSupportedWorkload($configuration[$role], $workbook);
            }
            $database = $this->createDatabase($path);
            $summaries = [];
            foreach (['aim', 'etl'] as $role) {
                $workbook = collect($workbooks)->first(fn (array $item): bool => $item['id'] === $configuration[$role]['workbook_id'] && $item['owner_id'] === $userId);
                if (! is_array($workbook)) {
                    throw new InvalidArgumentException('The validated workbook configuration is stale. Upload and validate it again.');
                }
                $summaries[$role] = $this->extractRole($database, $identifier, $role, $configuration[$role], $workbook, $startedAt);
            }
            $this->flagDuplicates($database);
            foreach (['aim', 'etl'] as $role) {
                $summaries[$role] = $this->summary($database, $role, $summaries[$role]['blank_rows']);
            }
            $database = null;

            return ['id' => $identifier, 'owner_id' => $userId, 'storage_path' => $relativePath, 'source_revision' => hash('sha256', json_encode([$configuration, array_column($workbooks, 'id')], JSON_THROW_ON_ERROR)), 'created_at' => now()->toIso8601String(), 'expires_at' => now()->addMinutes(config('acceptance.dataset_ttl_minutes'))->toIso8601String(), 'summaries' => $summaries, 'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000), 'peak_memory_bytes' => memory_get_peak_usage(true)];
        } catch (\Throwable $exception) {
            $database = null;
            gc_collect_cycles();
            Storage::disk('local')->delete([$relativePath, $relativePath.'-journal', $relativePath.'-wal', $relativePath.'-shm']);
            throw $exception;
        }
    }

    /** @param array<string,mixed> $dataset @return array<string,mixed> */
    public function records(array $dataset, string $role, int $page, string $search, string $status, string $duplicate): array
    {
        $database = $this->database($dataset);
        $where = ['role = :role'];
        $parameters = [':role' => $role];
        if ($search !== '') {
            $where[] = '(original_json LIKE :search OR normalized_flight LIKE :search OR normalized_aircraft LIKE :search OR normalized_date LIKE :search)';
            $parameters[':search'] = '%'.$search.'%';
        }
        if (in_array($status, ['valid', 'warning', 'invalid'], true)) {
            $where[] = 'status = :status';
            $parameters[':status'] = $status;
        }
        if (in_array($duplicate, ['yes', 'no'], true)) {
            $where[] = 'is_duplicate = :duplicate';
            $parameters[':duplicate'] = $duplicate === 'yes' ? 1 : 0;
        }
        $clause = implode(' AND ', $where);
        $size = config('acceptance.preview_page_size');
        $count = $database->prepare("SELECT COUNT(*) FROM records WHERE {$clause}");
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();
        $query = $database->prepare("SELECT record_id, source_json, original_json, normalized_json, validation_json, is_duplicate, duplicate_group FROM records WHERE {$clause} ORDER BY row_number LIMIT :limit OFFSET :offset");
        foreach ($parameters as $key => $value) {
            $query->bindValue($key, $value);
        }
        $query->bindValue(':limit', $size, PDO::PARAM_INT);
        $query->bindValue(':offset', max(0, ($page - 1) * $size), PDO::PARAM_INT);
        $query->execute();

        return ['data' => array_map($this->decodeRow(...), $query->fetchAll()), 'page' => $page, 'per_page' => $size, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $size))];
    }

    /** @param array<string,mixed> $dataset @return array<string,mixed>|null */
    public function record(array $dataset, string $recordId): ?array
    {
        $query = $this->database($dataset)->prepare('SELECT record_id, source_json, original_json, normalized_json, validation_json, cell_metadata_json, is_duplicate, duplicate_group FROM records WHERE record_id = :id');
        $query->execute([':id' => $recordId]);
        $row = $query->fetch();

        return is_array($row) ? $this->decodeRow($row) : null;
    }

    /** @param array<string,mixed> $dataset */
    public function delete(array $dataset): void
    {
        $this->lifecycleLock->exclusive($dataset, function () use ($dataset): void {
            Storage::disk('local')->delete([$dataset['storage_path'], $dataset['storage_path'].'-journal', $dataset['storage_path'].'-wal', $dataset['storage_path'].'-shm']);
        });
    }

    /** @param array<string,mixed> $dataset */
    public function deleteUnlocked(array $dataset): void
    {
        Storage::disk('local')->delete([$dataset['storage_path'], $dataset['storage_path'].'-journal', $dataset['storage_path'].'-wal', $dataset['storage_path'].'-shm']);
    }

    private function createDatabase(string $path): PDO
    {
        $database = new PDO('sqlite:'.$path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $database->exec('PRAGMA journal_mode=DELETE; PRAGMA synchronous=NORMAL; CREATE TABLE records (record_id TEXT PRIMARY KEY, role TEXT NOT NULL, row_number INTEGER NOT NULL, source_json TEXT NOT NULL, original_json TEXT NOT NULL, normalized_json TEXT NOT NULL, validation_json TEXT NOT NULL, cell_metadata_json TEXT NOT NULL, normalized_flight TEXT, normalized_aircraft TEXT, normalized_date TEXT, flight_log_number TEXT, status TEXT NOT NULL, is_duplicate INTEGER NOT NULL DEFAULT 0, duplicate_group TEXT); CREATE UNIQUE INDEX records_source_row ON records(role,row_number); CREATE INDEX records_preview ON records(role,status,is_duplicate,row_number); CREATE INDEX records_keys ON records(role,normalized_flight,normalized_aircraft); CREATE INDEX records_flight_log ON records(role,flight_log_number);');

        return $database;
    }

    /** @param array<string,mixed> $sourceConfig @param array<string,mixed> $workbook @return array{blank_rows:int} */
    private function extractRole(PDO $database, string $datasetId, string $role, array $sourceConfig, array $workbook, float $startedAt): array
    {
        $worksheet = $this->assertSupportedWorkload($sourceConfig, $workbook);
        $firstRow = $sourceConfig['header_row'] + 1;
        $lastRow = (int) $worksheet['rows'];
        $mappedColumns = array_values($sourceConfig['columns']);
        $blankRows = 0;
        $path = Storage::disk('local')->path($workbook['storage_path']);
        for ($batchStart = $firstRow; $batchStart <= $lastRow; $batchStart += config('acceptance.extraction_batch_rows')) {
            $this->assertResources($startedAt);
            $batchEnd = min($lastRow, $batchStart + config('acceptance.extraction_batch_rows') - 1);
            $reader = IOFactory::createReaderForFile($path);
            $reader->setReadDataOnly(false);
            $reader->setReadEmptyCells(false);
            $reader->setLoadSheetsOnly([$worksheet['name']]);
            $reader->setReadFilter(new class($mappedColumns, $batchStart, $batchEnd) implements IReadFilter
            {
                public function __construct(private array $columns, private int $start, private int $end) {}

                public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                {
                    return $row >= $this->start && $row <= $this->end && in_array($columnAddress, $this->columns, true);
                }
            });
            $spreadsheet = $reader->load($path);
            $sheet = $spreadsheet->getSheetByName($worksheet['name']);
            if ($sheet === null) {
                throw new InvalidArgumentException('The configured worksheet could not be loaded.');
            }
            $calendar = $spreadsheet->getExcelCalendar();
            $database->beginTransaction();
            try {
                for ($row = $batchStart; $row <= $batchEnd; $row++) {
                    $record = $this->makeRecord($datasetId, $role, $row, $sourceConfig, $workbook, $worksheet, $sheet, $calendar);
                    if ($record === null) {
                        $blankRows++;

                        continue;
                    }
                    $this->insert($database, $record);
                }
                $database->commit();
            } catch (\Throwable $exception) {
                if ($database->inTransaction()) {
                    $database->rollBack();
                } throw $exception;
            }
            $spreadsheet->disconnectWorksheets();
            unset($spreadsheet);
            gc_collect_cycles();
        }

        return ['blank_rows' => $blankRows];
    }

    /** @param array<string, mixed> $sourceConfig @param array<string, mixed> $workbook @return array<string, mixed> */
    private function assertSupportedWorkload(array $sourceConfig, array $workbook): array
    {
        $worksheet = collect($workbook['worksheets'])->firstWhere('id', $sourceConfig['worksheet_id']);
        if (! is_array($worksheet)) {
            throw new InvalidArgumentException('A configured worksheet is no longer available.');
        }

        $rows = max(0, (int) $worksheet['rows'] - (int) $sourceConfig['header_row']);
        if ($rows > config('acceptance.max_extraction_rows_per_source') || $rows * count($sourceConfig['columns']) > config('acceptance.max_extraction_cells')) {
            throw new InvalidArgumentException('The configured worksheet exceeds the supported extraction workload.');
        }

        return $worksheet;
    }

    /** @return array<string,mixed>|null */
    private function makeRecord(string $datasetId, string $role, int $row, array $sourceConfig, array $workbook, array $worksheet, object $sheet, int $calendar): ?array
    {
        $original = [];
        $metadata = [];
        $hasValue = false;
        $issues = [];
        foreach ($sourceConfig['columns'] as $field => $column) {
            $cell = $sheet->getCell($column.$row);
            $formula = $cell->isFormula();
            $raw = $formula ? $cell->getOldCalculatedValue() : $cell->getValue();
            $format = $cell->getStyle()->getNumberFormat()->getFormatCode();
            $display = $raw === null ? '' : (is_numeric($raw) && ! $formula ? NumberFormat::toFormattedString($raw, $format) : (string) $raw);
            $display = mb_substr($display, 0, 1000);
            $hasValue = $hasValue || trim($display) !== '';
            $original[$field] = $display;
            $metadata[$field] = ['cell' => $column.$row, 'raw' => is_scalar($raw) ? $raw : null, 'data_type' => $cell->getDataType(), 'number_format' => $format, 'display' => $display, 'is_formula' => $formula, 'cached_formula' => $formula && $raw !== null];
            $isDateField = in_array($field, ['departure_date', 'acceptance_date'], true);
            if ($formula) {
                $issues[] = $this->issue('cached_formula_value', $field, $raw === null && ! $isDateField ? 'error' : 'warning', $raw === null ? 'The formula has no usable cached value.' : 'This value uses a cached formula result.');
            }
            if (in_array($display, ['#VALUE!', '#REF!', '#N/A', '#NUM!', '#DIV/0!'], true)) {
                $issues[] = $this->issue('spreadsheet_error', $field, $isDateField ? 'warning' : 'error', 'The cell contains a spreadsheet error.');
            }
        }
        if (! $hasValue) {
            return null;
        }
        $dateField = $role === 'aim' ? 'departure_date' : 'acceptance_date';
        $dateMetadata = $metadata[$dateField] ?? ['raw' => null, 'data_type' => 'null', 'number_format' => 'General'];
        $original[$dateField] ??= '';
        $date = $this->normalizer->normalizeDate($dateMetadata['raw'], $dateMetadata['data_type'], $dateMetadata['number_format'], $calendar);
        if ($date['issue']) {
            $issues[] = $this->issue($date['issue'], $dateField, 'warning', $date['issue'] === 'ambiguous_date' ? 'The date is ambiguous and was not guessed.' : 'The date is informational and could not be normalized.');
        }
        $flight = $this->normalizer->normalizeIdentifier($original['flight_number'] ?? '');
        $aircraft = $this->normalizer->normalizeIdentifier($original['aircraft'] ?? '');
        if ($flight === '') {
            $issues[] = $this->issue('missing_flight_number', 'flight_number', 'error', 'Flight number is required.');
        }
        if ($aircraft === '') {
            $issues[] = $this->issue('missing_aircraft', 'aircraft', 'error', 'Aircraft is required for matching.');
        }
        if ($role === 'etl' && ($original['user_sign'] ?? '') === '') {
            $issues[] = $this->issue('missing_user_sign', 'user_sign', 'warning', 'User Sign is blank.');
        }
        if ($role === 'etl' && ($original['flight_log_number'] ?? '') === '') {
            $issues[] = $this->issue('missing_flight_log_number', 'flight_log_number', 'warning', 'FlightLogNo is blank.');
        }
        $status = collect($issues)->contains(fn (array $issue): bool => $issue['severity'] === 'error') ? 'invalid' : ($issues === [] ? 'valid' : 'warning');

        return ['record_id' => hash('sha256', "{$datasetId}|{$role}|{$sourceConfig['worksheet_id']}|{$row}"), 'role' => $role, 'row_number' => $row, 'source' => ['role' => $role, 'workbook_id' => $workbook['id'], 'workbook_name' => $workbook['original_name'], 'worksheet_id' => $sourceConfig['worksheet_id'], 'worksheet_name' => $worksheet['name'], 'row_number' => $row, 'header_row' => $sourceConfig['header_row'], 'columns' => $sourceConfig['columns']], 'original' => $original, 'normalized' => [$dateField => $date['value'], 'aircraft' => $aircraft ?: null, 'flight_number' => $flight ?: null], 'validation' => ['status' => $status, 'issues' => $issues], 'metadata' => $metadata, 'normalized_date' => $date['value'], 'normalized_aircraft' => $aircraft ?: null, 'normalized_flight' => $flight ?: null, 'flight_log_number' => $role === 'etl' ? trim($original['flight_log_number'] ?? '') : null];
    }

    private function insert(PDO $database, array $record): void
    {
        $statement = $database->prepare('INSERT OR IGNORE INTO records(record_id,role,row_number,source_json,original_json,normalized_json,validation_json,cell_metadata_json,normalized_flight,normalized_aircraft,normalized_date,flight_log_number,status) VALUES(:id,:role,:row,:source,:original,:normalized,:validation,:metadata,:flight,:aircraft,:date,:flight_log,:status)');
        $statement->execute([':id' => $record['record_id'], ':role' => $record['role'], ':row' => $record['row_number'], ':source' => json_encode($record['source'], JSON_THROW_ON_ERROR), ':original' => json_encode($record['original'], JSON_THROW_ON_ERROR), ':normalized' => json_encode($record['normalized'], JSON_THROW_ON_ERROR), ':validation' => json_encode($record['validation'], JSON_THROW_ON_ERROR), ':metadata' => json_encode($record['metadata'], JSON_THROW_ON_ERROR), ':flight' => $record['normalized_flight'], ':aircraft' => $record['normalized_aircraft'], ':date' => $record['normalized_date'], ':flight_log' => $record['flight_log_number'], ':status' => $record['validation']['status']]);
    }

    private function flagDuplicates(PDO $database): void
    {
        $groups = $database->query('SELECT role,normalized_flight,normalized_aircraft,COUNT(*) count FROM records WHERE normalized_flight IS NOT NULL AND normalized_aircraft IS NOT NULL GROUP BY role,normalized_flight,normalized_aircraft HAVING count > 1')->fetchAll();
        $markDuplicate = $database->prepare('UPDATE records SET is_duplicate=1,duplicate_group=:duplicate_group WHERE role=:role AND normalized_flight=:flight AND normalized_aircraft=:aircraft');
        foreach ($groups as $group) {
            $parameters = [':role' => $group['role'], ':flight' => $group['normalized_flight'], ':aircraft' => $group['normalized_aircraft']];
            $duplicateGroup = hash('sha256', implode('|', array_values($parameters)));
            $markDuplicate->execute([...$parameters, ':duplicate_group' => $duplicateGroup]);
            $this->addDuplicateIssue($database, 'role=:role AND normalized_flight=:flight AND normalized_aircraft=:aircraft', $parameters, 'duplicate_source_record', 'flight_number', 'This normalized flight number and aircraft combination appears more than once.', $duplicateGroup);
        }

        $flightLogGroups = $database->query("SELECT flight_log_number FROM records WHERE role='etl' AND flight_log_number IS NOT NULL AND flight_log_number != '' GROUP BY flight_log_number HAVING COUNT(*) > 1")->fetchAll();
        foreach ($flightLogGroups as $group) {
            $this->addDuplicateIssue($database, "role='etl' AND flight_log_number=:flight_log", [':flight_log' => $group['flight_log_number']], 'duplicate_flight_log_number', 'flight_log_number', 'This FlightLogNo appears more than once.');
        }
    }

    /** @param array<string, mixed> $parameters */
    private function addDuplicateIssue(PDO $database, string $where, array $parameters, string $code, string $field, string $message, ?string $duplicateGroup = null): void
    {
        $select = $database->prepare("SELECT record_id,validation_json FROM records WHERE {$where}");
        $select->execute($parameters);
        $update = $database->prepare('UPDATE records SET validation_json=:validation,status=:status,is_duplicate=CASE WHEN :mark_duplicate=1 THEN 1 ELSE is_duplicate END,duplicate_group=COALESCE(:duplicate_group,duplicate_group) WHERE record_id=:record_id');

        foreach ($select->fetchAll() as $row) {
            $validation = json_decode($row['validation_json'], true, flags: JSON_THROW_ON_ERROR);
            if (! collect($validation['issues'])->contains(fn (array $issue): bool => $issue['code'] === $code)) {
                $validation['issues'][] = $this->issue($code, $field, 'warning', $message);
            }
            if ($validation['status'] === 'valid') {
                $validation['status'] = 'warning';
            }
            $update->execute([':validation' => json_encode($validation, JSON_THROW_ON_ERROR), ':status' => $validation['status'], ':mark_duplicate' => $duplicateGroup === null ? 0 : 1, ':duplicate_group' => $duplicateGroup, ':record_id' => $row['record_id']]);
        }
    }

    private function summary(PDO $database, string $role, int $blankRows): array
    {
        $query = $database->prepare('SELECT COUNT(*) total,SUM(status="valid") valid,SUM(status="warning") warning,SUM(status="invalid") invalid,SUM(is_duplicate=1) duplicates FROM records WHERE role=:role');
        $query->execute([':role' => $role]);
        $summary = $query->fetch();

        return array_map('intval', array_merge($summary, ['blank_rows' => $blankRows]));
    }

    private function database(array $dataset): PDO
    {
        if (now()->greaterThanOrEqualTo($dataset['expires_at']) || ! Storage::disk('local')->exists($dataset['storage_path'])) {
            throw new InvalidArgumentException('This dataset has expired. Extract it again.');
        }

        return new PDO('sqlite:'.Storage::disk('local')->path($dataset['storage_path']), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    }

    private function decodeRow(array $row): array
    {
        $result = ['record_id' => $row['record_id'], 'source' => json_decode($row['source_json'], true), 'original' => json_decode($row['original_json'], true), 'normalized' => json_decode($row['normalized_json'], true), 'validation' => json_decode($row['validation_json'], true), 'duplicate' => ['is_duplicate' => (bool) $row['is_duplicate'], 'group_id' => $row['duplicate_group']]];
        if (isset($row['cell_metadata_json'])) {
            $result['cell_metadata'] = json_decode($row['cell_metadata_json'], true);
        }

        return $result;
    }

    private function issue(string $code, string $field, string $severity, string $message): array
    {
        return compact('code', 'field', 'severity', 'message');
    }

    private function assertResources(float $startedAt): void
    {
        if (microtime(true) - $startedAt > config('acceptance.extraction_time_budget_seconds')) {
            throw new RuntimeException('Extraction exceeded the processing time budget.');
        }
        if (memory_get_usage(true) > config('acceptance.memory_safety_bytes')) {
            throw new RuntimeException('Extraction approached the configured memory safety limit.');
        }
    }
}
