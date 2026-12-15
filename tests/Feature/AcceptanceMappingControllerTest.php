<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class AcceptanceMappingControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_validates_and_stores_phase_three_configuration(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        [$aim, $etl] = $this->storedWorkbooks($user->id);
        $payload = [
            'upload_mode' => 'separate',
            'aim' => ['workbook_id' => $aim['id'], 'worksheet_id' => 'sheet-0', 'header_row' => 1, 'columns' => ['departure_date' => 'A', 'aircraft' => 'B', 'flight_number' => 'C']],
            'etl' => ['workbook_id' => $etl['id'], 'worksheet_id' => 'sheet-0', 'header_row' => 1, 'columns' => ['flight_log_number' => 'A', 'acceptance_date' => 'B', 'user_sign' => 'C', 'aircraft' => 'D', 'flight_number' => 'E']],
        ];

        $this->actingAs($user)->withSession(['acceptance.workbooks' => ['aim' => $aim, 'etl' => $etl]])
            ->postJson(route('acceptance.mapping.validate'), $payload)
            ->assertOk()->assertJsonPath('message', 'Upload and column mapping validated.')
            ->assertSessionHas('acceptance.validated', true)->assertSessionHas('acceptance.configuration', $payload);
    }

    public function test_rejects_duplicate_column_assignment(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        [$aim, $etl] = $this->storedWorkbooks($user->id);
        $payload = ['upload_mode' => 'separate', 'aim' => ['workbook_id' => $aim['id'], 'worksheet_id' => 'sheet-0', 'header_row' => 1, 'columns' => ['departure_date' => 'A', 'aircraft' => 'A', 'flight_number' => 'C']], 'etl' => ['workbook_id' => $etl['id'], 'worksheet_id' => 'sheet-0', 'header_row' => 1, 'columns' => ['flight_log_number' => 'A', 'acceptance_date' => 'B', 'user_sign' => 'C', 'aircraft' => 'D', 'flight_number' => 'E']]];
        $this->actingAs($user)->withSession(['acceptance.workbooks' => ['aim' => $aim, 'etl' => $etl]])->postJson(route('acceptance.mapping.validate'), $payload)->assertUnprocessable()->assertJsonFragment(['A source column cannot be assigned to more than one required field.']);
    }

    private function storedWorkbooks(int $owner): array
    {
        $definitions = ['aim' => ['Dep. Date', 'A/C', 'Flight'], 'etl' => ['flightlogno_i', 'acceptance date', 'user sign', 'aircraft', 'etl_flightnumber']];
        $items = [];
        foreach ($definitions as $role => $headers) {
            $book = new Spreadsheet;
            $book->getActiveSheet()->setTitle($role)->fromArray([$headers, array_fill(0, count($headers), 'sample')]);
            $temporary = tempnam(sys_get_temp_dir(), 'acceptance-map-').'.xlsx';
            (new Xlsx($book))->save($temporary);
            $book->disconnectWorksheets();
            $id = $role === 'aim' ? '11111111-1111-4111-8111-111111111111' : '22222222-2222-4222-8222-222222222222';
            $path = "acceptance/{$owner}/{$id}.xlsx";
            Storage::disk('local')->put($path, file_get_contents($temporary));
            $items[] = ['id' => $id, 'owner_id' => $owner, 'original_name' => "{$role}.xlsx", 'size' => filesize($temporary), 'storage_path' => $path, 'created_at' => now()->toIso8601String(), 'expires_at' => now()->addHour()->toIso8601String(), 'worksheets' => [['id' => 'sheet-0', 'name' => $role, 'rows' => 2, 'columns' => count($headers), 'visibility' => 'visible']]];
            unlink($temporary);
        }

        return $items;
    }
}
