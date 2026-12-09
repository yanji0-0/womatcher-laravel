<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class MatchedWorkOrdersExportControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_downloads_an_eight_column_xlsx_with_text_identifiers_and_formatted_elb_metadata(): void
    {
        $this->actingAs(User::factory()->create());
        $rows = [
            [
                'sequence' => '0001234',
                'elb' => '001234567',
                'aircraftRegistration' => '=HYPERLINK("https://example.test","open")',
                'defectId' => '0000731',
                'closingDate' => '2026-03-04',
                'closingStation' => 'ILO',
                'state' => 'CLOSED',
                'esignDoc' => '0000/ELB-+42',
            ],
            [
                'sequence' => '0001234',
                'elb' => '001234567',
                'aircraftRegistration' => 'SHOULD NOT REPLACE THE SELECTED RECORD',
                'defectId' => 'SHOULD NOT REPLACE THE SELECTED RECORD',
                'closingDate' => '2026-03-05',
                'closingStation' => 'MNL',
                'state' => 'OPEN',
                'esignDoc' => 'SHOULD NOT REPLACE THE SELECTED RECORD',
            ],
            [
                'sequence' => '0001235',
                'elb' => '001234568',
                'aircraftRegistration' => 'RP-C002',
                'defectId' => 'DEF-2',
                'closingDate' => '2026-03-05',
                'closingStation' => 'MNL',
                'state' => 'CLOSED',
                'esignDoc' => '=HYPERLINK("https://example.test","open")',
            ],
        ];

        $response = $this->postJson('/api/matches/export/xlsx', ['rows' => $rows]);

        $response
            ->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
            ->assertHeader('content-disposition', 'attachment; filename=matched-work-order-pairs.xlsx');

        $path = tempnam(sys_get_temp_dir(), 'wom-export-');
        $spreadsheet = null;
        try {
            file_put_contents($path, $response->streamedContent());
            $spreadsheet = IOFactory::load($path);
            $sheet = $spreadsheet->getActiveSheet();
            $headers = [];
            foreach (range('A', 'H') as $column) {
                $headers[] = $sheet->getCell("{$column}1")->getValue();
            }

            $this->assertSame([
                '7-digit Sequence No.',
                '9-digit ELB WO',
                'AC_REG',
                'DEFECT_ID',
                'CLOSING_DATE',
                'CLOSING_STATION',
                'STATE',
                'ESIGN DOC',
            ], $headers);
            $this->assertSame('0001234', $sheet->getCell('A2')->getValue());
            $this->assertSame('001234567', $sheet->getCell('B2')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('A2')->getDataType());
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('B2')->getDataType());
            $this->assertSame('=HYPERLINK("https://example.test","open")', $sheet->getCell('C2')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('C2')->getDataType());
            $this->assertSame('0000731', $sheet->getCell('D2')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('D2')->getDataType());
            $this->assertSame('2026-03-04', $sheet->getCell('E2')->getFormattedValue());
            $this->assertSame('ILO', $sheet->getCell('F2')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('F2')->getDataType());
            $this->assertSame('CLOSED', $sheet->getCell('G2')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('G2')->getDataType());
            $this->assertSame('0000/ELB-+42', $sheet->getCell('H2')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('H2')->getDataType());
            $this->assertSame('=HYPERLINK("https://example.test","open")', $sheet->getCell('H3')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('H3')->getDataType());
            $this->assertSame(3, $sheet->getHighestDataRow());
            $this->assertTrue($sheet->getStyle('A1')->getFont()->getBold());
            $this->assertSame('A2', $sheet->getFreezePane());
            $this->assertSame('A1:H3', $sheet->getAutoFilter()->getRange());
            $this->assertSame(22.0, $sheet->getColumnDimension('A')->getWidth());
            $this->assertSame(24.0, $sheet->getColumnDimension('H')->getWidth());
        } finally {
            $spreadsheet?->disconnectWorksheets();
            unlink($path);
        }
    }

    public function test_download_keeps_missing_metadata_blank(): void
    {
        $this->actingAs(User::factory()->create());

        $response = $this->postJson('/api/matches/export/xlsx', ['rows' => [[
            'sequence' => '7654321',
            'elb' => '100000001',
            'aircraftRegistration' => '',
            'defectId' => '',
            'closingDate' => '',
            'closingStation' => '',
            'state' => '',
            'esignDoc' => '',
        ]]]);
        $response->assertOk();

        $path = tempnam(sys_get_temp_dir(), 'wom-export-');
        $spreadsheet = null;
        try {
            file_put_contents($path, $response->streamedContent());
            $spreadsheet = IOFactory::load($path);
            $sheet = $spreadsheet->getActiveSheet();

            foreach (range('C', 'H') as $column) {
                $this->assertNull($sheet->getCell("{$column}2")->getValue());
            }
        } finally {
            $spreadsheet?->disconnectWorksheets();
            unlink($path);
        }
    }

    public function test_export_requires_authentication_and_seven_digit_sequence_identifiers(): void
    {
        $rows = [[
            'sequence' => '765432',
            'elb' => '100000001',
            'aircraftRegistration' => '',
            'defectId' => '',
            'closingDate' => '',
            'closingStation' => '',
            'state' => '',
            'esignDoc' => '',
        ]];

        $this->postJson('/api/matches/export/xlsx', ['rows' => $rows])
            ->assertUnauthorized();

        $this->actingAs(User::factory()->create())
            ->postJson('/api/matches/export/xlsx', ['rows' => $rows])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('rows.0.sequence');
    }
}
