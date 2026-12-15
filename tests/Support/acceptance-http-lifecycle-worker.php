<?php

declare(strict_types=1);

use App\Services\AcceptanceDatasetLock;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();
$payload = json_decode(base64_decode($argv[1], true), true, flags: JSON_THROW_ON_ERROR);
config(['session.driver' => 'file', 'session.encrypt' => false]);
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $payload['database_path']]);
DB::purge('sqlite');

$app->singleton(AcceptanceDatasetLock::class, fn () => new class($payload) extends AcceptanceDatasetLock
{
    public function __construct(private readonly array $checkpoint) {}

    public function exclusive(array $dataset, callable $operation): mixed
    {
        return parent::exclusive($dataset, function () use ($operation): mixed {
            file_put_contents($this->checkpoint['held'], 'held');
            while (! is_file($this->checkpoint['release'])) {
                usleep(5_000);
            }

            return $operation();
        });
    }
});

file_put_contents($payload['ready'], 'ready');
while (! is_file($payload['go'])) {
    usleep(5_000);
}
file_put_contents($payload['attempted'], 'attempted');

$cookieName = (string) config('session.cookie');
$cookie = $app['encrypter']->encrypt(CookieValuePrefix::create($cookieName, $app['encrypter']->getKey()).$payload['session_id'], false);
$server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_CONTENT_TYPE' => 'application/json'];
$parameters = $payload['body'] ?? [];
$files = [];
if (isset($payload['upload_path'])) {
    $files['file'] = new UploadedFile($payload['upload_path'], 'replacement.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    $server['HTTP_CONTENT_TYPE'] = 'multipart/form-data';
}
$request = Request::create($payload['uri'], $payload['method'], $parameters, [$cookieName => $cookie], $files, $server, isset($payload['upload_path']) ? null : json_encode($parameters, JSON_THROW_ON_ERROR));
$kernel = $app->make(HttpKernel::class);

try {
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    $outcome = ['ok' => $response->isSuccessful(), 'status' => $response->getStatusCode(), 'body' => json_decode($response->getContent(), true), 'session' => json_decode((string) file_get_contents(config('session.files').DIRECTORY_SEPARATOR.$payload['session_id']), true)];
} catch (Throwable $exception) {
    $outcome = ['ok' => false, 'status' => 500, 'type' => $exception::class, 'message' => $exception->getMessage()];
}
file_put_contents($payload['outcome'], json_encode($outcome, JSON_THROW_ON_ERROR));
echo json_encode($outcome, JSON_THROW_ON_ERROR);
