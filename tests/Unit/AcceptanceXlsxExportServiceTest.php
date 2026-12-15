<?php

namespace Tests\Unit;

use App\Services\AcceptanceXlsxExportService;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;

class AcceptanceXlsxExportServiceTest extends TestCase
{
    public function test_preserves_untrusted_identifiers_as_literal_text_without_extra_workbook_content(): void
    {
        $rows = [
            ['departure_date' => '31 Dec 2026 23:59', 'aircraft' => 'RP-C 0001', 'flight' => '=1+1', 'user_sign' => '+CMD', 'flight_log_number' => '00000000000000000001'],
            ['departure_date' => '01 Jan 2027', 'aircraft' => 'RP-C-0002', 'flight' => '-05J 0002', 'user_sign' => '@SYNTHETIC', 'flight_log_number' => 'LOG/00-02'],
        ];
        $spreadsheet = (new AcceptanceXlsxExportService)->createSpreadsheet($rows);
        $path = tempnam(sys_get_temp_dir(), 'acceptance-xlsx-test-');
        $reopened = null;

        try {
            (new Xlsx($spreadsheet))->save($path);
            $reopened = IOFactory::load($path);
            $sheet = $reopened->getActiveSheet();

            $this->assertSame(['Dep. Date', 'A/C', 'Flight', 'User Sign', 'FlightLogNo'], $sheet->rangeToArray('A1:E1')[0]);
            $this->assertSame(array_values($rows[0]), $sheet->rangeToArray('A2:E2')[0]);
            $this->assertSame(array_values($rows[1]), $sheet->rangeToArray('A3:E3')[0]);
            $this->assertSame('E', $sheet->getHighestDataColumn());
            $this->assertSame(3, $sheet->getHighestDataRow());
            $this->assertCount(1, $reopened->getAllSheets());
            foreach (range(2, 3) as $rowNumber) {
                foreach (range('A', 'E') as $column) {
                    $this->assertSame(DataType::TYPE_STRING, $sheet->getCell("{$column}{$rowNumber}")->getDataType());
                    $this->assertSame('', $sheet->getCell("{$column}{$rowNumber}")->getHyperlink()->getUrl());
                }
            }
        } finally {
            $reopened?->disconnectWorksheets();
            $spreadsheet->disconnectWorksheets();
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_preserves_blank_optional_etl_metadata_as_blank_text_cells(): void
    {
        $spreadsheet = (new AcceptanceXlsxExportService)->createSpreadsheet([
            ['departure_date' => '2026-12-10', 'aircraft' => 'RP-C0001', 'flight' => '00005J', 'user_sign' => '', 'flight_log_number' => ''],
        ]);
        $sheet = $spreadsheet->getActiveSheet();

        $this->assertSame('', $sheet->getCell('D2')->getValue());
        $this->assertSame('', $sheet->getCell('E2')->getValue());
        $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('D2')->getDataType());
        $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('E2')->getDataType());

        $spreadsheet->disconnectWorksheets();
    }
}
