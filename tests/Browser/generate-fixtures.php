<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

$rows = [
    ['7654321', 'RP-C123', '12-Aug-2026', '52-10', 'INSPECT FORWARD SERVICE DOOR SEAL', 'ZXQ_77', 'MNL'],
    ['100000001', 'RP-C123', '12-Aug-2026', '52-10', 'INSPECT FORWARD SERVICE DOOR SEAL SEQ 7654321', 'ZXQ_77', 'MNL'],
    ['7654322', 'RP-C123', '13-Aug-2026', '33-40', "REPLACE LEFT NAVIGATION\nLIGHT ASSEMBLY", 'TECH.42', 'CEB'],
    ['100000002', 'RP-C123', '13-Aug-2026', '33-40', 'REPLACE LEFT NAVIGATION LIGHT ASSEMBLY', 'TECH.42', 'CEB'],
    ['7654323', 'RP-C456', '14-Aug-2026', '21-30', 'PERFORM CABIN PRESSURE OPERATIONAL TEST', 'PILOT', 'XYZ'],
    ['100000003', 'RP-C456', '14-Aug-2026', '21-30', 'PERFORM CABIN PRESSURE OPERATIONAL TEST', 'PILOT', 'XYZ'],
];
$spreadsheet = new Spreadsheet;
$sheet = $spreadsheet->getActiveSheet();
$headers = ['Description', 'Closing Station', 'WO', 'Closing Sign', 'Date', 'ATA', 'Aircraft'];
$order = [4, 6, 0, 5, 2, 3, 1];
foreach ($headers as $column => $header) {
    $sheet->setCellValue([$column + 1, 1], $header);
}
foreach ($rows as $rowIndex => $row) {
    foreach ($order as $column => $sourceColumn) {
        $sheet->setCellValueExplicit([$column + 1, $rowIndex + 2], $row[$sourceColumn], DataType::TYPE_STRING);
    }
}
$xlsxBase = tempnam(sys_get_temp_dir(), 'wom-browser-');
unlink($xlsxBase);
$xlsxPath = $xlsxBase.'.xlsx';
(new Xlsx($spreadsheet))->save($xlsxPath);
$spreadsheet->disconnectWorksheets();

$entries = [
    [40, 760, 'W/O'], [140, 760, 'A/C'], [230, 760, 'Date'], [340, 760, 'ATA'], [430, 760, 'Description'],
    [40, 730, '7654321'], [140, 730, 'RP-C123'], [230, 730, '12-Aug-2026'], [340, 730, '52-10'], [430, 730, 'INSPECT DOOR SEAL'],
];
$operators = array_map(
    fn (array $entry): string => "BT /F1 10 Tf 1 0 0 1 {$entry[0]} {$entry[1]} Tm ({$entry[2]}) Tj ET",
    $entries,
);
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
$pdfBase = tempnam(sys_get_temp_dir(), 'wom-browser-');
unlink($pdfBase);
$pdfPath = $pdfBase.'.pdf';
file_put_contents($pdfPath, $pdf);

echo json_encode(['xlsx' => $xlsxPath, 'pdf' => $pdfPath], JSON_THROW_ON_ERROR);
