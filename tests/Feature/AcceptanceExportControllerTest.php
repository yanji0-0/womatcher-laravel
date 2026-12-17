<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AcceptanceMatchingService;
use App\Services\AcceptanceXlsxExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PDO;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;
use Tests\TestCase;

class AcceptanceExportControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_downloads_only_effective_matches_with_exact_headers_and_authoritative_original_values(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $dataset = $this->dataset($user->id);
        $matching = app(AcceptanceMatchingService::class);
        $run = $matching->match($dataset);
        $review = $matching->results($dataset, 1, '00002', 'needs_review')['data'][0];
        $candidate = $matching->candidates($dataset, $review['result_id'], 1)['data'][0];
        $matching->confirm($dataset, $review['result_id'], $run['run_id'], $candidate['etl_record_id'], 1, $user->id, 'Exported assignment');

        $response = $this->actingAs($user)->withSession(['acceptance.dataset' => $dataset])->get(route('acceptance.export.xlsx', $dataset['id']));

        $response->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
            ->assertHeader('content-disposition', 'attachment; filename=acceptance-matches.xlsx')
            ->assertHeader('cache-control', 'no-store, private')
            ->assertHeader('pragma', 'no-cache')
            ->assertHeader('x-content-type-options', 'nosniff');
        $path = tempnam(sys_get_temp_dir(), 'acceptance-export-');
        $spreadsheet = null;
        try {
            file_put_contents($path, $response->streamedContent());
            $spreadsheet = IOFactory::load($path);
            $sheet = $spreadsheet->getActiveSheet();
            $headers = array_map(fn (string $column): mixed => $sheet->getCell("{$column}1")->getValue(), range('A', 'E'));

            $this->assertSame(['Dep. Date', 'A/C', 'Flight', 'User Sign', 'FlightLogNo'], $headers);
            $this->assertSame(3, $sheet->getHighestDataRow());
            $this->assertSame(['10 Dec 2026', 'RP-C 0001', '05J-00001', '=SYNTHETIC', '0000001'], $sheet->rangeToArray('A2:E2')[0]);
            $this->assertSame(['2026-12-10', 'RP-C 0002', '05J-00002', null, '0000002'], $sheet->rangeToArray('A3:E3')[0]);
            foreach (range('A', 'E') as $column) {
                $this->assertSame(DataType::TYPE_STRING, $sheet->getCell("{$column}2")->getDataType());
            }
            $this->assertSame('A2', $sheet->getFreezePane());
            $this->assertSame('A1:E3', $sheet->getAutoFilter()->getRange());
        } finally {
            $spreadsheet?->disconnectWorksheets();
            unlink($path);
        }
    }

    public function test_rejects_unauthenticated_cross_user_expired_and_unmatched_exports(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $dataset = $this->dataset($owner->id, false);
        app(AcceptanceMatchingService::class)->match($dataset);

        $this->get(route('acceptance.export.xlsx', $dataset['id']))->assertRedirect(route('login'));
        $this->actingAs($other)->withSession(['acceptance.dataset' => $dataset])->getJson(route('acceptance.export.xlsx', $dataset['id']))->assertNotFound();
        $this->actingAs($owner)->withSession(['acceptance.dataset' => $dataset])->getJson(route('acceptance.export.xlsx', $dataset['id']))->assertUnprocessable()->assertJsonPath('error', 'There are no matched Acceptance records to export.');

        $dataset['expires_at'] = now()->subMinute()->toIso8601String();
        $this->withSession(['acceptance.dataset' => $dataset])->getJson(route('acceptance.export.xlsx', $dataset['id']))->assertGone();
    }

    public function test_fails_closed_when_no_current_run_or_assignment_integrity_is_inconsistent(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $dataset = $this->dataset($user->id);

        $this->actingAs($user)->withSession(['acceptance.dataset' => $dataset])->getJson(route('acceptance.export.xlsx', $dataset['id']))->assertConflict();

        app(AcceptanceMatchingService::class)->match($dataset);
        $database = new PDO('sqlite:'.Storage::disk('local')->path($dataset['storage_path']));
        $database->exec("UPDATE matching_results SET selected_etl_record_id=NULL WHERE classification='matched'");

        $this->getJson(route('acceptance.export.xlsx', $dataset['id']))->assertConflict()->assertJsonPath('error', 'The effective assignment state is inconsistent and is not export ready.');
    }

    public function test_inactive_user_cannot_export(): void
    {
        Storage::fake('local');
        $user = User::factory()->create(['is_active' => false]);
        $dataset = $this->dataset($user->id);
        app(AcceptanceMatchingService::class)->match($dataset);

        $this->actingAs($user)
            ->withSession(['acceptance.dataset' => $dataset])
            ->get(route('acceptance.export.xlsx', $dataset['id']))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');
    }

    public function test_repeated_exports_do_not_mutate_authoritative_dataset_state(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $dataset = $this->dataset($user->id);
        app(AcceptanceMatchingService::class)->match($dataset);
        $path = Storage::disk('local')->path($dataset['storage_path']);
        $before = hash_file('sha256', $path);

        $first = $this->actingAs($user)->withSession(['acceptance.dataset' => $dataset])->get(route('acceptance.export.xlsx', $dataset['id']));
        $firstContent = $first->streamedContent();
        $second = $this->get(route('acceptance.export.xlsx', $dataset['id']));
        $secondContent = $second->streamedContent();

        $first->assertOk();
        $second->assertOk();
        $this->assertNotSame('', $firstContent);
        $this->assertNotSame('', $secondContent);
        $this->assertSame($before, hash_file('sha256', $path));
    }

    public function test_generation_failure_is_sanitized_and_leaves_no_export_artifact(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $dataset = $this->dataset($user->id);
        app(AcceptanceMatchingService::class)->match($dataset);
        $before = Storage::disk('local')->allFiles();
        $exporter = $this->mock(AcceptanceXlsxExportService::class);
        $exporter->shouldReceive('createSpreadsheet')->once()->andThrow(new RuntimeException('private C:\\runtime\\export.tmp failed'));

        $response = $this->actingAs($user)
            ->withSession(['acceptance.dataset' => $dataset])
            ->getJson(route('acceptance.export.xlsx', $dataset['id']));

        $response->assertInternalServerError()
            ->assertExactJson(['ok' => false, 'error' => 'The Acceptance export could not be generated.']);
        $this->assertSame($before, Storage::disk('local')->allFiles());
    }

    /** @return array<string, mixed> */
    private function dataset(int $ownerId, bool $mixed = true): array
    {
        $id = '66666666-6666-4666-8666-666666666666';
        $path = "acceptance-datasets/{$ownerId}/{$id}.sqlite";
        Storage::disk('local')->makeDirectory("acceptance-datasets/{$ownerId}");
        $database = new PDO('sqlite:'.Storage::disk('local')->path($path));
        $database->exec('CREATE TABLE records (record_id TEXT PRIMARY KEY, role TEXT NOT NULL, row_number INTEGER NOT NULL, source_json TEXT NOT NULL, original_json TEXT NOT NULL, normalized_json TEXT NOT NULL, validation_json TEXT NOT NULL, cell_metadata_json TEXT NOT NULL, normalized_flight TEXT, normalized_aircraft TEXT, normalized_date TEXT, flight_log_number TEXT, status TEXT NOT NULL, is_duplicate INTEGER NOT NULL DEFAULT 0, duplicate_group TEXT); CREATE INDEX records_keys ON records(role,normalized_flight,normalized_date,normalized_aircraft);');
        if ($mixed) {
            $this->insert($database, 'aim-1', 'aim', 2, '10 Dec 2026', '2026-12-10', 'RP-C 0001', '05J-00001');
            $this->insert($database, 'aim-2', 'aim', 3, '2026-12-10', '2026-12-10', 'RP-C 0002', '05J-00002');
            $this->insert($database, 'aim-3', 'aim', 4, '2026-12-10', '2026-12-10', 'RP-C 0003', '05J-00003');
            $this->insert($database, 'etl-1', 'etl', 2, '2026-12-10', '2026-12-10', 'RP-C 0001', '05J-00001', '=SYNTHETIC', '0000001');
            $this->insert($database, 'etl-2', 'etl', 3, '2026-12-11', '2026-12-11', 'RP-C 0002', '05J-00002', '', '0000002');
            $this->insert($database, 'etl-2b', 'etl', 4, '2036-12-11', '2036-12-11', 'RP-C 0002', '05J-00002', 'ALTERNATE', '0000022');
        } else {
            $this->insert($database, 'aim-1', 'aim', 2, '2026-12-10', '2026-12-10', 'RP-C0001', '5J001');
            $this->insert($database, 'etl-1', 'etl', 2, '2026-12-10', '2026-12-10', 'RP-C0001', '9Z001', 'NONE', '0000001');
        }

        return ['id' => $id, 'owner_id' => $ownerId, 'storage_path' => $path, 'source_revision' => str_repeat('e', 64), 'expires_at' => now()->addHour()->toIso8601String()];
    }

    private function insert(PDO $database, string $id, string $role, int $row, string $originalDate, string $normalizedDate, string $aircraft, string $flight, string $userSign = '', string $flightLog = ''): void
    {
        $dateField = $role === 'aim' ? 'departure_date' : 'acceptance_date';
        $original = [$dateField => $originalDate, 'aircraft' => $aircraft, 'flight_number' => $flight];
        $normalized = [$dateField => $normalizedDate, 'aircraft' => $aircraft, 'flight_number' => $flight];
        if ($role === 'etl') {
            $original += ['user_sign' => $userSign, 'flight_log_number' => $flightLog];
            $normalized += ['user_sign' => $userSign, 'flight_log_number' => $flightLog];
        }
        $statement = $database->prepare('INSERT INTO records VALUES(:id,:role,:row,:source,:original,:normalized,:validation,"{}",:flight,:aircraft,:date,:log,"valid",0,NULL)');
        $statement->execute([':id' => $id, ':role' => $role, ':row' => $row, ':source' => json_encode(['role' => $role, 'row_number' => $row]), ':original' => json_encode($original), ':normalized' => json_encode($normalized), ':validation' => json_encode(['status' => 'valid', 'issues' => []]), ':flight' => $flight, ':aircraft' => $aircraft, ':date' => $normalizedDate, ':log' => $role === 'etl' ? $flightLog : null]);

    }
}
