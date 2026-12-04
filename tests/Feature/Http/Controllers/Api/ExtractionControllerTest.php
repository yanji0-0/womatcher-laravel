<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Exceptions\ExtractionException;
use App\Models\User;
use App\Services\ExtractionService;
use App\Services\WorkOrderReferenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Tests\TestCase;

class ExtractionControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_xlsx_upload_returns_200_with_normalized_fields_and_legacy_aliases(): void
    {
        $this->actingAs(User::factory()->create());
        $this->app->instance(
            WorkOrderReferenceService::class,
            new WorkOrderReferenceService(base_path('tests/Fixtures/reference-data.json'))
        );
        $path = $this->spreadsheetFixture();
        $file = new UploadedFile($path, 'work-orders.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        try {
            $response = $this->post('/api/extract', ['file' => $file], ['Accept' => 'application/json']);
            $this->assertFileDoesNotExist($path);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }

        $response
            ->assertOk()
            ->assertExactJsonStructure([
                'ok',
                'records' => ['*' => ['identifier', 'woNumber', 'type', 'recordType', 'aircraftRegistration', 'aircraft', 'ac', 'defectId', 'state', 'header', 'text', 'issueDate', 'issueDateOriginal', 'issueStation', 'closingDate', 'closingDateOriginal', 'closingSign', 'closingSignReferenceStatus', 'closingStation', 'closingStationReferenceStatus', 'esignDoc', 'closedUsingDesktop', 'closedUsingAme', 'date', 'ata', 'description', 'sourcePage', 'sourceRow', 'page', 'row', 'sourceText', 'valid', 'reviewReasons']],
                'diagnostics' => ['fileType', 'characters', 'detectedIdentifiers', 'parsedRows', 'successfulRows', 'partialRows', 'rejectedRows', 'sampleRejected', 'warnings', 'development', 'referenceData' => ['status', 'closingStations' => ['status', 'count', 'uniqueCount', 'duplicateCount', 'normalizationCollisionCount', 'reason'], 'userSigns' => ['status', 'count', 'uniqueCount', 'duplicateCount', 'normalizationCollisionCount', 'reason'], 'loadMilliseconds'], 'columnInference'],
                'preview' => ['sheet', 'rows', 'totalRows', 'totalColumns', 'truncated'],
            ])
            ->assertJsonPath('ok', true)
            ->assertJsonPath('diagnostics.fileType', 'xlsx')
            ->assertJsonPath('diagnostics.referenceData.status', 'AVAILABLE')
            ->assertJsonPath('diagnostics.referenceData.closingStations.count', 4)
            ->assertJsonPath('diagnostics.parsedRows', 6)
            ->assertJsonPath('records.0.identifier', '7654321')
            ->assertJsonPath('records.0.aircraft', 'RP-C123')
            ->assertJsonPath('records.0.date', '2026-08-12')
            ->assertDontSee('SYN+00007');
    }

    public function test_valid_pdf_upload_returns_200_with_normalized_records(): void
    {
        $this->actingAs(User::factory()->create());
        $path = $this->pdfFixture();
        $file = new UploadedFile($path, 'work-orders.pdf', 'application/pdf', null, true);

        try {
            $response = $this->post('/api/extract', ['file' => $file], ['Accept' => 'application/json']);
            $this->assertFileDoesNotExist($path);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }

        $response
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('preview', null)
            ->assertJsonPath('diagnostics.fileType', 'pdf')
            ->assertJsonPath('records.0.identifier', '7654321')
            ->assertJsonPath('records.0.woNumber', '7654321')
            ->assertJsonPath('records.0.aircraft', 'RP-C123')
            ->assertJsonPath('records.0.closingSign', '');
    }

    public function test_unreadable_temporary_file_returns_500_with_diagnostics(): void
    {
        $this->actingAs(User::factory()->create());
        $path = $this->pdfFixture();
        $file = new UploadedFile($path, 'work-orders.pdf', 'application/pdf', null, true);
        $this->app->bind(ExtractionService::class, function () use ($path): ExtractionService {
            unlink($path);

            return \Mockery::mock(ExtractionService::class);
        });

        try {
            $response = $this->post('/api/extract', ['file' => $file], ['Accept' => 'application/json']);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }

        $response
            ->assertInternalServerError()
            ->assertExactJson([
                'ok' => false,
                'error' => 'The uploaded file could not be read from temporary storage. Please retry the upload.',
                'diagnostics' => [
                    'stage' => 'temporary_file',
                    'failedRules' => [],
                    'phpUploadError' => null,
                ],
            ]);
    }

    public function test_missing_upload_returns_400_with_original_error(): void
    {
        $this->actingAs(User::factory()->create());
        $response = $this->postJson('/api/extract');

        $response
            ->assertBadRequest()
            ->assertExactJson([
                'ok' => false,
                'error' => 'Upload one PDF or XLSX file to extract.',
                'diagnostics' => [
                    'failedRules' => ['required'],
                    'phpUploadError' => null,
                ],
            ]);
    }

    public function test_unsupported_extension_returns_422_with_original_error(): void
    {
        $this->actingAs(User::factory()->create());
        $file = UploadedFile::fake()->createWithContent('work-orders.txt', 'not a supported document');

        $response = $this->post('/api/extract', ['file' => $file], ['Accept' => 'application/json']);

        $response
            ->assertUnprocessable()
            ->assertExactJson([
                'ok' => false,
                'error' => 'Unsupported file extension. Upload a PDF or XLSX file.',
                'diagnostics' => [
                    'failedRules' => ['extensions'],
                    'phpUploadError' => null,
                ],
            ]);
    }

    public function test_pdf_extension_with_invalid_content_returns_422_with_diagnostics(): void
    {
        $this->actingAs(User::factory()->create());
        $file = UploadedFile::fake()->createWithContent('work-orders.pdf', 'not a PDF');

        $response = $this->post('/api/extract', ['file' => $file], ['Accept' => 'application/json']);

        $response
            ->assertUnprocessable()
            ->assertJsonPath('ok', false)
            ->assertJsonPath('error', 'The uploaded file is not a valid PDF.')
            ->assertJsonPath('diagnostics.fileType', 'pdf')
            ->assertJsonPath('diagnostics.rejectedRows', 1)
            ->assertJsonPath('diagnostics.sampleRejected.0', 'MIME type validation failed.');
    }

    public function test_xlsx_extension_with_non_workbook_content_returns_422_without_exposing_a_path(): void
    {
        $this->actingAs(User::factory()->create());
        $file = UploadedFile::fake()->createWithContent('work-orders.xlsx', 'not a workbook');
        $path = $file->getRealPath();

        $response = $this->post('/api/extract', ['file' => $file], ['Accept' => 'application/json']);

        $response
            ->assertUnprocessable()
            ->assertJsonPath('ok', false)
            ->assertJsonPath('error', 'The uploaded file is not a valid XLSX workbook.')
            ->assertJsonPath('diagnostics.fileType', 'xlsx')
            ->assertJsonPath('diagnostics.rejectedRows', 1)
            ->assertDontSee($path, false);

        $this->assertFileDoesNotExist($path);
    }

    public function test_unexpected_extraction_failure_returns_500_with_original_error(): void
    {
        $this->actingAs(User::factory()->create());
        $path = $this->spreadsheetFixture();
        $file = new UploadedFile($path, 'work-orders.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
        $this->mock(ExtractionService::class)
            ->shouldReceive('extractXlsx')
            ->once()
            ->andThrow(new RuntimeException('Unexpected failure'));

        try {
            $response = $this->post('/api/extract', ['file' => $file], ['Accept' => 'application/json']);
            $this->assertFileDoesNotExist($path);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }

        $response
            ->assertInternalServerError()
            ->assertExactJson([
                'ok' => false,
                'error' => 'The extraction service encountered an internal error. Check the PHP error log for details.',
            ]);
    }

    public function test_unreadable_workbook_diagnostics_do_not_expose_temporary_paths(): void
    {
        $this->actingAs(User::factory()->create());
        $path = $this->spreadsheetFixture();
        $file = new UploadedFile($path, 'work-orders.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
        $this->mock(ExtractionService::class)
            ->shouldReceive('extractXlsx')
            ->once()
            ->with($path)
            ->andThrow(new ExtractionException(
                'The XLSX workbook could not be read.',
                diagnostics: ['sampleRejected' => [$path]],
            ));

        $response = $this->post('/api/extract', ['file' => $file], ['Accept' => 'application/json']);

        $response
            ->assertUnprocessable()
            ->assertJsonPath('error', 'The XLSX workbook could not be read.')
            ->assertJsonPath('diagnostics.sampleRejected.0', 'The XLSX workbook content could not be read.')
            ->assertDontSee($path, false);
        $this->assertFileDoesNotExist($path);
    }

    private function spreadsheetFixture(): string
    {
        $headers = ['WO', 'Aircraft', 'Date', 'ATA', 'Description', 'Closing Sign', 'Closing Station'];
        $rows = [
            ['7654321', 'RP-C123', '12-Aug-2026', '52-10', 'INSPECT FORWARD SERVICE DOOR SEAL', 'ZXQ_77', 'MNL'],
            ['100000001', 'RP-C123', '12-Aug-2026', '52-10', 'INSPECT FORWARD SERVICE DOOR SEAL SEQ 7654321', 'ZXQ_77', 'MNL'],
            ['7654322', 'RP-C123', '13-Aug-2026', '33-40', 'REPLACE LEFT NAVIGATION LIGHT ASSEMBLY', 'TECH.42', 'CEB'],
            ['100000002', 'RP-C123', '13-Aug-2026', '33-40', 'REPLACE LEFT NAVIGATION LIGHT ASSEMBLY', 'TECH.42', 'CEB'],
            ['7654323', 'RP-C456', '14-Aug-2026', '21-30', 'PERFORM CABIN PRESSURE OPERATIONAL TEST', 'PILOT', 'XYZ'],
            ['100000003', 'RP-C456', '14-Aug-2026', '21-30', 'PERFORM CABIN PRESSURE OPERATIONAL TEST', 'PILOT', 'XYZ'],
        ];
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        foreach ($headers as $column => $header) {
            $sheet->setCellValue([$column + 1, 1], $header);
        }
        foreach ($rows as $row => $values) {
            foreach ($values as $column => $value) {
                $sheet->setCellValueExplicit([$column + 1, $row + 2], $value, DataType::TYPE_STRING);
            }
        }
        $path = tempnam(sys_get_temp_dir(), 'wom-api-').'.xlsx';
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return $path;
    }

    private function pdfFixture(): string
    {
        $entries = [
            [40, 760, 'W/O'], [140, 760, 'A/C'], [230, 760, 'Date'], [340, 760, 'ATA'], [430, 760, 'Description'],
            [40, 730, '7654321'], [140, 730, 'RP-C123'], [230, 730, '12-Aug-2026'], [340, 730, '52-10'], [430, 730, 'INSPECT DOOR SEAL'],
        ];
        $operators = [];
        foreach ($entries as [$x, $y, $text]) {
            $operators[] = "BT /F1 10 Tf 1 0 0 1 {$x} {$y} Tm ({$text}) Tj ET";
        }
        $stream = implode("\n", $operators);
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [4 0 R] /Count 1 >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            4 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 900 800] /Resources << /Font << /F1 3 0 R >> >> /Contents 5 0 R >>',
            5 => '<< /Length '.strlen($stream).">>\nstream\n{$stream}\nendstream",
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $number => $object) {
            $offsets[$number] = strlen($pdf);
            $pdf .= "{$number} 0 obj\n{$object}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 6\n0000000000 65535 f \n";
        for ($number = 1; $number <= 5; $number++) {
            $pdf .= sprintf('%010d 00000 n ', $offsets[$number])."\n";
        }
        $pdf .= "trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
        $path = tempnam(sys_get_temp_dir(), 'wom-api-').'.pdf';
        file_put_contents($path, $pdf);

        return $path;
    }
}
