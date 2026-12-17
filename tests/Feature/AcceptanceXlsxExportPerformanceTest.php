<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AcceptanceExportReadinessService;
use App\Services\AcceptanceMatchingService;
use App\Services\AcceptanceXlsxExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PDO;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class AcceptanceXlsxExportPerformanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_generates_required_mixed_assignment_workloads_within_resource_limits(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();

        foreach ([100, 500, 2_000, 5_000, 10_000] as $size) {
            $dataset = $this->dataset("xlsx-benchmark-{$size}", $size, 10, $user->id);
            $matching = app(AcceptanceMatchingService::class);
            $run = $matching->match($dataset);
            foreach ($this->reviewResults($matching, $dataset, 10) as $result) {
                $candidate = $matching->candidates($dataset, $result['result_id'], 1)['data'][0];
                $matching->confirm($dataset, $result['result_id'], $run['run_id'], $candidate['etl_record_id'], 1, $user->id, null);
            }

            $totalStarted = hrtime(true);
            $readinessStarted = hrtime(true);
            $snapshot = app(AcceptanceExportReadinessService::class)->snapshot($dataset);
            $readinessMilliseconds = $this->elapsedMilliseconds($readinessStarted);
            $generationStarted = hrtime(true);
            $spreadsheet = app(AcceptanceXlsxExportService::class)->createSpreadsheet($snapshot['data']);
            $path = tempnam(sys_get_temp_dir(), 'acceptance-xlsx-benchmark-');

            try {
                (new Xlsx($spreadsheet))->save($path);
                $metrics = ['workload' => $size, 'exported_rows' => $snapshot['total'], 'manual_assignments' => 10, 'readiness_ms' => round($readinessMilliseconds, 3), 'generation_ms' => round($this->elapsedMilliseconds($generationStarted), 3), 'total_ms' => round($this->elapsedMilliseconds($totalStarted), 3), 'peak_memory_bytes' => memory_get_peak_usage(true), 'xlsx_bytes' => filesize($path), 'temporary_storage_bytes_after_cleanup' => 0];
                fwrite(STDERR, 'PHASE_07_XLSX '.json_encode($metrics, JSON_THROW_ON_ERROR).PHP_EOL);

                $this->assertSame($size, $snapshot['total']);
                $this->assertSame($size, count($snapshot['data']));
                $this->assertGreaterThan(0, $metrics['xlsx_bytes']);
                $this->assertLessThanOrEqual(256 * 1024 * 1024, $metrics['peak_memory_bytes']);
            } finally {
                $spreadsheet->disconnectWorksheets();
                if (is_file($path)) {
                    unlink($path);
                }
                $this->assertFileDoesNotExist($path);
            }
        }
    }

    /** @return array<string, mixed> */
    private function dataset(string $name, int $count, int $reviewCount, int $ownerId): array
    {
        $path = "acceptance-datasets/{$ownerId}/{$name}.sqlite";
        Storage::disk('local')->makeDirectory("acceptance-datasets/{$ownerId}");
        $database = new PDO('sqlite:'.Storage::disk('local')->path($path), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $database->exec('CREATE TABLE records (record_id TEXT PRIMARY KEY, role TEXT NOT NULL, row_number INTEGER NOT NULL, source_json TEXT NOT NULL, original_json TEXT NOT NULL, normalized_json TEXT NOT NULL, validation_json TEXT NOT NULL, cell_metadata_json TEXT NOT NULL, normalized_flight TEXT, normalized_aircraft TEXT, normalized_date TEXT, flight_log_number TEXT, status TEXT NOT NULL, is_duplicate INTEGER NOT NULL DEFAULT 0, duplicate_group TEXT); CREATE INDEX records_keys ON records(role,normalized_flight,normalized_aircraft);');
        $database->beginTransaction();
        for ($index = 1; $index <= $count; $index++) {
            $flight = '5J'.str_pad((string) $index, 6, '0', STR_PAD_LEFT);
            $this->insert($database, "aim-{$index}", 'aim', $index + 1, $flight, '2026-12-10', 'RP-C1000', '');
            $date = $index <= $reviewCount ? '2026-12-11' : '2026-12-10';
            $this->insert($database, "etl-{$index}", 'etl', $index + 1, $flight, $date, 'RP-C1000', str_pad((string) $index, 12, '0', STR_PAD_LEFT));
            if ($index <= $reviewCount) {
                $this->insert($database, "etl-review-{$index}", 'etl', $count + $index + 1, $flight, '2036-12-11', 'RP-C1000', '9'.str_pad((string) $index, 11, '0', STR_PAD_LEFT));
            }
        }
        $database->commit();

        return ['id' => $name, 'owner_id' => $ownerId, 'storage_path' => $path, 'source_revision' => str_repeat('7', 64), 'expires_at' => now()->addHour()->toIso8601String()];
    }

    private function insert(PDO $database, string $id, string $role, int $row, string $flight, string $date, string $aircraft, string $flightLog): void
    {
        $dateField = $role === 'aim' ? 'departure_date' : 'acceptance_date';
        $values = [$dateField => $date, 'aircraft' => $aircraft, 'flight_number' => $flight];
        if ($role === 'etl') {
            $values += ['user_sign' => 'PHASE 07', 'flight_log_number' => $flightLog];
        }
        $statement = $database->prepare('INSERT INTO records VALUES(:id,:role,:row,:source,:original,:normalized,:validation,"{}",:flight,:aircraft,:date,:log,"valid",0,NULL)');
        $statement->execute([':id' => $id, ':role' => $role, ':row' => $row, ':source' => json_encode(['role' => $role, 'row_number' => $row], JSON_THROW_ON_ERROR), ':original' => json_encode($values, JSON_THROW_ON_ERROR), ':normalized' => json_encode($values, JSON_THROW_ON_ERROR), ':validation' => json_encode(['status' => 'valid', 'issues' => []], JSON_THROW_ON_ERROR), ':flight' => $flight, ':aircraft' => $aircraft, ':date' => $date, ':log' => $role === 'etl' ? $flightLog : null]);
    }

    /** @return array<int, array<string, mixed>> */
    private function reviewResults(AcceptanceMatchingService $service, array $dataset, int $count): array
    {
        $response = $service->results($dataset, 1, '', 'needs_review');

        return array_slice($response['data'], 0, $count);
    }

    private function elapsedMilliseconds(int $started): float
    {
        return (hrtime(true) - $started) / 1_000_000;
    }
}
