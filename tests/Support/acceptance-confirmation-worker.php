<?php

declare(strict_types=1);

use App\Services\AcceptanceMatchingService;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$payload = json_decode(base64_decode($argv[1], true), true, flags: JSON_THROW_ON_ERROR);
file_put_contents($payload['ready'], 'ready');
$deadline = microtime(true) + 10;
while (! is_file($payload['go']) && microtime(true) < $deadline) {
    usleep(10_000);
}
try {
    $result = $app->make(AcceptanceMatchingService::class)->confirm($payload['dataset'], $payload['result_id'], $payload['run_id'], $payload['etl_record_id'], 1, 1, null);
    echo json_encode(['ok' => true, 'message' => $result['message']], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    echo json_encode(['ok' => false, 'type' => $exception::class, 'message' => $exception->getMessage()], JSON_THROW_ON_ERROR);
}
