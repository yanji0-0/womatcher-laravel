<?php

namespace Tests\Feature;

use App\Services\AcceptanceMatchingService;
use Illuminate\Support\Facades\Storage;
use PDO;
use Tests\TestCase;

class AcceptanceMatchingPerformanceTest extends TestCase
{
    public function test_representative_matching_workloads_fit_the_production_budget(): void
    {
        Storage::fake('local');
        $cases = [
            ['name' => 'exact-100', 'aim' => 100, 'etl' => 100, 'mode' => 'exact'],
            ['name' => 'exact-500', 'aim' => 500, 'etl' => 500, 'mode' => 'exact'],
            ['name' => 'exact-2000', 'aim' => 2_000, 'etl' => 2_000, 'mode' => 'exact'],
            ['name' => 'duplicate-heavy', 'aim' => 100, 'etl' => 100, 'mode' => 'duplicates'],
            ['name' => 'unmatched-heavy', 'aim' => 500, 'etl' => 500, 'mode' => 'unmatched'],
            ['name' => 'assignment-conflicts', 'aim' => 100, 'etl' => 100, 'mode' => 'conflicts'],
        ];

        foreach ($cases as $case) {
            $dataset = $this->dataset($case['name'], $case['aim'], $case['etl'], $case['mode']);
            $matching = app(AcceptanceMatchingService::class);
            $result = $matching->match($dataset);
            $retrievalStarted = hrtime(true);
            $page = $matching->results($dataset, 1, '', 'all');
            $retrievalMilliseconds = (hrtime(true) - $retrievalStarted) / 1_000_000;
            $metrics = ['case' => $case['name'], 'aim' => $case['aim'], 'etl' => $case['etl'], 'matching_ms' => $result['duration_ms'], 'peak_memory_bytes' => $result['peak_memory_bytes'], 'sqlite_bytes' => Storage::disk('local')->size($dataset['storage_path']), 'candidates' => $result['candidate_count'], 'retrieval_ms' => round($retrievalMilliseconds, 2), 'summary' => $result['summary']];
            fwrite(STDERR, 'MATCHING_BENCHMARK '.json_encode($metrics, JSON_THROW_ON_ERROR).PHP_EOL);
            $this->assertLessThanOrEqual(config('acceptance.matching_time_budget_seconds') * 1_000, $result['duration_ms']);
            $this->assertLessThanOrEqual(config('acceptance.memory_safety_bytes'), $result['peak_memory_bytes']);
            $this->assertSame($case['aim'], $page['total']);
            $this->assertSame($case['aim'], $result['summary']['matched'] + $result['summary']['needs_review'] + $result['summary']['unmatched']);
        }
    }

    /** @return array<string, mixed> */
    private function dataset(string $name, int $aimCount, int $etlCount, string $mode): array
    {
        $path = "acceptance-datasets/1/{$name}.sqlite";
        Storage::disk('local')->makeDirectory('acceptance-datasets/1');
        $database = new PDO('sqlite:'.Storage::disk('local')->path($path));
        $database->exec('CREATE TABLE records (record_id TEXT PRIMARY KEY, role TEXT NOT NULL, row_number INTEGER NOT NULL, source_json TEXT NOT NULL, original_json TEXT NOT NULL, normalized_json TEXT NOT NULL, validation_json TEXT NOT NULL, cell_metadata_json TEXT NOT NULL, normalized_flight TEXT, normalized_aircraft TEXT, normalized_date TEXT, flight_log_number TEXT, status TEXT NOT NULL, is_duplicate INTEGER NOT NULL DEFAULT 0, duplicate_group TEXT); CREATE INDEX records_keys ON records(role,normalized_flight,normalized_date,normalized_aircraft);');
        $database->beginTransaction();
        for ($index = 1; $index <= $aimCount; $index++) {
            $flight = match ($mode) {
                'duplicates', 'conflicts' => '5J00001', default => '5J'.str_pad((string) $index, 5, '0', STR_PAD_LEFT)
            };
            $this->insert($database, "aim-{$index}", 'aim', $index + 1, $flight, $mode === 'duplicates');
        }
        for ($index = 1; $index <= $etlCount; $index++) {
            $flight = match ($mode) {
                'duplicates' => '5J00001', 'conflicts' => $index === 1 ? '5J00001' : '9Z'.str_pad((string) $index, 5, '0', STR_PAD_LEFT), 'unmatched' => '9Z'.str_pad((string) $index, 5, '0', STR_PAD_LEFT), default => '5J'.str_pad((string) $index, 5, '0', STR_PAD_LEFT)
            };
            $this->insert($database, "etl-{$index}", 'etl', $index + 1, $flight, $mode === 'duplicates');
        }
        $database->commit();
        $database = null;

        return ['id' => $name, 'owner_id' => 1, 'storage_path' => $path, 'expires_at' => now()->addHour()->toIso8601String()];
    }

    private function insert(PDO $database, string $id, string $role, int $row, string $flight, bool $duplicate): void
    {
        $dateField = $role === 'aim' ? 'departure_date' : 'acceptance_date';
        $values = [$dateField => '2026-12-10', 'aircraft' => 'RP-C1000', 'flight_number' => $flight];
        if ($role === 'etl') {
            $values += ['user_sign' => 'SYNTHETIC', 'flight_log_number' => str_replace('etl-', '', $id)];
        }
        $issues = $duplicate ? [['code' => 'duplicate_source_record', 'field' => 'flight_number', 'severity' => 'warning', 'message' => 'Synthetic duplicate.']] : [];
        $status = $duplicate ? 'warning' : 'valid';
        $source = ['role' => $role, 'workbook_name' => 'synthetic.xlsx', 'worksheet_name' => strtoupper($role), 'row_number' => $row];
        $statement = $database->prepare('INSERT INTO records VALUES(:id,:role,:row,:source,:original,:normalized,:validation,"{}",:flight,:aircraft,:date,:flight_log,:status,:duplicate,NULL)');
        $statement->execute([':id' => $id, ':role' => $role, ':row' => $row, ':source' => json_encode($source), ':original' => json_encode($values), ':normalized' => json_encode($values), ':validation' => json_encode(['status' => $status, 'issues' => $issues]), ':flight' => $flight, ':aircraft' => 'RP-C1000', ':date' => '2026-12-10', ':flight_log' => $role === 'etl' ? str_replace('etl-', '', $id) : null, ':status' => $status, ':duplicate' => (int) $duplicate]);
    }
}
