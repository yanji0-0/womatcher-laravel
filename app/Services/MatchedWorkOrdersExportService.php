<?php

namespace App\Services;

use DateTimeImmutable;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;

class MatchedWorkOrdersExportService
{
    private const HEADERS = [
        '7-digit Sequence No.',
        '9-digit ELB WO',
        'AC_REG',
        'DEFECT_ID',
        'CLOSING_DATE',
        'CLOSING_STATION',
        'STATE',
        'ESIGN DOC',
    ];

    /**
     * @param  array<int, array<string, string|null>>  $rows
     */
    public function createSpreadsheet(array $rows): Spreadsheet
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Matched Work Orders');
        $sheet->fromArray(self::HEADERS, null, 'A1');

        $uniqueRows = $this->uniqueRows($rows);
        foreach ($uniqueRows as $index => $row) {
            $rowNumber = $index + 2;
            $values = [
                (string) $row['sequence'],
                (string) $row['elb'],
                (string) ($row['aircraftRegistration'] ?? ''),
                (string) ($row['defectId'] ?? ''),
                (string) ($row['closingDate'] ?? ''),
                (string) ($row['closingStation'] ?? ''),
                (string) ($row['state'] ?? ''),
                (string) ($row['esignDoc'] ?? ''),
            ];

            foreach ($values as $columnIndex => $value) {
                $cell = $sheet->getCell([$columnIndex + 1, $rowNumber]);
                if ($columnIndex === 4 && ($excelDate = $this->excelDate($value)) !== null) {
                    $cell->setValue($excelDate);

                    continue;
                }

                $cell->setValueExplicit($value, DataType::TYPE_STRING);
            }
        }

        $lastRow = count($uniqueRows) + 1;
        $sheet->getStyle('A1:H1')->getFont()->setBold(true);
        $sheet->getStyle("A1:H{$lastRow}")
            ->getAlignment()
            ->setHorizontal(Alignment::HORIZONTAL_LEFT)
            ->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->freezePane('A2');
        $sheet->setAutoFilter("A1:H{$lastRow}");

        foreach ([
            'A' => 22,
            'B' => 18,
            'C' => 20,
            'D' => 18,
            'E' => 18,
            'F' => 20,
            'G' => 16,
            'H' => 24,
        ] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }

        if ($uniqueRows !== []) {
            $sheet->getStyle("A2:D{$lastRow}")->getNumberFormat()->setFormatCode('@');
            $sheet->getStyle("E2:E{$lastRow}")->getNumberFormat()->setFormatCode('yyyy-mm-dd');
            $sheet->getStyle("F2:H{$lastRow}")->getNumberFormat()->setFormatCode('@');
        }

        return $spreadsheet;
    }

    /**
     * @param  array<int, array<string, string|null>>  $rows
     * @return array<int, array<string, string|null>>
     */
    private function uniqueRows(array $rows): array
    {
        $sequences = [];
        $elbs = [];
        $uniqueRows = [];

        foreach ($rows as $row) {
            $sequence = (string) $row['sequence'];
            $elb = (string) $row['elb'];
            if (isset($sequences[$sequence]) || isset($elbs[$elb])) {
                continue;
            }

            $sequences[$sequence] = true;
            $elbs[$elb] = true;
            $uniqueRows[] = $row;
        }

        return $uniqueRows;
    }

    private function excelDate(string $value): ?float
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        if (! $date instanceof DateTimeImmutable || $date->format('Y-m-d') !== $value) {
            return null;
        }

        return Date::PHPToExcel($date);
    }
}
