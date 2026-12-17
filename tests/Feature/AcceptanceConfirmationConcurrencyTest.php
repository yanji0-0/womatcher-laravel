<?php

namespace Tests\Feature;

use App\Services\AcceptanceMatchingService;
use Illuminate\Support\Facades\Storage;
use PDO;
use Tests\TestCase;

class AcceptanceConfirmationConcurrencyTest extends TestCase
{
    public function test_independent_processes_cannot_assign_one_etl_record_to_two_aim_records(): void
    {
        $dataset = $this->dataset();
        $service = app(AcceptanceMatchingService::class);
        $matching = $service->match($dataset);
        $results = $service->results($dataset, 1, '', 'needs_review')['data'];
        $candidate = $service->candidates($dataset, $results[0]['result_id'], 1)['data'][0]['etl_record_id'];
        $outcomes = $this->race($dataset, array_map(fn (array $result): array => ['run_id' => $matching['run_id'], 'result_id' => $result['result_id'], 'etl_record_id' => $candidate], $results));
        $this->assertCount(1, array_filter($outcomes, fn (array $outcome): bool => $outcome['ok']));
        $this->assertIntegrity($dataset, $service);
    }

    public function test_independent_processes_cannot_assign_duplicate_nonblank_flight_logs(): void
    {
        $dataset = $this->datasetFor([['aim-1', 'aim', 2, '5J001', '2026-12-10', ''], ['aim-2', 'aim', 3, '5J002', '2026-12-10', ''], ['etl-1', 'etl', 2, '5J001', '2026-12-11', '0000001'], ['etl-1b', 'etl', 4, '5J001', '2036-12-11', '0000011'], ['etl-2', 'etl', 3, '5J002', '2026-12-11', '0000001'], ['etl-2b', 'etl', 5, '5J002', '2036-12-11', '0000012']], 'duplicate-log');
        $service = app(AcceptanceMatchingService::class);
        $run = $service->match($dataset);
        $results = $service->results($dataset, 1, '', 'needs_review')['data'];
        $payloads = array_map(fn (array $result): array => ['run_id' => $run['run_id'], 'result_id' => $result['result_id'], 'etl_record_id' => $service->candidates($dataset, $result['result_id'], 1)['data'][0]['etl_record_id']], $results);
        $outcomes = $this->race($dataset, $payloads);
        $this->assertCount(1, array_filter($outcomes, fn (array $outcome): bool => $outcome['ok']));
        $this->assertIntegrity($dataset, $service);
    }

    public function test_independent_processes_handle_an_identical_confirmation_idempotently(): void
    {
        $dataset = $this->datasetFor([['aim-1', 'aim', 2, '5J001', '2026-12-10', ''], ['etl-1', 'etl', 2, '5J001', '2026-12-11', '0000001'], ['etl-2', 'etl', 3, '5J001', '2036-12-11', '0000002']], 'identical');
        $service = app(AcceptanceMatchingService::class);
        $run = $service->match($dataset);
        $result = $service->results($dataset, 1, '', 'needs_review')['data'][0];
        $payload = ['run_id' => $run['run_id'], 'result_id' => $result['result_id'], 'etl_record_id' => $service->candidates($dataset, $result['result_id'], 1)['data'][0]['etl_record_id']];
        $outcomes = $this->race($dataset, [$payload, $payload]);
        $this->assertCount(2, array_filter($outcomes, fn (array $outcome): bool => $outcome['ok']));
        $this->assertContains('This match was already confirmed.', array_column($outcomes, 'message'));
        $this->assertIntegrity($dataset, $service);
    }

    public function test_independent_processes_cannot_select_different_candidates_for_one_aim_result(): void
    {
        $dataset = $this->datasetFor([['aim-1', 'aim', 2, '5J001', '2026-12-10', ''], ['etl-1', 'etl', 2, '5J001', '2026-12-11', '0000001'], ['etl-2', 'etl', 3, '5J001', '2026-12-11', '0000002']], 'different-candidates');
        $service = app(AcceptanceMatchingService::class);
        $run = $service->match($dataset);
        $result = $service->results($dataset, 1, '', 'needs_review')['data'][0];
        $candidates = $service->candidates($dataset, $result['result_id'], 1)['data'];
        $outcomes = $this->race($dataset, array_map(fn (array $candidate): array => ['run_id' => $run['run_id'], 'result_id' => $result['result_id'], 'etl_record_id' => $candidate['etl_record_id']], $candidates));
        $this->assertCount(1, array_filter($outcomes, fn (array $outcome): bool => $outcome['ok']));
        $this->assertIntegrity($dataset, $service);
    }

    private function race(array $dataset, array $payloads): array
    {
        $barrier = sys_get_temp_dir().DIRECTORY_SEPARATOR.'acceptance-concurrency-'.bin2hex(random_bytes(6));
        mkdir($barrier);
        $processes = [];
        foreach ($payloads as $index => $values) {
            $payload = base64_encode(json_encode([...$values, 'dataset' => $dataset, 'ready' => $barrier.DIRECTORY_SEPARATOR."ready-{$index}", 'go' => $barrier.DIRECTORY_SEPARATOR.'go'], JSON_THROW_ON_ERROR));
            $pipes = [];
            $process = proc_open([PHP_BINARY, base_path('tests/Support/acceptance-confirmation-worker.php'), $payload], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
            $this->assertIsResource($process);
            $processes[] = [$process, $pipes];
        }
        $deadline = microtime(true) + 10;
        while ((! is_file($barrier.DIRECTORY_SEPARATOR.'ready-0') || ! is_file($barrier.DIRECTORY_SEPARATOR.'ready-1')) && microtime(true) < $deadline) {
            usleep(10_000);
        }
        $this->assertFileExists($barrier.DIRECTORY_SEPARATOR.'ready-0');
        $this->assertFileExists($barrier.DIRECTORY_SEPARATOR.'ready-1');
        file_put_contents($barrier.DIRECTORY_SEPARATOR.'go', 'go');
        $outcomes = [];
        foreach ($processes as [$process, $pipes]) {
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
            $this->assertSame('', $error);
            $outcomes[] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        }

        return $outcomes;
    }

    private function assertIntegrity(array $dataset, AcceptanceMatchingService $service): void
    {
        $database = new PDO('sqlite:'.Storage::disk('local')->path($dataset['storage_path']));
        $this->assertSame(1, (int) $database->query('SELECT COUNT(*) FROM manual_confirmations')->fetchColumn());
        $this->assertSame(1, (int) $database->query("SELECT COUNT(*) FROM matching_audit_events WHERE event_type='manual_confirmation'")->fetchColumn());
        $summary = $service->summary($dataset)['summary'];
        $this->assertSame($summary['total_aim'], $summary['matched'] + $summary['needs_review'] + $summary['unmatched']);
    }

    /** @return array<string, mixed> */
    private function dataset(): array
    {
        return $this->datasetFor([['aim-1', 'aim', 2, '5J001', '2026-12-10', ''], ['aim-2', 'aim', 3, '5J001', '2026-12-10', ''], ['etl-1', 'etl', 2, '5J001', '2026-12-10', '0000001']], 'same-etl');
    }

    private function datasetFor(array $rows, string $name): array
    {
        $id = substr(hash('sha256', $name), 0, 8).'-7777-4777-8777-777777777777';
        $ownerId = 1;
        $path = "acceptance-datasets/{$ownerId}/{$id}.sqlite";
        Storage::disk('local')->makeDirectory("acceptance-datasets/{$ownerId}");
        Storage::disk('local')->delete([$path, $path.'-journal', $path.'-wal', $path.'-shm']);
        $database = new PDO('sqlite:'.Storage::disk('local')->path($path));
        $database->exec('CREATE TABLE records (record_id TEXT PRIMARY KEY, role TEXT NOT NULL, row_number INTEGER NOT NULL, source_json TEXT NOT NULL, original_json TEXT NOT NULL, normalized_json TEXT NOT NULL, validation_json TEXT NOT NULL, cell_metadata_json TEXT NOT NULL, normalized_flight TEXT, normalized_aircraft TEXT, normalized_date TEXT, flight_log_number TEXT, status TEXT NOT NULL, is_duplicate INTEGER NOT NULL DEFAULT 0, duplicate_group TEXT); CREATE INDEX records_keys ON records(role,normalized_flight,normalized_date,normalized_aircraft);');
        foreach ($rows as [$recordId, $role, $row, $flight, $date, $flightLog]) {
            $dateField = $role === 'aim' ? 'departure_date' : 'acceptance_date';
            $original = [$dateField => $date, 'aircraft' => 'RP-C1001', 'flight_number' => $flight];
            if ($role === 'etl') {
                $original += ['user_sign' => 'SYNTHETIC', 'flight_log_number' => $flightLog];
            }
            $statement = $database->prepare('INSERT INTO records VALUES(:id,:role,:row,:source,:original,:normalized,:validation,"{}",:flight,"RP-C1001",:date,:log,"valid",0,NULL)');
            $statement->execute([':id' => $recordId, ':role' => $role, ':row' => $row, ':source' => json_encode(['row_number' => $row]), ':original' => json_encode($original), ':normalized' => json_encode($original), ':validation' => json_encode(['status' => 'valid', 'issues' => []]), ':flight' => $flight, ':date' => $date, ':log' => $flightLog]);
        }

        return ['id' => $id, 'owner_id' => $ownerId, 'storage_path' => $path, 'expires_at' => now()->addHour()->toIso8601String()];
    }
}
