<?php

namespace Tests\Feature;

use App\Services\AcceptanceMatchingService;
use Illuminate\Support\Facades\Storage;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AcceptanceLifecycleRaceTest extends TestCase
{
    #[DataProvider('exportCompetingOperations')]
    public function test_export_holding_lifecycle_lock_returns_one_coherent_snapshot_before_competing_operation(string $action, string $operation): void
    {
        [$dataset, $runId, $confirmations] = $this->fixture('export-first-'.$operation);
        $service = app(AcceptanceMatchingService::class);
        $acknowledgement = $this->acknowledgement($dataset, $runId, $action, $service->summary($dataset)['review_state_revision']);
        [$directory, $holder] = $this->start($dataset, ['operation' => 'export'], 'holder');
        $this->releaseToHeld($directory, 'holder');
        $values = $this->competingValues($operation, $action, $acknowledgement, $confirmations[0]);
        [, $competitor] = $this->start($dataset, $values, 'competitor', $directory);
        $this->releaseToAttempted($directory, 'competitor');
        file_put_contents($directory.'/release-holder', 'release');
        $exportOutcome = $this->finish($holder);
        file_put_contents($directory.'/release-competitor', 'release');
        $operationOutcome = $this->finish($competitor);

        $this->assertTrue($exportOutcome['ok']);
        $this->assertSame($runId, $exportOutcome['result']['run_id']);
        $this->assertSame(0, $exportOutcome['result']['total']);
        $this->assertTrue($operationOutcome['ok']);
    }

    #[DataProvider('exportCompetingOperations')]
    public function test_export_waiting_for_competing_operation_returns_the_new_snapshot_or_controlled_rejection(string $action, string $operation): void
    {
        [$dataset, $runId, $confirmations] = $this->fixture('operation-first-export-'.$operation);
        $service = app(AcceptanceMatchingService::class);
        $acknowledgement = $this->acknowledgement($dataset, $runId, $action, $service->summary($dataset)['review_state_revision']);
        $values = $this->competingValues($operation, $action, $acknowledgement, $confirmations[0]);
        [$directory, $holder] = $this->start($dataset, $values, 'holder');
        $this->releaseToHeld($directory, 'holder');
        [, $competitor] = $this->start($dataset, ['operation' => 'export'], 'competitor', $directory);
        $this->releaseToAttempted($directory, 'competitor');
        file_put_contents($directory.'/release-holder', 'release');
        $operationOutcome = $this->finish($holder);
        file_put_contents($directory.'/release-competitor', 'release');
        $exportOutcome = $this->finish($competitor);

        $this->assertTrue($operationOutcome['ok']);
        if ($operation === 'confirm') {
            $this->assertTrue($exportOutcome['ok']);
            $this->assertSame(1, $exportOutcome['result']['total']);
        } elseif ($operation === 'rerun') {
            $this->assertTrue($exportOutcome['ok']);
            $this->assertNotSame($runId, $exportOutcome['result']['run_id']);
            $this->assertSame(0, $exportOutcome['result']['total']);
        } else {
            $this->assertFalse($exportOutcome['ok']);
            $this->assertFalse(Storage::disk('local')->exists($dataset['storage_path']));
        }
    }

    #[DataProvider('destructiveOperations')]
    public function test_confirmation_holding_lock_invalidates_stale_destructive_acknowledgement(string $action, string $operation): void
    {
        [$dataset, $runId, $confirmations] = $this->fixture($action.'-confirmation-first');
        $service = app(AcceptanceMatchingService::class);
        $acknowledgement = $this->acknowledgement($dataset, $runId, $action, $service->summary($dataset)['review_state_revision']);
        [$directory, $holder] = $this->start($dataset, ['operation' => 'confirm', ...$confirmations[0]], 'holder');
        $this->releaseToHeld($directory, 'holder');
        [, $competitor] = $this->start($dataset, ['operation' => $operation, 'action' => $action, 'acknowledgement' => $acknowledgement, 'invalidate' => false], 'competitor', $directory);
        $this->releaseToAttempted($directory, 'competitor');
        file_put_contents($directory.'/release-holder', 'release');
        $holderOutcome = $this->finish($holder);
        file_put_contents($directory.'/release-competitor', 'release');
        $competitorOutcome = $this->finish($competitor);

        $this->assertTrue($holderOutcome['ok']);
        $this->assertFalse($competitorOutcome['ok']);
        $this->assertSame(1, $service->summary($dataset)['manual_confirmation_count']);
        $this->assertTrue(Storage::disk('local')->exists($dataset['storage_path']));
    }

    #[DataProvider('destructiveOperations')]
    public function test_destructive_operation_holding_lock_rejects_old_run_confirmation(string $action, string $operation): void
    {
        [$dataset, $runId, $confirmations] = $this->fixture($action.'-destructive-first');
        $service = app(AcceptanceMatchingService::class);
        $service->confirm($dataset, $confirmations[0]['result_id'], $confirmations[0]['run_id'], $confirmations[0]['etl_record_id'], 1, 1, null);
        $acknowledgement = $this->acknowledgement($dataset, $runId, $action, $service->summary($dataset)['review_state_revision']);
        [$directory, $holder] = $this->start($dataset, ['operation' => $operation, 'action' => $action, 'acknowledgement' => $acknowledgement, 'invalidate' => $operation !== 'rerun'], 'holder');
        $this->releaseToHeld($directory, 'holder');
        [, $competitor] = $this->start($dataset, ['operation' => 'confirm', ...$confirmations[1]], 'competitor', $directory);
        $this->releaseToAttempted($directory, 'competitor');
        file_put_contents($directory.'/release-holder', 'release');
        $holderOutcome = $this->finish($holder);
        file_put_contents($directory.'/release-competitor', 'release');
        $competitorOutcome = $this->finish($competitor);

        $this->assertTrue($holderOutcome['ok']);
        $this->assertFalse($competitorOutcome['ok']);
        if ($operation === 'rerun') {
            $this->assertNotSame($runId, $service->summary($dataset)['run_id']);
            $this->assertSame(0, $service->summary($dataset)['manual_confirmation_count']);
        } else {
            $this->assertFalse(Storage::disk('local')->exists($dataset['storage_path']));
            $this->assertFalse(Storage::disk('local')->exists($dataset['storage_path'].'-journal'));
            $this->assertFalse(Storage::disk('local')->exists($dataset['storage_path'].'-wal'));
            $this->assertFalse(Storage::disk('local')->exists($dataset['storage_path'].'-shm'));
        }
    }

    public static function destructiveOperations(): array
    {
        return ['matching rerun' => ['rerun_matching', 'rerun'], 'dataset deletion' => ['delete_dataset', 'destructive'], 'workbook replacement' => ['replace_workbook:combined', 'destructive'], 'remapping' => ['change_mapping', 'destructive'], 're-extraction' => ['reextract_dataset', 'destructive'], 'workspace reset' => ['reset_workspace', 'destructive']];
    }

    public static function exportCompetingOperations(): array
    {
        return [
            'manual confirmation' => ['confirm_assignment', 'confirm'],
            'matching rerun' => ['rerun_matching', 'rerun'],
            'workbook replacement' => ['replace_workbook:combined', 'destructive'],
            'dataset deletion' => ['delete_dataset', 'destructive'],
            'workspace reset' => ['reset_workspace', 'destructive'],
        ];
    }

    private function competingValues(string $operation, string $action, array $acknowledgement, array $confirmation): array
    {
        if ($operation === 'confirm') {
            return ['operation' => 'confirm', ...$confirmation];
        }

        return ['operation' => $operation, 'action' => $action, 'acknowledgement' => $acknowledgement, 'invalidate' => $operation !== 'rerun'];
    }

    private function start(array $dataset, array $values, string $name, ?string $directory = null): array
    {
        $directory ??= sys_get_temp_dir().DIRECTORY_SEPARATOR.'acceptance-lifecycle-'.bin2hex(random_bytes(6));
        if (! is_dir($directory)) {
            mkdir($directory);
        }
        $payload = [...$values, 'dataset' => $dataset, 'ready' => $directory."/ready-{$name}", 'go' => $directory."/go-{$name}", 'attempted' => $directory."/attempted-{$name}", 'held' => $directory."/held-{$name}", 'release' => $directory."/release-{$name}"];
        $pipes = [];
        $process = proc_open([PHP_BINARY, base_path('tests/Support/acceptance-lifecycle-worker.php'), base64_encode(json_encode($payload, JSON_THROW_ON_ERROR))], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
        $this->assertIsResource($process);
        $this->waitFor($payload['ready']);

        return [$directory, [$process, $pipes]];
    }

    private function releaseToHeld(string $directory, string $name): void
    {
        file_put_contents($directory."/go-{$name}", 'go');
        $this->waitFor($directory."/held-{$name}");
    }

    private function releaseToAttempted(string $directory, string $name): void
    {
        file_put_contents($directory."/go-{$name}", 'go');
        $this->waitFor($directory."/attempted-{$name}");
    }

    private function waitFor(string $path): void
    {
        $deadline = microtime(true) + 10;
        while (! is_file($path) && microtime(true) < $deadline) {
            usleep(5_000);
        }
        $this->assertFileExists($path);
    }

    private function finish(array $process): array
    {
        [$resource, $pipes] = $process;
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($resource);
        $this->assertSame('', $error);

        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }

    private function acknowledgement(array $dataset, string $runId, string $action, string $reviewRevision): array
    {
        return ['action' => $action, 'workspace_id' => 'acceptance:1', 'dataset_id' => $dataset['id'], 'run_id' => $runId, 'source_revision' => $dataset['source_revision'], 'review_state_revision' => $reviewRevision];
    }

    private function fixture(string $name): array
    {
        $id = substr(hash('sha256', $name), 0, 8).'-6666-4666-8666-666666666666';
        $path = "acceptance-datasets/1/{$id}.sqlite";
        Storage::disk('local')->makeDirectory('acceptance-datasets/1');
        Storage::disk('local')->delete([$path, $path.'-journal', $path.'-wal', $path.'-shm']);
        $database = new PDO('sqlite:'.Storage::disk('local')->path($path));
        $database->exec('CREATE TABLE records (record_id TEXT PRIMARY KEY, role TEXT NOT NULL, row_number INTEGER NOT NULL, source_json TEXT NOT NULL, original_json TEXT NOT NULL, normalized_json TEXT NOT NULL, validation_json TEXT NOT NULL, cell_metadata_json TEXT NOT NULL, normalized_flight TEXT, normalized_aircraft TEXT, normalized_date TEXT, flight_log_number TEXT, status TEXT NOT NULL, is_duplicate INTEGER NOT NULL DEFAULT 0, duplicate_group TEXT); CREATE INDEX records_keys ON records(role,normalized_flight,normalized_date,normalized_aircraft);');
        foreach ([['aim-1', 'aim', 2, '5J001', '2026-12-10', ''], ['aim-2', 'aim', 3, '5J002', '2026-12-10', ''], ['etl-1', 'etl', 2, '5J001', '2026-12-11', '0000001'], ['etl-1b', 'etl', 4, '5J001', '2036-12-11', '0000011'], ['etl-2', 'etl', 3, '5J002', '2026-12-11', '0000002'], ['etl-2b', 'etl', 5, '5J002', '2036-12-11', '0000012']] as [$recordId, $role, $row, $flight, $date, $log]) {
            $field = $role === 'aim' ? 'departure_date' : 'acceptance_date';
            $original = [$field => $date, 'aircraft' => 'RP-C1001', 'flight_number' => $flight, 'user_sign' => 'USER', 'flight_log_number' => $log];
            $statement = $database->prepare('INSERT INTO records VALUES(:id,:role,:row,:source,:original,:normalized,:validation,"{}",:flight,"RP-C1001",:date,:log,"valid",0,NULL)');
            $statement->execute([':id' => $recordId, ':role' => $role, ':row' => $row, ':source' => json_encode(['row_number' => $row]), ':original' => json_encode($original), ':normalized' => json_encode($original), ':validation' => json_encode(['status' => 'valid', 'issues' => []]), ':flight' => $flight, ':date' => $date, ':log' => $log]);
        }
        $dataset = ['id' => $id, 'owner_id' => 1, 'storage_path' => $path, 'source_revision' => str_repeat('a', 64), 'expires_at' => now()->addHour()->toIso8601String()];
        $service = app(AcceptanceMatchingService::class);
        $run = $service->match($dataset);
        $results = $service->results($dataset, 1, '', 'needs_review')['data'];
        $confirmations = array_map(fn (array $result): array => ['result_id' => $result['result_id'], 'run_id' => $run['run_id'], 'etl_record_id' => $service->candidates($dataset, $result['result_id'], 1)['data'][0]['etl_record_id']], $results);

        return [$dataset, $run['run_id'], $confirmations];
    }
}
