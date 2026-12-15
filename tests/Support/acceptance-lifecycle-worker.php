<?php

declare(strict_types=1);

use App\Services\AcceptanceDatasetLock;
use App\Services\AcceptanceDatasetService;
use App\Services\AcceptanceExportReadinessService;
use App\Services\AcceptanceMatchingService;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$payload = json_decode(base64_decode($argv[1], true), true, flags: JSON_THROW_ON_ERROR);
file_put_contents($payload['ready'], 'ready');
while (! is_file($payload['go'])) {
    usleep(5_000);
}
file_put_contents($payload['attempted'], 'attempted');

try {
    $result = $app->make(AcceptanceDatasetLock::class)->exclusive($payload['dataset'], function () use ($app, $payload): mixed {
        file_put_contents($payload['held'], 'held');
        while (! is_file($payload['release'])) {
            usleep(5_000);
        }
        $matching = $app->make(AcceptanceMatchingService::class);
        if ($payload['operation'] === 'export') {
            return $app->make(AcceptanceExportReadinessService::class)->snapshot($payload['dataset']);
        }
        if ($payload['operation'] === 'confirm') {
            return $matching->confirm($payload['dataset'], $payload['result_id'], $payload['run_id'], $payload['etl_record_id'], 1, 1, null);
        }
        if ($payload['operation'] === 'rerun') {
            return $matching->match($payload['dataset'], true, 1, null, null, $payload['acknowledgement']);
        }

        return $matching->destructiveAction($payload['dataset'], $payload['action'], $payload['acknowledgement'], function () use ($app, $payload): bool {
            if ($payload['invalidate']) {
                $app->make(AcceptanceDatasetService::class)->deleteUnlocked($payload['dataset']);
            }

            return true;
        });
    });
    echo json_encode(['ok' => true, 'result' => $result], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    echo json_encode(['ok' => false, 'type' => $exception::class, 'message' => $exception->getMessage()], JSON_THROW_ON_ERROR);
}
