<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class AcceptanceWorkspaceControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_an_authenticated_empty_workspace_without_private_state(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->getJson(route('acceptance.workspace.show'));

        $response->assertOk()->assertJsonPath('workspace.workspace_id', 'acceptance:'.$user->id)->assertJsonPath('workspace.stage', 'empty')->assertJsonPath('workspace.dataset', null)->assertJsonPath('workspace.matching', null)->assertJsonMissingPath('workspace.storage_path');
    }

    public function test_requires_an_active_authenticated_user(): void
    {
        $this->getJson(route('acceptance.workspace.show'))->assertUnauthorized();
        $this->actingAs(User::factory()->create(['is_active' => false]))->getJson(route('acceptance.workspace.show'))->assertRedirect(route('login'))->assertSessionHasErrors('email', 'Your account is inactive. Contact an administrator.');
    }

    public function test_restores_every_persisted_stage_without_creating_confirmation_side_effects(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $this->actingAs($user);
        $workbook = $this->post(route('acceptance.workbooks.store'), ['file' => $this->workbook(), 'slot' => 'combined', 'upload_mode' => 'workbook'])->assertOk()->json('workbook');
        $configuration = $this->configuration($workbook['id']);

        $this->getJson(route('acceptance.workspace.show'))->assertOk()->assertJsonPath('workspace.stage', 'uploaded')->assertJsonPath('workspace.workbooks.combined.original_name', 'restore-combined.xlsx');
        $this->postJson(route('acceptance.mapping.validate'), $configuration)->assertOk();
        $this->getJson(route('acceptance.workspace.show'))->assertOk()->assertJsonPath('workspace.stage', 'mapped')->assertJsonPath('workspace.configuration.aim.header_row', 1)->assertJsonPath('workspace.configuration.etl.columns.flight_log_number', 'E');
        $datasetId = $this->postJson(route('acceptance.datasets.store'))->assertOk()->json('dataset.id');
        $this->getJson(route('acceptance.workspace.show'))->assertOk()->assertJsonPath('workspace.stage', 'extracted')->assertJsonPath('workspace.dataset.id', $datasetId)->assertJsonPath('workspace.dataset.summaries.aim.total', 2)->assertJsonMissingPath('workspace.dataset.storage_path');

        $matching = $this->postJson(route('acceptance.matches.store', $datasetId))->assertOk();
        $review = $this->getJson(route('acceptance.matches.index', $datasetId).'?classification=needs_review')->assertOk();
        $resultId = $review->json('results.data.0.result_id');
        $candidate = $this->getJson(route('acceptance.matches.candidates', [$datasetId, $resultId]))->assertOk()->json('candidates.data.0');
        $this->postJson(route('acceptance.matches.confirm', [$datasetId, $resultId]), ['run_id' => $matching->json('matching.run_id'), 'etl_record_id' => $candidate['etl_record_id'], 'expected_revision' => $review->json('results.data.0.revision'), 'note' => 'Restored confirmation'])->assertOk();
        $historyBefore = $this->getJson(route('acceptance.matches.history', [$datasetId, $resultId]))->assertOk()->json('history');

        $restored = $this->getJson(route('acceptance.workspace.show'));
        $restored->assertOk()->assertJsonPath('workspace.stage', 'matched')->assertJsonPath('workspace.matching.run_id', $matching->json('matching.run_id'))->assertJsonPath('workspace.matching.summary.total_aim', 2)->assertJsonPath('workspace.matching.summary.matched', 2)->assertJsonPath('workspace.matching.summary.automatically_matched', 1)->assertJsonPath('workspace.matching.summary.manually_confirmed', 1)->assertJsonPath('workspace.matching.summary.needs_review', 0)->assertJsonMissingPath('workspace.dataset.owner_id')->assertJsonMissingPath('workspace.workbooks.combined.storage_path');
        $this->assertCount(1, $historyBefore);
        $this->assertSame($historyBefore, $this->getJson(route('acceptance.matches.history', [$datasetId, $resultId]))->assertOk()->json('history'));
        $this->assertSame($datasetId, session('acceptance.dataset.id'));
    }

    public function test_expired_dataset_returns_recovery_without_recreation_or_lifetime_extension(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create());
        $workbook = $this->post(route('acceptance.workbooks.store'), ['file' => $this->workbook(), 'slot' => 'combined', 'upload_mode' => 'workbook'])->assertOk()->json('workbook');
        $this->postJson(route('acceptance.mapping.validate'), $this->configuration($workbook['id']))->assertOk();
        $this->postJson(route('acceptance.datasets.store'))->assertOk();
        $dataset = session('acceptance.dataset');
        $dataset['expires_at'] = now()->subMinute()->toIso8601String();
        session()->put('acceptance.dataset', $dataset);

        $this->getJson(route('acceptance.workspace.show'))->assertOk()->assertJsonPath('workspace.stage', 'mapped')->assertJsonPath('workspace.dataset', null)->assertJsonPath('workspace.matching', null)->assertJsonPath('workspace.recovery.code', 'dataset_unavailable');
        $this->assertNull(session('acceptance.dataset'));
        Storage::disk('local')->assertMissing($dataset['storage_path']);
    }

    public function test_missing_temporary_workbook_is_not_restored_or_exposed(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $workbook = [
            'id' => '11111111-1111-4111-8111-111111111111',
            'owner_id' => $user->id,
            'original_name' => 'missing.xlsx',
            'storage_path' => 'acceptance/'.$user->id.'/missing.xlsx',
            'expires_at' => now()->addHour()->toIso8601String(),
            'worksheets' => [],
        ];

        $response = $this->actingAs($user)->withSession(['acceptance.workbooks' => ['combined' => $workbook]])->getJson(route('acceptance.workspace.show'));

        $response->assertOk()->assertJsonPath('workspace.stage', 'empty')->assertJsonPath('workspace.workbooks', [])->assertJsonPath('workspace.recovery.code', 'workbook_unavailable')->assertJsonMissingPath('workspace.workbooks.combined.storage_path');
    }

    private function workbook(): UploadedFile
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('AIM_Flight Number')->fromArray([['Dep. Date', 'A/C', 'Flight'], ['2026-12-10', 'RP-C1001', '5J001'], ['2026-12-10', 'RP-C1002', '5J002']]);
        $book->createSheet()->setTitle('ETL_Flight Number')->fromArray([['acceptance date', 'aircraft', 'etl_flightnumber', 'user sign', 'flightlogno_i'], ['2026-12-10', 'RP-C1001', '5J001', 'RESTORE AUTO', '0001001'], ['2026-12-11', 'RP-C1002', '5J002', 'RESTORE REVIEW', '0001002'], ['2036-12-11', 'RP-C1002', '5J002', 'RESTORE ALTERNATE', '0001022']]);
        $path = tempnam(sys_get_temp_dir(), 'acceptance-restore-').'.xlsx';
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return new UploadedFile($path, 'restore-combined.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    /** @return array<string, mixed> */
    private function configuration(string $workbookId): array
    {
        return ['upload_mode' => 'workbook', 'aim' => ['workbook_id' => $workbookId, 'worksheet_id' => 'sheet-0', 'header_row' => 1, 'columns' => ['departure_date' => 'A', 'aircraft' => 'B', 'flight_number' => 'C']], 'etl' => ['workbook_id' => $workbookId, 'worksheet_id' => 'sheet-1', 'header_row' => 1, 'columns' => ['acceptance_date' => 'A', 'aircraft' => 'B', 'flight_number' => 'C', 'user_sign' => 'D', 'flight_log_number' => 'E']]];
    }
}
