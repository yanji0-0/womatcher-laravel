<?php

namespace Tests\Unit\Services;

use App\Services\ExtractionService;
use App\Services\MatchingService;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ExtractionServiceTest extends TestCase
{
    #[DataProvider('spreadsheetLayoutCases')]
    public function test_extracts_renamed_reordered_and_sparse_spreadsheets(array $headers, array $order, bool $sparse): void
    {
        $path = $this->spreadsheetFixture($headers, $order, true, $sparse);

        try {
            [$records, $diagnostics] = (new ExtractionService)->extractXlsx($path);
        } finally {
            unlink($path);
        }

        $this->assertCount(6, $records);
        $this->assertSame([], $diagnostics['columnInference']['ambiguities']);
        $this->assertSame('7654321', $records[0]['identifier']);
        $this->assertSame('2026-08-12', $records[0]['date']);
        $this->assertSame('INSPECT FORWARD SERVICE DOOR SEAL', $records[0]['description']);
        $this->assertSame('MNL', $records[0]['closingStation']);
    }

    public static function spreadsheetLayoutCases(): array
    {
        $orders = [
            ['woNumber', 'aircraft', 'date', 'ata', 'description', 'closingSign', 'closingStation'],
            ['description', 'closingStation', 'woNumber', 'closingSign', 'date', 'ata', 'aircraft'],
        ];
        $headerSets = [
            ['woNumber' => 'WO', 'date' => 'Date', 'description' => 'Description', 'closingSign' => 'Closing Sign', 'closingStation' => 'Closing Station', 'aircraft' => 'Aircraft', 'ata' => 'ATA'],
            ['woNumber' => 'Item', 'date' => 'When', 'description' => 'Details', 'closingSign' => 'UserSign', 'closingStation' => 'Station', 'aircraft' => 'Tail', 'ata' => 'Chapter'],
            ['woNumber' => 'Alpha', 'date' => 'Beta', 'description' => 'Gamma', 'closingSign' => 'Logged By', 'closingStation' => 'Location', 'aircraft' => 'Delta', 'ata' => 'Epsilon'],
            ['woNumber' => 'Q1', 'date' => 'Q2', 'description' => 'Q3', 'closingSign' => 'Q4', 'closingStation' => 'Q5', 'aircraft' => 'Q6', 'ata' => 'Q7'],
        ];
        $cases = [];
        $case = 0;
        foreach ($headerSets as $headerIndex => $headers) {
            foreach ($orders as $orderIndex => $order) {
                $cases["headers {$headerIndex}, order {$orderIndex}"] = [$headers, $order, $case % 2 === 1];
                $case++;
            }
        }

        return $cases;
    }

    public function test_extracts_headerless_sparse_spreadsheet(): void
    {
        $headers = ['woNumber' => 'Q1', 'date' => 'Q2', 'description' => 'Q3', 'closingSign' => 'Q4', 'closingStation' => 'Q5', 'aircraft' => 'Q6', 'ata' => 'Q7'];
        $order = ['description', 'closingStation', 'woNumber', 'closingSign', 'date', 'ata', 'aircraft'];
        $path = $this->spreadsheetFixture($headers, $order, false, true);

        try {
            [$records] = (new ExtractionService)->extractXlsx($path);
        } finally {
            unlink($path);
        }

        $this->assertCount(6, $records);
        $this->assertSame('ZXQ_77', $records[0]['closingSign']);
    }

    public function test_reports_ambiguous_station_columns_without_selecting_one(): void
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $rows = [
            ['7654321', '12-Aug-2026', 'CHECK HYDRAULIC RESERVOIR QUANTITY', 'MNL', 'CEB'],
            ['100000001', '12-Aug-2026', 'CHECK HYDRAULIC RESERVOIR QUANTITY SEQ 7654321', 'CEB', 'MNL'],
            ['7654322', '13-Aug-2026', 'REPLACE LANDING LIGHT ASSEMBLY', 'ILO', 'CRK'],
            ['100000002', '13-Aug-2026', 'REPLACE LANDING LIGHT ASSEMBLY', 'CRK', 'ILO'],
        ];
        foreach ($rows as $row => $values) {
            foreach ($values as $column => $value) {
                $sheet->setCellValue([$column + 1, $row + 1], $value);
            }
        }

        $inference = (new ExtractionService)->inferXlsxColumns($sheet);

        $this->assertNull($inference['assignments']['closingStation']);
        $this->assertArrayHasKey('closingStation', $inference['ambiguities']);
    }

    public function test_converts_excel_serial_dates(): void
    {
        $headers = ['woNumber' => 'WO', 'date' => 'Date', 'description' => 'Description', 'closingSign' => 'Closing Sign', 'closingStation' => 'Closing Station', 'aircraft' => 'Aircraft', 'ata' => 'ATA'];
        $order = ['woNumber', 'aircraft', 'date', 'ata', 'description', 'closingSign', 'closingStation'];
        $path = $this->spreadsheetFixture($headers, $order);
        $book = IOFactory::load($path);
        $sheet = $book->getActiveSheet();
        $sheet->setCellValue('C2', 46246);
        $sheet->getStyle('C2')->getNumberFormat()->setFormatCode('yyyy-mm-dd');
        (new Xlsx($book))->save($path);

        try {
            [$records] = (new ExtractionService)->extractXlsx($path);
        } finally {
            unlink($path);
        }

        $this->assertSame('2026-08-12', $records[0]['date']);
    }

    public function test_extracted_records_remain_compatible_with_matching_service(): void
    {
        $headers = ['woNumber' => 'WO', 'date' => 'Date', 'description' => 'Description', 'closingSign' => 'Closing Sign', 'closingStation' => 'Closing Station', 'aircraft' => 'Aircraft', 'ata' => 'ATA'];
        $order = ['woNumber', 'aircraft', 'date', 'ata', 'description', 'closingSign', 'closingStation'];
        $path = $this->spreadsheetFixture($headers, $order);

        try {
            [$records] = (new ExtractionService)->extractXlsx($path);
        } finally {
            unlink($path);
        }
        $matches = (new MatchingService)->matchRecords($records);

        $this->assertSame('7654321', $matches[0]['sequence']);
        $this->assertSame('100000001', $matches[0]['elb']);
        $this->assertSame('Confirmed', $matches[0]['status']);
    }

    public function test_extracts_positioned_pdf_layout(): void
    {
        $path = $this->pdfFixture([[
            [40, 760, 'W/O'], [140, 760, 'A/C'], [230, 760, 'Date'], [340, 760, 'ATA'], [430, 760, 'Description'],
            [40, 730, '7654321'], [140, 730, 'RP-C123'], [230, 730, '12-Aug-2026'], [340, 730, '52-10'], [430, 730, 'INSPECT DOOR SEAL'],
        ]]);

        try {
            [$records, $diagnostics] = (new ExtractionService)->extractPdf($path);
        } finally {
            unlink($path);
        }

        $this->assertCount(1, $records);
        $this->assertSame('7654321', $records[0]['identifier']);
        $this->assertSame('2026-08-12', $records[0]['date']);
        $this->assertSame('INSPECT DOOR SEAL', $records[0]['description']);
        $this->assertSame('pdf', $diagnostics['fileType']);
    }

    public function test_extracts_content_inferred_pdf_layout(): void
    {
        $entries = [];
        foreach ($this->fixtureRows() as $index => $row) {
            $y = 760 - ($index * 35);
            foreach ([40 => 'woNumber', 140 => 'aircraft', 230 => 'date', 340 => 'ata', 430 => 'description', 650 => 'closingSign', 760 => 'closingStation'] as $x => $field) {
                $entries[] = [$x, $y, $row[$field]];
            }
        }
        $path = $this->pdfFixture([$entries]);

        try {
            [$records] = (new ExtractionService)->extractPdf($path);
        } finally {
            unlink($path);
        }

        $this->assertCount(6, $records);
        $this->assertSame('100000001', $records[1]['identifier']);
        $this->assertSame('ZXQ_77', $records[0]['closingSign']);
        $this->assertSame('MNL', $records[0]['closingStation']);
    }

    public function test_extracts_split_page_pdf_layout(): void
    {
        $metadata = [];
        $descriptions = [];
        foreach ($this->fixtureRows() as $index => $row) {
            $y = 760 - ($index * 35);
            $metadata[] = [40, $y, $row['woNumber']];
            $metadata[] = [180, $y, $row['aircraft']];
            $metadata[] = [320, $y, $row['date']];
            $metadata[] = [470, $y, $row['ata']];
            $descriptions[] = [40, $y, $row['description']];
        }
        $path = $this->pdfFixture([$metadata, $descriptions]);

        try {
            [$records, $diagnostics] = (new ExtractionService)->extractPdf($path);
        } finally {
            unlink($path);
        }

        $this->assertCount(6, $records);
        $this->assertSame('REPLACE LEFT NAVIGATION LIGHT ASSEMBLY', $records[2]['description']);
        $this->assertSame(['Split PDF columns were paired by page and row position.'], $diagnostics['warnings']);
    }

    public function test_falls_back_to_text_order_for_unpositioned_pdf_content(): void
    {
        $text = '7654321 RP-C123 12-Aug-2026 52-10 INSPECT FORWARD SERVICE DOOR SEAL 100000001 RP-C123 12-Aug-2026 52-10 INSPECT FORWARD SERVICE DOOR SEAL SEQ 7654321';
        $path = $this->pdfFixture([[[40, 760, $text]]]);

        try {
            [$records] = (new ExtractionService)->extractPdf($path);
        } finally {
            unlink($path);
        }

        $this->assertCount(2, $records);
        $this->assertSame('Sequence', $records[0]['type']);
        $this->assertSame('ELB WO', $records[1]['type']);
    }

    private function spreadsheetFixture(array $headers, array $order, bool $includeHeaders = true, bool $sparse = false): string
    {
        $rows = $this->fixtureRows();
        if ($sparse) {
            $rows[2]['closingSign'] = '';
            $rows[3]['closingStation'] = '';
        }
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $rowNumber = 1;
        if ($includeHeaders) {
            foreach ($order as $index => $field) {
                $sheet->setCellValue([$index + 1, $rowNumber], $headers[$field]);
            }
            $rowNumber++;
        }
        foreach ($rows as $row) {
            foreach ($order as $index => $field) {
                $sheet->setCellValueExplicit([$index + 1, $rowNumber], $row[$field], DataType::TYPE_STRING);
            }
            $rowNumber++;
        }
        $path = tempnam(sys_get_temp_dir(), 'wom-test-').'.xlsx';
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return $path;
    }

    private function fixtureRows(): array
    {
        return [
            ['woNumber' => '7654321', 'date' => '12-Aug-2026', 'description' => 'INSPECT FORWARD SERVICE DOOR SEAL', 'closingSign' => 'ZXQ_77', 'closingStation' => 'MNL', 'aircraft' => 'RP-C123', 'ata' => '52-10'],
            ['woNumber' => '100000001', 'date' => '12-Aug-2026', 'description' => 'INSPECT FORWARD SERVICE DOOR SEAL SEQ 7654321', 'closingSign' => 'ZXQ_77', 'closingStation' => 'MNL', 'aircraft' => 'RP-C123', 'ata' => '52-10'],
            ['woNumber' => '7654322', 'date' => '13-Aug-2026', 'description' => 'REPLACE LEFT NAVIGATION LIGHT ASSEMBLY', 'closingSign' => 'TECH.42', 'closingStation' => 'CEB', 'aircraft' => 'RP-C123', 'ata' => '33-40'],
            ['woNumber' => '100000002', 'date' => '13-Aug-2026', 'description' => 'REPLACE LEFT NAVIGATION LIGHT ASSEMBLY', 'closingSign' => 'TECH.42', 'closingStation' => 'CEB', 'aircraft' => 'RP-C123', 'ata' => '33-40'],
            ['woNumber' => '7654323', 'date' => '14-Aug-2026', 'description' => 'PERFORM CABIN PRESSURE OPERATIONAL TEST', 'closingSign' => 'PILOT', 'closingStation' => 'XYZ', 'aircraft' => 'RP-C456', 'ata' => '21-30'],
            ['woNumber' => '100000003', 'date' => '14-Aug-2026', 'description' => 'PERFORM CABIN PRESSURE OPERATIONAL TEST', 'closingSign' => 'PILOT', 'closingStation' => 'XYZ', 'aircraft' => 'RP-C456', 'ata' => '21-30'],
        ];
    }

    private function pdfFixture(array $pages): string
    {
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
        $kids = [];
        $nextObject = 4;
        foreach ($pages as $entries) {
            $pageObject = $nextObject++;
            $contentObject = $nextObject++;
            $kids[] = "{$pageObject} 0 R";
            $operators = [];
            foreach ($entries as [$x, $y, $text]) {
                $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
                $operators[] = "BT /F1 10 Tf 1 0 0 1 {$x} {$y} Tm ({$escaped}) Tj ET";
            }
            $stream = implode("\n", $operators);
            $objects[$pageObject] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 900 800] /Resources << /Font << /F1 3 0 R >> >> /Contents {$contentObject} 0 R >>";
            $objects[$contentObject] = '<< /Length '.strlen($stream).">>\nstream\n{$stream}\nendstream";
        }
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($kids).' >>';
        ksort($objects);
        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $number => $object) {
            $offsets[$number] = strlen($pdf);
            $pdf .= "{$number} 0 obj\n{$object}\nendobj\n";
        }
        $xref = strlen($pdf);
        $size = max(array_keys($objects)) + 1;
        $pdf .= "xref\n0 {$size}\n0000000000 65535 f \n";
        for ($number = 1; $number < $size; $number++) {
            $pdf .= sprintf('%010d 00000 n ', $offsets[$number])."\n";
        }
        $pdf .= "trailer\n<< /Size {$size} /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
        $path = tempnam(sys_get_temp_dir(), 'wom-pdf-').'.pdf';
        file_put_contents($path, $pdf);

        return $path;
    }
}
