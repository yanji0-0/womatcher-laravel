<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

$create = function (string $role): string {
    $book = new Spreadsheet;
    $sheet = $book->getActiveSheet();
    $sheet->setTitle($role === 'aim' ? 'AIM_Flight Number' : 'ETL_Flight Number');
    $sheet->fromArray($role === 'aim'
        ? [['Synthetic AIM report'], [], ['#', 'Dep. Date', 'A/C', 'Flight'], ['001', '2026-12-01', 'RP-C1234', '5J001'], ['002', '2026-12-02', 'RP-C5678', '5J002']]
        : [['flightlogno_i', 'acceptance date', 'user sign', 'aircraft', 'etl_flightnumber'], ['0000456', '2026-12-01', 'SYNTHETIC USER', 'RP-C1234', '5J001'], ['0000457', '2026-12-03', 'SYNTHETIC REVIEWER', 'RP-C5678', '5J002'], ['0000458', '2036-12-03', 'SYNTHETIC ALTERNATE', 'RP-C5678', '5J002']]);
    $base = tempnam(sys_get_temp_dir(), "acceptance-{$role}-");
    unlink($base);
    $path = $base.'.xlsx';
    (new Xlsx($book))->save($path);
    $book->disconnectWorksheets();

    return $path;
};

$createCombined = function (): string {
    $book = new Spreadsheet;
    $aim = $book->getActiveSheet();
    $aim->setTitle('AIM_Flight Number');
    $aim->fromArray([
        ['Synthetic combined AIM report'],
        [],
        ['#', 'Dep. Date', 'A/C', 'Flight'],
        ['001', '2026-12-01', 'RP-C1001', '5J001'],
        ['002', '2026-12-02', 'RP-C1002', '5J002'],
        ['003', '2026-12-01', 'RP-C1003', '5J003'],
        ['004', '2026-12-04', 'RP-C1004', '5J004'],
    ]);
    $etl = $book->createSheet();
    $etl->setTitle('ETL_Flight Number');
    $etl->fromArray([
        ['flightlogno_i', 'acceptance date', 'user sign', 'aircraft', 'etl_flightnumber'],
        ['0000456', '2026-12-01', 'COMBINED AUTO', 'RP-C1001', '5J001'],
        ['0000457', '2026-12-03', 'COMBINED REVIEW A', 'RP-C1002', '5J002'],
        ['0000458', '2026-12-03', 'COMBINED REVIEW B', 'RP-C1002', '5J002'],
        ['', '2026-12-04', '', 'RP-C1004', '5J004'],
    ]);
    $base = tempnam(sys_get_temp_dir(), 'acceptance-combined-');
    unlink($base);
    $path = $base.'.xlsx';
    (new Xlsx($book))->save($path);
    $book->disconnectWorksheets();

    return $path;
};

$createPaginatedCandidates = function (): string {
    $book = new Spreadsheet;
    $aim = $book->getActiveSheet();
    $aim->setTitle('AIM_Flight Number');
    $aim->fromArray([
        ['Synthetic paginated-candidate AIM report'],
        [],
        ['#', 'Dep. Date', 'A/C', 'Flight'],
        ['001', '2026-12-10', 'RP-C2100', '5J100'],
        ['002', '2026-12-10', 'RP-C2200', '5J200'],
    ]);
    $etl = $book->createSheet();
    $etl->setTitle('ETL_Flight Number');
    $etlRows = [['flightlogno_i', 'acceptance date', 'user sign', 'aircraft', 'etl_flightnumber']];
    for ($candidate = 1; $candidate <= 30; $candidate++) {
        $etlRows[] = [
            sprintf('%07d', 5000 + $candidate),
            '2026-12-11',
            sprintf('PAGINATION USER %02d', $candidate),
            'RP-C2100',
            '5J100',
        ];
    }
    $etlRows[] = ['0009001', '2026-12-11', 'SWITCH RESULT USER', 'RP-C2200', '5J200'];
    $etlRows[] = ['0009002', '2036-12-11', 'SWITCH RESULT ALTERNATE', 'RP-C2200', '5J200'];
    $etl->fromArray($etlRows);
    $base = tempnam(sys_get_temp_dir(), 'acceptance-pagination-');
    unlink($base);
    $path = $base.'.xlsx';
    (new Xlsx($book))->save($path);
    $book->disconnectWorksheets();

    return $path;
};

$createAssignmentConflicts = function (): string {
    $book = new Spreadsheet;
    $aim = $book->getActiveSheet();
    $aim->setTitle('AIM_Flight Number');
    $aim->fromArray([
        ['Synthetic assignment-conflict AIM report'],
        [],
        ['#', 'Dep. Date', 'A/C', 'Flight'],
        ['001', '2026-12-10', 'RP-C3100', '5J310'],
        ['002', '2026-12-10', 'RP-C3100', '5J310'],
        ['003', '2026-12-10', 'RP-C3201', '5J321'],
        ['004', '2026-12-10', 'RP-C3202', '5J322'],
        ['005', '2026-12-10', 'RP-C3301', '5J331'],
        ['006', '2026-12-10', 'RP-C3302', '5J332'],
    ]);
    $etl = $book->createSheet();
    $etl->setTitle('ETL_Flight Number');
    $etl->fromArray([
        ['flightlogno_i', 'acceptance date', 'user sign', 'aircraft', 'etl_flightnumber'],
        ['0007310', '2026-12-11', 'PHYSICAL SHARED USER', 'RP-C3100', '5J310'],
        ['0007320', '2026-12-11', 'FLIGHT LOG USER A', 'RP-C3201', '5J321'],
        ['0007320', '2026-12-11', 'FLIGHT LOG USER B', 'RP-C3202', '5J322'],
        ['', '2026-12-11', 'BLANK LOG USER A', 'RP-C3301', '5J331'],
        ['', '2026-12-11', 'BLANK LOG USER B', 'RP-C3302', '5J332'],
    ]);
    $base = tempnam(sys_get_temp_dir(), 'acceptance-conflicts-');
    unlink($base);
    $path = $base.'.xlsx';
    (new Xlsx($book))->save($path);
    $book->disconnectWorksheets();

    return $path;
};

$invalidReplacement = tempnam(sys_get_temp_dir(), 'acceptance-invalid-').'.xlsx';
file_put_contents($invalidReplacement, 'This is not an XLSX archive.');

echo json_encode([
    'aim' => $create('aim'),
    'etl' => $create('etl'),
    'combined' => $createCombined(),
    'paginatedCandidates' => $createPaginatedCandidates(),
    'assignmentConflicts' => $createAssignmentConflicts(),
    'invalidReplacement' => $invalidReplacement,
], JSON_THROW_ON_ERROR);
