<?php

namespace App\Services;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;

class AcceptanceXlsxExportService
{
    private const HEADERS = ['Dep. Date', 'A/C', 'Flight', 'User Sign', 'FlightLogNo'];

    /** @param array<int, array<string, string>> $rows */
    public function createSpreadsheet(array $rows): Spreadsheet
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Acceptance Matches');
        $sheet->fromArray(self::HEADERS, null, 'A1');

        foreach ($rows as $index => $row) {
            $rowNumber = $index + 2;
            $values = [$row['departure_date'], $row['aircraft'], $row['flight'], $row['user_sign'], $row['flight_log_number']];
            foreach ($values as $columnIndex => $value) {
                $sheet->getCell([$columnIndex + 1, $rowNumber])->setValueExplicit($value, DataType::TYPE_STRING);
            }
        }

        $lastRow = count($rows) + 1;
        $sheet->getStyle('A1:E1')->getFont()->setBold(true);
        $sheet->getStyle("A1:E{$lastRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT)->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getStyle("A1:E{$lastRow}")->getNumberFormat()->setFormatCode('@');
        $sheet->freezePane('A2');
        $sheet->setAutoFilter("A1:E{$lastRow}");
        foreach (['A' => 18, 'B' => 18, 'C' => 16, 'D' => 22, 'E' => 20] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }

        return $spreadsheet;
    }
}
