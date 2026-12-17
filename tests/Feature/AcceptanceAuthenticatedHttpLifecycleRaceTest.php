<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AcceptanceMatchingService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Session\FileSessionHandler;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use PDO;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AcceptanceAuthenticatedHttpLifecycleRaceTest extends TestCase
{
    use DatabaseMigrations;

    #[DataProvider('httpOperations')]
    public function test_confirmation_first_rejects_stale_authenticated_http_mutation(string $operation, string $action): void
    {
        [$user, $dataset, $runId, $confirmations, $workbook, $configuration] = $this->fixture($operation.'-confirmation-first');
        $matching = app(AcceptanceMatchingService::class);
        $workbookHashBefore = hash_file('sha256', Storage::disk('local')->path($workbook['storage_path']));
        $acknowledgement = $this->acknowledgement($user, $dataset, $runId, $action, $matching->summary($dataset)['review_state_revision'], $operation, $configuration);
        $sessionId = $this->createSharedSession($user, $dataset, $workbook, $configuration);
        [$directory, $holder] = $this->startService($dataset, ['operation' => 'confirm', ...$confirmations[0]], 'holder');
        $this->goToHeld($directory, 'holder');
        [, $http] = $this->startHttp($operation, $dataset, $workbook, $configuration, $acknowledgement, $sessionId, 'http', $directory);
        $this->goToAttempted($directory, 'http');
        file_put_contents($directory.'/release-holder', 'release');
        $holderOutcome = $this->finish($holder);
        $this->waitFor($directory.'/held-http');
        file_put_contents($directory.'/release-http', 'release');
        $httpOutcome = $this->finish($http);

        $this->assertTrue($holderOutcome['ok']);
        $this->assertSame(409, $httpOutcome['status']);
        $this->assertSame($dataset['id'], $httpOutcome['session']['acceptance']['dataset']['id']);
        $this->assertSame($workbook['id'], $httpOutcome['session']['acceptance']['workbooks']['combined']['id']);
        $this->assertSame($configuration, $httpOutcome['session']['acceptance']['configuration']);
        $this->assertTrue(Storage::disk('local')->exists($dataset['storage_path']));
        $this->assertTrue(Storage::disk('local')->exists($workbook['storage_path']));
        $this->assertSame(1, $matching->summary($dataset)['manual_confirmation_count']);
        $this->assertCount(1, $matching->history($dataset, $confirmations[0]['result_id']));
        $this->assertCounters($matching->summary($dataset)['summary']);
        $this->assertSame($workbookHashBefore, hash_file('sha256', Storage::disk('local')->path($workbook['storage_path'])));
    }

    #[DataProvider('httpOperations')]
    public function test_authenticated_http_mutation_first_rejects_old_confirmation(string $operation, string $action): void
    {
        [$user, $dataset, $runId, $confirmations, $workbook, $configuration] = $this->fixture($operation.'-http-first');
        $matching = app(AcceptanceMatchingService::class);
        $matching->confirm($dataset, $confirmations[0]['result_id'], $runId, $confirmations[0]['etl_record_id'], 1, $user->id, null);
        $acknowledgement = $this->acknowledgement($user, $dataset, $runId, $action, $matching->summary($dataset)['review_state_revision'], $operation, $configuration);
        $sessionId = $this->createSharedSession($user, $dataset, $workbook, $configuration);
        [$directory, $http] = $this->startHttp($operation, $dataset, $workbook, $configuration, $acknowledgement, $sessionId, 'http');
        $this->goToHeld($directory, 'http');
        [, $competitor] = $this->startService($dataset, ['operation' => 'confirm', ...$confirmations[1]], 'confirmation', $directory);
        $this->goToAttempted($directory, 'confirmation');
        file_put_contents($directory.'/release-http', 'release');
        $httpOutcome = $this->finish($http);
        $this->waitFor($directory.'/held-confirmation');
        file_put_contents($directory.'/release-confirmation', 'release');
        $confirmationOutcome = $this->finish($competitor);

        $this->assertSame(200, $httpOutcome['status']);
        $this->assertFalse($confirmationOutcome['ok']);
        $this->assertFalse(Storage::disk('local')->exists($dataset['storage_path']));
        $this->assertNoSqliteArtifacts($dataset);
        if ($operation === 'replacement') {
            $newWorkbook = $httpOutcome['session']['acceptance']['workbooks']['combined'];
            $this->assertNotSame($workbook['id'], $newWorkbook['id']);
            $this->assertTrue(Storage::disk('local')->exists($newWorkbook['storage_path']));
            $this->assertFalse(Storage::disk('local')->exists($workbook['storage_path']));
            $this->assertArrayNotHasKey('dataset', $httpOutcome['session']['acceptance']);
        } elseif ($operation === 'mapping') {
            $this->assertSame('D', $httpOutcome['session']['acceptance']['configuration']['aim']['columns']['aircraft']);
            $this->assertArrayNotHasKey('dataset', $httpOutcome['session']['acceptance']);
        } elseif ($operation === 'reextract') {
            $replacement = $httpOutcome['session']['acceptance']['dataset'];
            $this->assertNotSame($dataset['id'], $replacement['id']);
            $this->assertTrue(Storage::disk('local')->exists($replacement['storage_path']));
            $this->assertGreaterThan(0, $replacement['summaries']['aim']['total']);
        } else {
            $this->assertArrayNotHasKey('acceptance', $httpOutcome['session']);
            $this->assertTrue(isset($httpOutcome['session'][Auth::guard('web')->getName()]));
            $this->assertFalse(Storage::disk('local')->exists($workbook['storage_path']));
        }
    }

    public static function httpOperations(): array
    {
        return ['workbook replacement' => ['replacement', 'replace_workbook:combined'], 'remapping' => ['mapping', 'change_mapping'], 're-extraction' => ['reextract', 'reextract_dataset'], 'workspace reset' => ['reset', 'reset_workspace']];
    }

    private function startHttp(string $operation, array $dataset, array $workbook, array $configuration, array $acknowledgement, string $sessionId, string $name, ?string $directory = null): array
    {
        $request = match ($operation) {
            'replacement' => ['uri' => '/acceptance-matcher/workbooks', 'method' => 'POST', 'body' => ['slot' => 'combined', 'upload_mode' => 'workbook', 'acknowledgement' => $acknowledgement], 'upload_path' => Storage::disk('local')->path($workbook['storage_path'])],
            'mapping' => ['uri' => '/acceptance-matcher/mapping/validate', 'method' => 'POST', 'body' => [...$this->targetConfiguration($configuration), 'acknowledgement' => $acknowledgement]],
            'reextract' => ['uri' => '/acceptance-matcher/datasets', 'method' => 'POST', 'body' => ['acknowledgement' => $acknowledgement]],
            'reset' => ['uri' => '/acceptance-matcher/workbooks', 'method' => 'DELETE', 'body' => ['acknowledgement' => $acknowledgement]],
        };

        return $this->start('tests/Support/acceptance-http-lifecycle-worker.php', $dataset, [...$request, 'session_id' => $sessionId], $name, $directory);
    }

    private function startService(array $dataset, array $values, string $name, ?string $directory = null): array
    {
        return $this->start('tests/Support/acceptance-lifecycle-worker.php', $dataset, $values, $name, $directory);
    }

    private function start(string $worker, array $dataset, array $values, string $name, ?string $directory): array
    {
        $directory ??= sys_get_temp_dir().DIRECTORY_SEPARATOR.'acceptance-http-race-'.bin2hex(random_bytes(6));
        if (! is_dir($directory)) {
            mkdir($directory);
        }
        $payload = [...$values, 'dataset' => $dataset, 'database_path' => $dataset['_test_database_path'], 'ready' => $directory."/ready-{$name}", 'go' => $directory."/go-{$name}", 'attempted' => $directory."/attempted-{$name}", 'held' => $directory."/held-{$name}", 'release' => $directory."/release-{$name}", 'outcome' => $directory."/outcome-{$name}"];
        $pipes = [];
        $process = proc_open([PHP_BINARY, base_path($worker), base64_encode(json_encode($payload, JSON_THROW_ON_ERROR))], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
        $this->assertIsResource($process);
        $this->waitFor($payload['ready']);

        return [$directory, [$process, $pipes]];
    }

    private function goToHeld(string $directory, string $name): void
    {
        file_put_contents($directory."/go-{$name}", 'go');
        $this->waitFor($directory."/held-{$name}");
    }

    private function goToAttempted(string $directory, string $name): void
    {
        file_put_contents($directory."/go-{$name}", 'go');
        $this->waitFor($directory."/attempted-{$name}");
    }

    private function waitFor(string $path): void
    {
        $deadline = microtime(true) + 15;
        while (! is_file($path) && microtime(true) < $deadline) {
            usleep(5_000);
        }
        $outcome = dirname($path).'/outcome-'.substr(basename($path), strpos(basename($path), '-') + 1);
        $message = is_file($outcome) ? (string) file_get_contents($outcome) : '';
        $this->assertFileExists($path, $message);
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

    private function createSharedSession(User $user, array $dataset, array $workbook, array $configuration): string
    {
        config(['session.driver' => 'file', 'session.encrypt' => false]);
        $id = bin2hex(random_bytes(20));
        $handler = new FileSessionHandler(app('files'), config('session.files'), 120);
        $handler->write($id, json_encode([Auth::guard('web')->getName() => $user->id, '_token' => bin2hex(random_bytes(20)), 'acceptance' => ['dataset' => $dataset, 'workbooks' => ['combined' => $workbook], 'configuration' => $configuration, 'validated' => true]], JSON_THROW_ON_ERROR));

        return $id;
    }

    private function acknowledgement(User $user, array $dataset, string $runId, string $action, string $reviewRevision, string $operation, array $configuration): array
    {
        $acknowledgement = ['action' => $action, 'workspace_id' => 'acceptance:'.$user->id, 'dataset_id' => $dataset['id'], 'run_id' => $runId, 'source_revision' => $dataset['source_revision'], 'review_state_revision' => $reviewRevision];
        if ($operation === 'mapping') {
            $acknowledgement['target_revision'] = hash('sha256', json_encode($this->targetConfiguration($configuration), JSON_THROW_ON_ERROR));
        } elseif ($operation === 'reextract') {
            $acknowledgement['target_revision'] = hash('sha256', json_encode($configuration, JSON_THROW_ON_ERROR));
        }

        return $acknowledgement;
    }

    private function targetConfiguration(array $configuration): array
    {
        $configuration['aim']['columns']['aircraft'] = 'D';

        return $configuration;
    }

    private function assertCounters(array $summary): void
    {
        $this->assertSame($summary['total_aim'], $summary['matched'] + $summary['needs_review'] + $summary['unmatched']);
        $this->assertSame($summary['matched'], $summary['automatically_matched'] + $summary['manually_confirmed']);
    }

    private function assertNoSqliteArtifacts(array $dataset): void
    {
        foreach (['', '-journal', '-wal', '-shm'] as $suffix) {
            $this->assertFalse(Storage::disk('local')->exists($dataset['storage_path'].$suffix));
        }
    }

    private function fixture(string $name): array
    {
        $user = User::factory()->create();
        [$workbook, $configuration] = $this->workbook($user->id, $name);
        $id = substr(hash('sha256', $name), 0, 8).'-5555-4555-8555-555555555555';
        $path = "acceptance-datasets/{$user->id}/{$id}.sqlite";
        Storage::disk('local')->makeDirectory("acceptance-datasets/{$user->id}");
        Storage::disk('local')->delete([$path, $path.'-journal', $path.'-wal', $path.'-shm']);
        $database = new PDO('sqlite:'.Storage::disk('local')->path($path));
        $database->exec('CREATE TABLE records (record_id TEXT PRIMARY KEY, role TEXT NOT NULL, row_number INTEGER NOT NULL, source_json TEXT NOT NULL, original_json TEXT NOT NULL, normalized_json TEXT NOT NULL, validation_json TEXT NOT NULL, cell_metadata_json TEXT NOT NULL, normalized_flight TEXT, normalized_aircraft TEXT, normalized_date TEXT, flight_log_number TEXT, status TEXT NOT NULL, is_duplicate INTEGER NOT NULL DEFAULT 0, duplicate_group TEXT); CREATE INDEX records_keys ON records(role,normalized_flight,normalized_date,normalized_aircraft);');
        foreach ([['aim-1', 'aim', 2, '5J001', '2026-12-10', ''], ['aim-2', 'aim', 3, '5J002', '2026-12-10', ''], ['etl-1', 'etl', 2, '5J001', '2026-12-11', '0000001'], ['etl-1b', 'etl', 4, '5J001', '2036-12-11', '0000011'], ['etl-2', 'etl', 3, '5J002', '2026-12-11', '0000002'], ['etl-2b', 'etl', 5, '5J002', '2036-12-11', '0000012']] as [$recordId, $role, $row, $flight, $date, $log]) {
            $field = $role === 'aim' ? 'departure_date' : 'acceptance_date';
            $original = [$field => $date, 'aircraft' => 'RP-C1001', 'flight_number' => $flight, 'user_sign' => 'USER', 'flight_log_number' => $log];
            $statement = $database->prepare('INSERT INTO records VALUES(:id,:role,:row,:source,:original,:normalized,:validation,"{}",:flight,"RP-C1001",:date,:log,"valid",0,NULL)');
            $statement->execute([':id' => $recordId, ':role' => $role, ':row' => $row, ':source' => json_encode(['row_number' => $row]), ':original' => json_encode($original), ':normalized' => json_encode($original), ':validation' => json_encode(['status' => 'valid', 'issues' => []]), ':flight' => $flight, ':date' => $date, ':log' => $log]);
        }
        $dataset = ['id' => $id, 'owner_id' => $user->id, 'storage_path' => $path, 'source_revision' => str_repeat('a', 64), 'expires_at' => now()->addHour()->toIso8601String()];
        $authPath = Storage::disk('local')->path('testing/'.substr(hash('sha256', $name), 0, 16).'-auth.sqlite');
        Storage::disk('local')->makeDirectory('testing');
        @unlink($authPath);
        $auth = new PDO('sqlite:'.$authPath);
        $auth->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL, email TEXT NOT NULL, password TEXT NOT NULL, role TEXT NOT NULL, is_active INTEGER NOT NULL, created_at TEXT, updated_at TEXT)');
        $insertUser = $auth->prepare('INSERT INTO users VALUES(:id,:name,:email,:password,"user",1,:created,:updated)');
        $insertUser->execute([':id' => $user->id, ':name' => $user->name, ':email' => $user->email, ':password' => $user->password, ':created' => now()->toDateTimeString(), ':updated' => now()->toDateTimeString()]);
        $dataset['_test_database_path'] = $authPath;
        $matching = app(AcceptanceMatchingService::class);
        $run = $matching->match($dataset);
        $results = $matching->results($dataset, 1, '', 'needs_review')['data'];
        $confirmations = array_map(fn (array $result): array => ['result_id' => $result['result_id'], 'run_id' => $run['run_id'], 'etl_record_id' => $matching->candidates($dataset, $result['result_id'], 1)['data'][0]['etl_record_id']], $results);

        return [$user, $dataset, $run['run_id'], $confirmations, $workbook, $configuration];
    }

    private function workbook(int $ownerId, string $name): array
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('AIM')->fromArray([['Dep. Date', 'A/C', 'Flight', 'Aircraft Alt'], ['2026-12-10', 'RP-C1001', '5J001', 'RP-C1001'], ['2026-12-10', 'RP-C1001', '5J002', 'RP-C1001']]);
        $book->createSheet()->setTitle('ETL')->fromArray([['Acceptance Date', 'Aircraft', 'Flight Number', 'User Sign', 'FlightLogNo'], ['2026-12-11', 'RP-C1001', '5J001', 'USER', '0000001'], ['2026-12-11', 'RP-C1001', '5J002', 'USER', '0000002']]);
        $temporary = tempnam(sys_get_temp_dir(), 'acceptance-http-race-').'.xlsx';
        (new Xlsx($book))->save($temporary);
        $book->disconnectWorksheets();
        $id = substr(hash('sha256', $name.'-workbook'), 0, 8).'-9999-4999-8999-999999999999';
        $path = "acceptance/{$ownerId}/{$id}.xlsx";
        Storage::disk('local')->put($path, file_get_contents($temporary));
        unlink($temporary);
        $workbook = ['id' => $id, 'owner_id' => $ownerId, 'original_name' => 'workspace.xlsx', 'size' => Storage::disk('local')->size($path), 'storage_path' => $path, 'created_at' => now()->toIso8601String(), 'expires_at' => now()->addHour()->toIso8601String(), 'worksheets' => [['id' => 'sheet-0', 'name' => 'AIM', 'rows' => 3, 'columns' => 4, 'visibility' => 'visible'], ['id' => 'sheet-1', 'name' => 'ETL', 'rows' => 3, 'columns' => 5, 'visibility' => 'visible']]];
        $configuration = ['upload_mode' => 'workbook', 'aim' => ['workbook_id' => $id, 'worksheet_id' => 'sheet-0', 'header_row' => 1, 'columns' => ['departure_date' => 'A', 'aircraft' => 'B', 'flight_number' => 'C']], 'etl' => ['workbook_id' => $id, 'worksheet_id' => 'sheet-1', 'header_row' => 1, 'columns' => ['acceptance_date' => 'A', 'aircraft' => 'B', 'flight_number' => 'C', 'user_sign' => 'D', 'flight_log_number' => 'E']]];

        return [$workbook, $configuration];
    }
}
