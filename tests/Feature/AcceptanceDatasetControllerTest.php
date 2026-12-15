<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class AcceptanceDatasetControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_extracts_normalizes_validates_and_paginates_private_datasets(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        [$workbook, $configuration] = $this->workflow($user->id);

        $response = $this->actingAs($user)->withSession(['acceptance.workbooks' => ['combined' => $workbook], 'acceptance.configuration' => $configuration, 'acceptance.validated' => true])->postJson(route('acceptance.datasets.store'));

        $response->assertOk()->assertJsonPath('dataset.summaries.aim.total', 2)->assertJsonPath('dataset.summaries.aim.duplicates', 2)->assertJsonPath('dataset.summaries.etl.warning', 2);
        $identifier = $response->json('dataset.id');
        $records = $this->getJson(route('acceptance.datasets.records', $identifier).'?role=aim&status=warning&duplicate=yes');
        $records->assertOk()->assertJsonPath('records.total', 2)->assertJsonPath('records.data.0.normalized.flight_number', '5J0123')->assertJsonPath('records.data.0.source.row_number', 2)->assertJsonPath('records.data.0.validation.status', 'warning')->assertJsonPath('records.data.0.validation.issues.0.code', 'duplicate_source_record');
        $recordId = $records->json('records.data.0.record_id');
        $this->getJson(route('acceptance.datasets.records.show', [$identifier, $recordId]))->assertOk()->assertJsonPath('record.cell_metadata.flight_number.cell', 'C2');
        $this->getJson(route('acceptance.datasets.records', $identifier).'?role=etl&status=warning')->assertOk()->assertJsonPath('records.total', 2)->assertJsonPath('records.data.1.validation.issues.0.code', 'duplicate_flight_log_number');
    }

    public function test_rejects_unvalidated_and_cross_user_dataset_requests(): void
    {
        $this->actingAs(User::factory()->create())->postJson(route('acceptance.datasets.store'))->assertUnprocessable();
        $this->getJson(route('acceptance.datasets.records', 'unknown').'?role=aim')->assertNotFound();
    }

    public function test_rejects_expired_datasets_and_cleans_up_rejected_workloads(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        [$workbook, $configuration] = $this->workflow($user->id);

        config(['acceptance.max_extraction_rows_per_source' => 1]);
        $this->actingAs($user)->withSession([
            'acceptance.workbooks' => ['combined' => $workbook],
            'acceptance.configuration' => $configuration,
            'acceptance.validated' => true,
        ])->postJson(route('acceptance.datasets.store'))->assertUnprocessable();

        $this->assertSame([], array_values(array_filter(Storage::disk('local')->allFiles(), fn (string $path): bool => str_starts_with($path, 'acceptance-datasets/'))));

        config(['acceptance.max_extraction_rows_per_source' => 10_000]);
        $response = $this->postJson(route('acceptance.datasets.store'))->assertOk();
        $dataset = session('acceptance.dataset');
        $dataset['expires_at'] = now()->subMinute()->toIso8601String();
        session()->put('acceptance.dataset', $dataset);

        $this->getJson(route('acceptance.datasets.records', $response->json('dataset.id')).'?role=aim')->assertGone();
    }

    public function test_representative_extraction_stays_within_the_production_resource_budget(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();

        foreach ([100, 500, 2_000] as $rowsPerSource) {
            [$workbook, $configuration] = $this->benchmarkWorkflow($user->id, $rowsPerSource);
            $response = $this->actingAs($user)->withSession([
                'acceptance.workbooks' => ['combined' => $workbook],
                'acceptance.configuration' => $configuration,
                'acceptance.validated' => true,
            ])->postJson(route('acceptance.datasets.store'));

            $response->assertOk()
                ->assertJsonPath('dataset.summaries.aim.total', $rowsPerSource)
                ->assertJsonPath('dataset.summaries.etl.total', $rowsPerSource);

            $dataset = session('acceptance.dataset');
            $previewStartedAt = hrtime(true);
            $this->getJson(route('acceptance.datasets.records', $dataset['id']).'?role=aim')->assertOk();
            $previewDurationMilliseconds = (hrtime(true) - $previewStartedAt) / 1_000_000;
            $searchStartedAt = hrtime(true);
            $searchFlight = '5J'.str_pad((string) min(1_000, $rowsPerSource), 5, '0', STR_PAD_LEFT);
            $this->getJson(route('acceptance.datasets.records', $dataset['id']).'?role=etl&search='.$searchFlight.'&duplicate=no')->assertOk()->assertJsonPath('records.total', 1);
            $searchDurationMilliseconds = (hrtime(true) - $searchStartedAt) / 1_000_000;
            $metrics = [
                'rows_per_source' => $rowsPerSource,
                'batch_rows' => config('acceptance.extraction_batch_rows'),
                'duration_ms' => $response->json('dataset.duration_ms'),
                'peak_memory_bytes' => $response->json('dataset.peak_memory_bytes'),
                'dataset_bytes' => Storage::disk('local')->size($dataset['storage_path']),
                'preview_duration_ms' => round($previewDurationMilliseconds, 2),
                'search_duration_ms' => round($searchDurationMilliseconds, 2),
            ];

            fwrite(STDERR, 'ACCEPTANCE_BENCHMARK '.json_encode($metrics, JSON_THROW_ON_ERROR).PHP_EOL);
            $this->assertLessThanOrEqual(config('acceptance.extraction_time_budget_seconds') * 1_000, $metrics['duration_ms']);
            $this->assertLessThanOrEqual(config('acceptance.memory_safety_bytes'), $metrics['peak_memory_bytes']);
        }
    }

    private function workflow(int $owner): array
    {
        $book = new Spreadsheet;
        $aim = $book->getActiveSheet();
        $aim->setTitle('AIM_Flight Number');
        $aim->fromArray([['Dep. Date', 'A/C', 'Flight'], ['2026-12-10', 'rp-c1234', '5j0123'], ['2026-12-10', 'RP-C1234', '5J0123']]);
        $etl = $book->createSheet();
        $etl->setTitle('ETL_Flight Number');
        $etl->fromArray([['acceptance date', 'aircraft', 'etl_flightnumber', 'user sign', 'flightlogno_i'], ['2026-12-10', 'RP-C1234', '5J0123', '', '000123'], ['2026-12-11', 'RP-C5678', '5J0456', 'SYNTHETIC USER', '000123']]);
        $temporary = tempnam(sys_get_temp_dir(), 'dataset-').'.xlsx';
        (new Xlsx($book))->save($temporary);
        $book->disconnectWorksheets();
        $id = '33333333-3333-4333-8333-333333333333';
        $path = "acceptance/{$owner}/{$id}.xlsx";
        Storage::disk('local')->put($path, file_get_contents($temporary));
        unlink($temporary);
        $workbook = ['id' => $id, 'owner_id' => $owner, 'original_name' => 'combined.xlsx', 'size' => 1000, 'storage_path' => $path, 'created_at' => now()->toIso8601String(), 'expires_at' => now()->addHour()->toIso8601String(), 'worksheets' => [['id' => 'sheet-0', 'name' => 'AIM_Flight Number', 'rows' => 3, 'columns' => 3, 'visibility' => 'visible'], ['id' => 'sheet-1', 'name' => 'ETL_Flight Number', 'rows' => 3, 'columns' => 5, 'visibility' => 'visible']]];
        $configuration = ['upload_mode' => 'workbook', 'aim' => ['workbook_id' => $id, 'worksheet_id' => 'sheet-0', 'header_row' => 1, 'columns' => ['departure_date' => 'A', 'aircraft' => 'B', 'flight_number' => 'C']], 'etl' => ['workbook_id' => $id, 'worksheet_id' => 'sheet-1', 'header_row' => 1, 'columns' => ['acceptance_date' => 'A', 'aircraft' => 'B', 'flight_number' => 'C', 'user_sign' => 'D', 'flight_log_number' => 'E']]];

        return [$workbook, $configuration];
    }

    private function benchmarkWorkflow(int $owner, int $rowsPerSource): array
    {
        $book = new Spreadsheet;
        $aim = $book->getActiveSheet();
        $aim->setTitle('AIM_Flight Number');
        $aim->fromArray([['Dep. Date', 'A/C', 'Flight']]);
        $etl = $book->createSheet();
        $etl->setTitle('ETL_Flight Number');
        $etl->fromArray([['acceptance date', 'aircraft', 'etl_flightnumber', 'user sign', 'flightlogno_i']]);

        for ($index = 1; $index <= $rowsPerSource; $index++) {
            $row = $index + 1;
            $flight = '5J'.str_pad((string) $index, 5, '0', STR_PAD_LEFT);
            $aim->fromArray([['2026-12-10', 'RP-C1234', $flight]], null, "A{$row}");
            $etl->fromArray([['2026-12-10', 'RP-C1234', $flight, 'SYNTHETIC USER', str_pad((string) $index, 7, '0', STR_PAD_LEFT)]], null, "A{$row}");
        }

        $temporary = tempnam(sys_get_temp_dir(), 'dataset-benchmark-').'.xlsx';
        (new Xlsx($book))->save($temporary);
        $book->disconnectWorksheets();
        $id = '44444444-4444-4444-8444-444444444444';
        $path = "acceptance/{$owner}/{$id}.xlsx";
        Storage::disk('local')->put($path, file_get_contents($temporary));
        unlink($temporary);
        $workbook = [
            'id' => $id,
            'owner_id' => $owner,
            'original_name' => 'benchmark-combined.xlsx',
            'size' => Storage::disk('local')->size($path),
            'storage_path' => $path,
            'created_at' => now()->toIso8601String(),
            'expires_at' => now()->addHour()->toIso8601String(),
            'worksheets' => [
                ['id' => 'sheet-0', 'name' => 'AIM_Flight Number', 'rows' => $rowsPerSource + 1, 'columns' => 3, 'visibility' => 'visible'],
                ['id' => 'sheet-1', 'name' => 'ETL_Flight Number', 'rows' => $rowsPerSource + 1, 'columns' => 5, 'visibility' => 'visible'],
            ],
        ];
        $configuration = [
            'upload_mode' => 'workbook',
            'aim' => ['workbook_id' => $id, 'worksheet_id' => 'sheet-0', 'header_row' => 1, 'columns' => ['departure_date' => 'A', 'aircraft' => 'B', 'flight_number' => 'C']],
            'etl' => ['workbook_id' => $id, 'worksheet_id' => 'sheet-1', 'header_row' => 1, 'columns' => ['acceptance_date' => 'A', 'aircraft' => 'B', 'flight_number' => 'C', 'user_sign' => 'D', 'flight_log_number' => 'E']],
        ];

        return [$workbook, $configuration];
    }
}
