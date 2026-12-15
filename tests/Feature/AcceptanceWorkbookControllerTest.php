<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class AcceptanceWorkbookControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_uploads_and_inspects_bounded_xlsx_sample(): void
    {
        Storage::fake('local');
        $response = $this->actingAs(User::factory()->create())->post(route('acceptance.workbooks.store'), ['file' => $this->workbook(), 'slot' => 'aim', 'upload_mode' => 'separate']);
        $response->assertOk()->assertJsonPath('suggestions.aim', 'sheet-0');
        $this->postJson(route('acceptance.workbooks.inspect', $response->json('workbook.id')), ['role' => 'aim', 'worksheet_id' => 'sheet-0'])
            ->assertOk()->assertJsonPath('inspection.header_row', 3)->assertJsonPath('inspection.suggested_mappings.departure_date', 'B')->assertJsonPath('inspection.samples.0.row', 4);
    }

    public function test_rejects_invalid_and_unauthorized_uploads(): void
    {
        $this->post(route('acceptance.workbooks.store'))->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->post(route('acceptance.workbooks.store'), ['file' => UploadedFile::fake()->createWithContent('records.csv', 'a,b'), 'slot' => 'aim', 'upload_mode' => 'separate'])->assertSessionHasErrors('file');
    }

    public function test_cross_user_workbook_access_returns_not_found(): void
    {
        Storage::fake('local');
        $identifier = $this->actingAs(User::factory()->create())->post(route('acceptance.workbooks.store'), ['file' => $this->workbook(), 'slot' => 'aim', 'upload_mode' => 'separate'])->json('workbook.id');
        $this->flushSession();
        $this->actingAs(User::factory()->create())->postJson(route('acceptance.workbooks.inspect', $identifier), ['role' => 'aim', 'worksheet_id' => 'sheet-0'])->assertNotFound();
    }

    private function workbook(): UploadedFile
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('AIM_Flight Number')->fromArray([['Report title'], [], ['#', 'Dep. Date', 'A/C', 'Flight'], ['001', '2026-12-01', 'RP-C1234', '5J001']]);
        $path = tempnam(sys_get_temp_dir(), 'acceptance-').'.xlsx';
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return new UploadedFile($path, 'aim.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }
}
