<?php

namespace Tests\Feature;

use App\Services\AcceptanceMatchingService;
use Illuminate\Support\Facades\Storage;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AcceptanceDestructiveActionTest extends TestCase
{
    #[DataProvider('destructiveActions')]
    public function test_every_destructive_action_requires_the_exact_current_acknowledgement(string $action): void
    {
        Storage::fake('local');
        [$dataset, $runId, $resultId, $etlRecordId] = $this->reviewableDataset();
        $service = app(AcceptanceMatchingService::class);
        $service->confirm($dataset, $resultId, $runId, $etlRecordId, 1, 1, null);
        $state = $service->summary($dataset);
        $acknowledgement = ['action' => $action, 'workspace_id' => 'acceptance:'.$dataset['owner_id'], 'dataset_id' => $dataset['id'], 'run_id' => $runId, 'source_revision' => $dataset['source_revision'], 'review_state_revision' => $state['review_state_revision']];

        foreach ([[], [...$acknowledgement, 'action' => 'wrong_action'], [...$acknowledgement, 'review_state_revision' => str_repeat('0', 64)]] as $invalid) {
            $mutated = false;
            try {
                $service->destructiveAction($dataset, $action, $invalid, function () use (&$mutated): void {
                    $mutated = true;
                });
                $this->fail('An invalid destructive acknowledgement was accepted.');
            } catch (RuntimeException $exception) {
                $this->assertSame('The reviewed dataset changed. Refresh and acknowledge the current state before continuing.', $exception->getMessage());
            }
            $this->assertFalse($mutated);
            $this->assertSame(1, $service->summary($dataset)['manual_confirmation_count']);
            $this->assertCount(1, $service->history($dataset, $resultId));
        }

        $this->assertTrue($service->destructiveAction($dataset, $action, $acknowledgement, fn (): bool => true));
    }

    /** @return array<string, array{string}> */
    public static function destructiveActions(): array
    {
        return ['AIM replacement' => ['replace_workbook:aim'], 'ETL replacement' => ['replace_workbook:etl'], 'combined replacement' => ['replace_workbook:combined'], 'workbook removal' => ['remove_workbook:aim'], 'workspace reset' => ['reset_workspace'], 'mapping change' => ['change_mapping'], 'dataset re-extraction' => ['reextract_dataset'], 'explicit dataset deletion' => ['delete_dataset'], 'matching rerun' => ['rerun_matching']];
    }

    /** @return array{array<string, mixed>, string, string, string} */
    private function reviewableDataset(): array
    {
        $dataset = ['id' => '88888888-8888-4888-8888-888888888888', 'owner_id' => 1, 'storage_path' => 'acceptance-datasets/1/review.sqlite', 'source_revision' => str_repeat('a', 64), 'expires_at' => now()->addHour()->toIso8601String()];
        Storage::disk('local')->makeDirectory('acceptance-datasets/1');
        $database = new PDO('sqlite:'.Storage::disk('local')->path($dataset['storage_path']));
        $database->exec('CREATE TABLE records (record_id TEXT PRIMARY KEY, role TEXT NOT NULL, row_number INTEGER NOT NULL, source_json TEXT NOT NULL, original_json TEXT NOT NULL, normalized_json TEXT NOT NULL, validation_json TEXT NOT NULL, cell_metadata_json TEXT NOT NULL, normalized_flight TEXT, normalized_aircraft TEXT, normalized_date TEXT, flight_log_number TEXT, status TEXT NOT NULL, is_duplicate INTEGER NOT NULL DEFAULT 0, duplicate_group TEXT); CREATE INDEX records_keys ON records(role,normalized_flight,normalized_date,normalized_aircraft);');
        foreach ([['aim-1', 'aim', '2026-12-10'], ['etl-1', 'etl', '2026-12-11'], ['etl-2', 'etl', '2036-12-11']] as [$recordId, $role, $date]) {
            $dateField = $role === 'aim' ? 'departure_date' : 'acceptance_date';
            $original = [$dateField => $date, 'aircraft' => 'RP-C1001', 'flight_number' => '5J001'];
            if ($role === 'etl') {
                $original += ['user_sign' => 'REVIEWER', 'flight_log_number' => '0000001'];
            }
            $statement = $database->prepare('INSERT INTO records VALUES(:id,:role,2,:source,:original,:normalized,:validation,"{}","5J001","RP-C1001",:date,:log,"valid",0,NULL)');
            $statement->execute([':id' => $recordId, ':role' => $role, ':source' => json_encode(['row_number' => 2]), ':original' => json_encode($original), ':normalized' => json_encode($original), ':validation' => json_encode(['status' => 'valid', 'issues' => []]), ':date' => $date, ':log' => $role === 'etl' ? '0000001' : '']);
        }
        $matching = app(AcceptanceMatchingService::class)->match($dataset);
        $result = app(AcceptanceMatchingService::class)->results($dataset, 1, '', 'needs_review')['data'][0];
        $candidate = app(AcceptanceMatchingService::class)->candidates($dataset, $result['result_id'], 1)['data'][0];

        return [$dataset, $matching['run_id'], $result['result_id'], $candidate['etl_record_id']];
    }
}
