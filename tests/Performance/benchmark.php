<?php

declare(strict_types=1);

use App\Services\ExtractionService;
use App\Services\MatchingService;

require dirname(__DIR__, 2).'/vendor/autoload.php';

ob_start();
require dirname(__DIR__).'/Browser/generate-fixtures.php';
$fixtures = json_decode((string) ob_get_clean(), true, flags: JSON_THROW_ON_ERROR);

$extractionService = new ExtractionService;
$extraction = [];
foreach (['pdf' => 'extractPdf', 'xlsx' => 'extractXlsx'] as $type => $method) {
    $started = hrtime(true);
    [$records] = $extractionService->{$method}($fixtures[$type]);
    $extraction[$type] = [
        'milliseconds' => round((hrtime(true) - $started) / 1e6, 1),
        'records' => count($records),
    ];
    unlink($fixtures[$type]);
}

$records = [];
for ($index = 0; $index < 220; $index++) {
    $sequence = str_pad((string) (7100000 + $index), 7, '0', STR_PAD_LEFT);
    $date = '2026-08-'.str_pad((string) (($index % 20) + 1), 2, '0', STR_PAD_LEFT);
    $records[] = ['identifier' => $sequence, 'type' => 'Sequence', 'date' => $date, 'description' => "MULTILINE INSPECTION\nHYDRAULIC PANEL UNIT {$index}", 'closingSign' => $index % 3 ? 'TECH-9' : '', 'closingStation' => $index % 4 ? 'MNL' : '', 'aircraft' => 'RP-C900', 'ata' => '29-10'];
    $records[] = ['identifier' => (string) (101000000 + $index), 'type' => 'ELB WO', 'date' => $date, 'description' => "MULTILINE INSPECTION HYDRAULIC PANNEL UNIT {$index} SEQ {$sequence}", 'closingSign' => $index % 3 ? 'TECH-9' : '', 'closingStation' => $index % 4 ? 'MNL' : '', 'aircraft' => 'RP-C900', 'ata' => '29-10'];
    $records[] = ['identifier' => (string) (102000000 + $index), 'type' => 'ELB WO', 'date' => $date, 'description' => "DUPLICATE GENERAL INSPECTION ITEM {$index}", 'closingSign' => '', 'closingStation' => '', 'aircraft' => 'RP-C901', 'ata' => ''];
}

$direct = (new MatchingService)->matchRecordsDetailed($records);
$endpoint = null;
if (isset($argv[1])) {
    $curl = curl_init(rtrim($argv[1], '/').'/api/match');
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['records' => $records], JSON_THROW_ON_ERROR),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 120,
    ]);
    $started = hrtime(true);
    $body = curl_exec($curl);
    $endpoint = [
        'wallMilliseconds' => round((hrtime(true) - $started) / 1e6, 1),
        'httpStatus' => curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
        'response' => json_decode((string) $body, true, flags: JSON_THROW_ON_ERROR)['performance'] ?? null,
    ];
    curl_close($curl);
}

echo json_encode([
    'extraction' => $extraction,
    'dataset' => ['records' => count($records), 'sequences' => 220, 'elbs' => 440],
    'directMatching' => $direct['performance'],
    'endpointMatching' => $endpoint,
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
