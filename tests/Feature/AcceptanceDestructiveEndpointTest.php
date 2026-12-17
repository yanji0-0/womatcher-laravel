<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AcceptanceMatchingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PDO;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AcceptanceDestructiveEndpointTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('replacementSlots')]
    public function test_workbook_replacement_endpoints_enforce_acknowledgement_and_clean_rejected_staging(string $slot, string $mode): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        [$dataset, $runId, $resultId] = $this->reviewedDataset($user->id);
        [$workbook] = $this->workbook($user->id);
        $workbooks = $slot === 'combined' ? ['combined' => $workbook] : [$slot => $workbook];
        $this->actingAs($user)->withSession(['acceptance.dataset' => $dataset, 'acceptance.workbooks' => $workbooks]);
        $service = app(AcceptanceMatchingService::class);
        $state = $service->summary($dataset);
        $action = "replace_workbook:{$slot}";
        $valid = ['action' => $action, 'workspace_id' => 'acceptance:'.$user->id, 'dataset_id' => $dataset['id'], 'run_id' => $runId, 'source_revision' => $dataset['source_revision'], 'review_state_revision' => $state['review_state_revision']];
        $invalid = [[], [...$valid, 'action' => 'wrong'], [...$valid, 'dataset_id' => 'wrong'], [...$valid, 'run_id' => '11111111-1111-4111-8111-111111111111'], [...$valid, 'source_revision' => str_repeat('b', 64)], [...$valid, 'review_state_revision' => str_repeat('0', 64)]];
        $filesBefore = Storage::disk('local')->allFiles("acceptance/{$user->id}");

        foreach ($invalid as $acknowledgement) {
            $this->post(route('acceptance.workbooks.store'), ['file' => $this->uploadedWorkbook($workbook), 'slot' => $slot, 'upload_mode' => $mode, 'acknowledgement' => $acknowledgement], ['Accept' => 'application/json'])->assertConflict();
            $this->assertSame($filesBefore, Storage::disk('local')->allFiles("acceptance/{$user->id}"));
            $this->assertTrue(Storage::disk('local')->exists($dataset['storage_path']));
            $this->assertSame($runId, $service->summary($dataset)['run_id']);
            $this->assertSame(1, $service->summary($dataset)['manual_confirmation_count']);
            $this->assertCount(1, $service->history($dataset, $resultId));
        }

        $response = $this->post(route('acceptance.workbooks.store'), ['file' => $this->uploadedWorkbook($workbook), 'slot' => $slot, 'upload_mode' => $mode, 'acknowledgement' => $valid], ['Accept' => 'application/json'])->assertOk();
        $this->assertNotSame($workbook['id'], $response->json('workbook.id'));
        $this->assertFalse(Storage::disk('local')->exists($dataset['storage_path']));
        $this->assertFalse(Storage::disk('local')->exists($workbook['storage_path']));
    }

    public static function replacementSlots(): array
    {
        return ['AIM replacement' => ['aim', 'separate'], 'ETL replacement' => ['etl', 'separate'], 'combined replacement' => ['combined', 'workbook']];
    }

    #[DataProvider('endpoints')]
    public function test_reviewed_destructive_endpoints_enforce_exact_acknowledgement_and_preserve_rejected_state(string $operation, string $action, int $rejectionStatus): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        [$dataset, $runId, $resultId] = $this->reviewedDataset($user->id);
        [$workbook, $configuration] = $this->workbook($user->id);
        $this->actingAs($user)->withSession(['acceptance.dataset' => $dataset, 'acceptance.workbooks' => ['combined' => $workbook], 'acceptance.configuration' => $configuration, 'acceptance.validated' => true]);
        $service = app(AcceptanceMatchingService::class);
        $state = $service->summary($dataset);
        $valid = ['action' => $action, 'workspace_id' => 'acceptance:'.$user->id, 'dataset_id' => $dataset['id'], 'run_id' => $runId, 'source_revision' => $dataset['source_revision'], 'review_state_revision' => $state['review_state_revision']];
        $target = $this->targetConfiguration($operation, $configuration);
        if ($target !== null) {
            $valid['target_revision'] = hash('sha256', json_encode($target, JSON_THROW_ON_ERROR));
        }
        $invalid = [
            'missing' => [],
            'wrong action' => [...$valid, 'action' => 'wrong'],
            'wrong workspace' => [...$valid, 'workspace_id' => 'acceptance:999999'],
            'wrong dataset' => [...$valid, 'dataset_id' => 'wrong'],
            'obsolete run' => [...$valid, 'run_id' => '11111111-1111-4111-8111-111111111111'],
            'obsolete source' => [...$valid, 'source_revision' => str_repeat('b', 64)],
            'obsolete review state' => [...$valid, 'review_state_revision' => str_repeat('0', 64)],
        ];
        if ($target !== null) {
            $invalid['wrong target configuration'] = [...$valid, 'target_revision' => str_repeat('f', 64)];
        }

        foreach ($invalid as $label => $acknowledgement) {
            $this->perform($operation, $dataset, $workbook, $configuration, $acknowledgement)->assertStatus($rejectionStatus, $label);
            $this->assertTrue(Storage::disk('local')->exists($dataset['storage_path']), $label);
            $this->assertTrue(Storage::disk('local')->exists($workbook['storage_path']), $label);
            $after = $service->summary($dataset);
            $this->assertSame($runId, $after['run_id'], $label);
            $this->assertSame(1, $after['manual_confirmation_count'], $label);
            $this->assertCount(1, $service->history($dataset, $resultId), $label);
            $this->assertSame($after['summary']['total_aim'], $after['summary']['matched'] + $after['summary']['needs_review'] + $after['summary']['unmatched'], $label);
        }

        $this->perform($operation, $dataset, $workbook, $configuration, $valid)->assertOk();
        if ($operation === 'rerun') {
            $this->assertNotSame($runId, $service->summary($dataset)['run_id']);
            $this->assertSame(0, $service->summary($dataset)['manual_confirmation_count']);
        } else {
            $this->assertFalse(Storage::disk('local')->exists($dataset['storage_path']));
        }
    }

    /** @return array<string, array{string, string, int}> */
    public static function endpoints(): array
    {
        return ['explicit dataset deletion' => ['delete', 'delete_dataset', 409], 'workbook removal' => ['remove', 'remove_workbook:combined', 409], 'workspace reset' => ['reset', 'reset_workspace', 409], 'worksheet change' => ['mapping_worksheet', 'change_mapping', 409], 'header-row change' => ['mapping_header', 'change_mapping', 409], 'column remapping' => ['mapping_column', 'change_mapping', 409], 'dataset re-extraction' => ['reextract', 'reextract_dataset', 409], 'matching rerun' => ['rerun', 'rerun_matching', 422]];
    }

    private function perform(string $operation, array $dataset, array $workbook, array $configuration, array $acknowledgement): TestResponse
    {
        return match ($operation) {
            'delete' => $this->deleteJson(route('acceptance.datasets.destroy', $dataset['id']), ['acknowledgement' => $acknowledgement]),
            'remove' => $this->deleteJson(route('acceptance.workbooks.destroy', $workbook['id']), ['acknowledgement' => $acknowledgement]),
            'reset' => $this->deleteJson(route('acceptance.workbooks.reset'), ['acknowledgement' => $acknowledgement]),
            'mapping_worksheet', 'mapping_header', 'mapping_column' => $this->postJson(route('acceptance.mapping.validate'), [...$this->targetConfiguration($operation, $configuration), 'acknowledgement' => $acknowledgement]),
            'reextract' => $this->postJson(route('acceptance.datasets.store'), ['acknowledgement' => $acknowledgement]),
            'rerun' => $this->postJson(route('acceptance.matches.store', $dataset['id']), ['reset_confirmations' => true, 'acknowledgement' => $acknowledgement]),
        };
    }

    private function targetConfiguration(string $operation, array $configuration): ?array
    {
        if ($operation === 'reextract') {
            return $configuration;
        }
        if (! str_starts_with($operation, 'mapping_')) {
            return null;
        }
        $target = $configuration;
        if ($operation === 'mapping_worksheet') {
            $target['aim']['worksheet_id'] = 'sheet-2';
        } elseif ($operation === 'mapping_header') {
            $target['aim']['header_row'] = 2;
        } else {
            $target['aim']['columns']['aircraft'] = 'D';
        }

        return $target;
    }

    private function workbook(int $ownerId): array
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('AIM')->fromArray([['Dep. Date', 'A/C', 'Flight', 'Aircraft Alt'], ['2026-12-10', 'RP-C1001', '5J001', 'RP-C1001'], ['2026-12-10', 'RP-C1001', '5J001', 'RP-C1001']]);
        $book->createSheet()->setTitle('ETL')->fromArray([['Acceptance Date', 'Aircraft', 'Flight Number', 'User Sign', 'FlightLogNo'], ['2026-12-11', 'RP-C1001', '5J001', 'USER', '0000001']]);
        $book->createSheet()->setTitle('AIM Alternative')->fromArray([['Dep. Date', 'A/C', 'Flight', 'Aircraft Alt'], ['2026-12-10', 'RP-C1001', '5J001', 'RP-C1001']]);
        $temporary = tempnam(sys_get_temp_dir(), 'acceptance-http-').'.xlsx';
        (new Xlsx($book))->save($temporary);
        $book->disconnectWorksheets();
        $id = '99999999-9999-4999-8999-999999999999';
        $path = "acceptance/{$ownerId}/{$id}.xlsx";
        Storage::disk('local')->put($path, file_get_contents($temporary));
        unlink($temporary);
        $workbook = ['id' => $id, 'owner_id' => $ownerId, 'original_name' => 'workspace.xlsx', 'size' => Storage::disk('local')->size($path), 'storage_path' => $path, 'created_at' => now()->toIso8601String(), 'expires_at' => now()->addHour()->toIso8601String(), 'worksheets' => [['id' => 'sheet-0', 'name' => 'AIM', 'rows' => 3, 'columns' => 4, 'visibility' => 'visible'], ['id' => 'sheet-1', 'name' => 'ETL', 'rows' => 2, 'columns' => 5, 'visibility' => 'visible'], ['id' => 'sheet-2', 'name' => 'AIM Alternative', 'rows' => 2, 'columns' => 4, 'visibility' => 'visible']]];
        $configuration = ['upload_mode' => 'workbook', 'aim' => ['workbook_id' => $id, 'worksheet_id' => 'sheet-0', 'header_row' => 1, 'columns' => ['departure_date' => 'A', 'aircraft' => 'B', 'flight_number' => 'C']], 'etl' => ['workbook_id' => $id, 'worksheet_id' => 'sheet-1', 'header_row' => 1, 'columns' => ['acceptance_date' => 'A', 'aircraft' => 'B', 'flight_number' => 'C', 'user_sign' => 'D', 'flight_log_number' => 'E']]];

        return [$workbook, $configuration];
    }

    private function uploadedWorkbook(array $workbook): UploadedFile
    {
        $temporary = tempnam(sys_get_temp_dir(), 'acceptance-replace-').'.xlsx';
        copy(Storage::disk('local')->path($workbook['storage_path']), $temporary);

        return new UploadedFile($temporary, 'replacement.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    /** @return array{array<string, mixed>, string, string} */
    private function reviewedDataset(int $ownerId): array
    {
        $dataset = ['id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'owner_id' => $ownerId, 'storage_path' => "acceptance-datasets/{$ownerId}/review.sqlite", 'source_revision' => str_repeat('a', 64), 'expires_at' => now()->addHour()->toIso8601String()];
        Storage::disk('local')->makeDirectory("acceptance-datasets/{$ownerId}");
        $database = new PDO('sqlite:'.Storage::disk('local')->path($dataset['storage_path']));
        $database->exec('CREATE TABLE records (record_id TEXT PRIMARY KEY, role TEXT NOT NULL, row_number INTEGER NOT NULL, source_json TEXT NOT NULL, original_json TEXT NOT NULL, normalized_json TEXT NOT NULL, validation_json TEXT NOT NULL, cell_metadata_json TEXT NOT NULL, normalized_flight TEXT, normalized_aircraft TEXT, normalized_date TEXT, flight_log_number TEXT, status TEXT NOT NULL, is_duplicate INTEGER NOT NULL DEFAULT 0, duplicate_group TEXT); CREATE INDEX records_keys ON records(role,normalized_flight,normalized_date,normalized_aircraft);');
        foreach ([['aim-1', 'aim', '2026-12-10'], ['etl-1', 'etl', '2026-12-11'], ['etl-2', 'etl', '2036-12-11']] as [$id, $role, $date]) {
            $field = $role === 'aim' ? 'departure_date' : 'acceptance_date';
            $original = [$field => $date, 'aircraft' => 'RP-C1001', 'flight_number' => '5J001', 'user_sign' => 'USER', 'flight_log_number' => '0000001'];
            $statement = $database->prepare('INSERT INTO records VALUES(:id,:role,2,:source,:original,:normalized,:validation,"{}","5J001","RP-C1001",:date,:log,"valid",0,NULL)');
            $statement->execute([':id' => $id, ':role' => $role, ':source' => json_encode(['row_number' => 2]), ':original' => json_encode($original), ':normalized' => json_encode($original), ':validation' => json_encode(['status' => 'valid', 'issues' => []]), ':date' => $date, ':log' => $role === 'etl' ? '0000001' : '']);
        }
        $service = app(AcceptanceMatchingService::class);
        $run = $service->match($dataset);
        $result = $service->results($dataset, 1, '', 'needs_review')['data'][0];
        $candidate = $service->candidates($dataset, $result['result_id'], 1)['data'][0];
        $service->confirm($dataset, $result['result_id'], $run['run_id'], $candidate['etl_record_id'], 1, $ownerId, null);

        return [$dataset, $run['run_id'], $result['result_id']];
    }
}
