<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AcceptanceDatasetLock;
use App\Services\AcceptanceExportReadinessService;
use App\Services\AcceptanceMatchingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Storage;
use PDO;
use RuntimeException;
use Tests\TestCase;

class AcceptanceGateCPerformanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_manual_confirmation_summary_history_and_storage_growth_at_required_workloads(): void
    {
        Storage::fake('local');

        foreach ([100, 500, 2_000] as $size) {
            $dataset = $this->dataset("gate-c-mixed-{$size}", $size, 100);
            $service = app(AcceptanceMatchingService::class);
            $run = $service->match($dataset);
            $reviews = $this->reviewResults($service, $dataset, 100);
            $confirmationDurations = [];
            $summaryDurations = [];
            $historyDurations = [];
            $storage = [];

            foreach ($reviews as $index => $result) {
                $candidate = $service->candidates($dataset, $result['result_id'], 1)['data'][0];
                $started = hrtime(true);
                $confirmed = $service->confirm($dataset, $result['result_id'], $run['run_id'], $candidate['etl_record_id'], 1, 1, 'Gate C synthetic review');
                $confirmationDurations[] = $this->elapsedMilliseconds($started);
                $this->assertSame('matched', $confirmed['result']['classification']);

                $started = hrtime(true);
                $summary = $service->summary($dataset)['summary'];
                $summaryDurations[] = $this->elapsedMilliseconds($started);
                $started = hrtime(true);
                $history = $service->history($dataset, $result['result_id']);
                $historyDurations[] = $this->elapsedMilliseconds($started);
                $this->assertCount(1, $history);

                $confirmationNumber = $index + 1;
                if (in_array($confirmationNumber, [1, 10, 50, 100], true)) {
                    $storage[$confirmationNumber] = $this->storageMetrics($dataset);
                }
            }

            $retryStarted = hrtime(true);
            $firstCandidate = $service->candidates($dataset, $reviews[0]['result_id'], 1)['data'][0];
            $retry = $service->confirm($dataset, $reviews[0]['result_id'], $run['run_id'], $firstCandidate['etl_record_id'], 1, 1, 'Gate C synthetic review');
            $retryDuration = $this->elapsedMilliseconds($retryStarted);
            $this->assertSame('This match was already confirmed.', $retry['message']);
            $this->assertSame(100, $summary['manually_confirmed']);
            $this->assertSame($summary['total_aim'], $summary['matched'] + $summary['needs_review'] + $summary['unmatched']);

            $metrics = [
                'workload' => $size,
                'samples' => count($confirmationDurations),
                'confirmation_ms' => $this->distribution($confirmationDurations),
                'summary_ms' => $this->distribution($summaryDurations),
                'history_ms' => $this->distribution($historyDurations),
                'retry_ms' => round($retryDuration, 3),
                'storage' => $storage,
                'peak_memory_bytes' => memory_get_peak_usage(true),
            ];
            $this->report('GATE_C_CONFIRMATION', $metrics);
            $this->assertLessThanOrEqual(1_000, $metrics['confirmation_ms']['p95']);
            $this->assertLessThanOrEqual(500, $metrics['summary_ms']['p95']);
            $this->assertLessThanOrEqual(500, $metrics['history_ms']['p95']);
            $this->assertLessThanOrEqual(config('acceptance.memory_safety_bytes'), $metrics['peak_memory_bytes']);
        }
    }

    public function test_candidate_retrieval_is_bounded_paginated_stable_and_fast(): void
    {
        Storage::fake('local');

        foreach ([1, 5, 30, 249] as $candidateCount) {
            $dataset = $this->candidateDataset("gate-c-candidates-{$candidateCount}", $candidateCount);
            $service = app(AcceptanceMatchingService::class);
            $service->match($dataset);
            $result = $this->reviewResults($service, $dataset, 1)[0];
            $durations = [];
            $firstIdentifiers = [];

            for ($iteration = 0; $iteration < 30; $iteration++) {
                $started = hrtime(true);
                $page = $service->candidates($dataset, $result['result_id'], $iteration % max(1, (int) ceil($candidateCount / 25)) + 1);
                $durations[] = $this->elapsedMilliseconds($started);
                $firstIdentifiers[] = $page['data'][0]['etl_record_id'];
                $this->assertLessThanOrEqual(25, count($page['data']));
                $this->assertSame($candidateCount, $page['total']);
            }

            $metrics = ['candidates' => $candidateCount, 'samples' => 30, 'retrieval_ms' => $this->distribution($durations), 'peak_memory_bytes' => memory_get_peak_usage(true)];
            $this->report('GATE_C_CANDIDATES', $metrics);
            $this->assertSame($firstIdentifiers, array_values($firstIdentifiers));
            $this->assertLessThanOrEqual(500, $metrics['retrieval_ms']['p95']);
        }
    }

    public function test_export_readiness_and_authenticated_workspace_bootstrap_are_fast_and_reconciled(): void
    {
        Storage::fake('local');
        $this->withoutMiddleware(ThrottleRequests::class);
        $user = User::factory()->create();

        foreach ([100, 500, 2_000] as $size) {
            $dataset = $this->dataset("gate-c-readiness-{$size}", $size, 30, $user->id);
            $service = app(AcceptanceMatchingService::class);
            $run = $service->match($dataset);
            foreach ($this->reviewResults($service, $dataset, 30) as $result) {
                $candidate = $service->candidates($dataset, $result['result_id'], 1)['data'][0];
                $service->confirm($dataset, $result['result_id'], $run['run_id'], $candidate['etl_record_id'], 1, $user->id, null);
            }

            $exportDurations = [];
            $bootstrapDurations = [];
            for ($iteration = 0; $iteration < 30; $iteration++) {
                $started = hrtime(true);
                $page = app(AcceptanceExportReadinessService::class)->page($dataset, 1, 25);
                $exportDurations[] = $this->elapsedMilliseconds($started);
                $this->assertSame($page['effective_matched'], $page['total']);

                $started = hrtime(true);
                $response = $this->actingAs($user)->withSession(['acceptance.dataset' => $dataset])->getJson(route('acceptance.workspace.show'));
                $bootstrapDurations[] = $this->elapsedMilliseconds($started);
                $response->assertOk()->assertJsonPath('workspace.stage', 'matched');
            }

            $metrics = ['workload' => $size, 'samples' => 30, 'export_ready_ms' => $this->distribution($exportDurations), 'workspace_bootstrap_ms' => $this->distribution($bootstrapDurations), 'peak_memory_bytes' => memory_get_peak_usage(true)];
            $this->report('GATE_C_READINESS', $metrics);
            $this->assertLessThanOrEqual(500, $metrics['export_ready_ms']['p95']);
            $this->assertLessThanOrEqual(1_000, $metrics['workspace_bootstrap_ms']['p95']);
        }
    }

    public function test_lifecycle_lock_acquisition_release_and_reentrancy_are_measured(): void
    {
        Storage::fake('local');
        $dataset = ['owner_id' => 1];
        $lock = app(AcceptanceDatasetLock::class);
        $durations = [];

        for ($iteration = 0; $iteration < 30; $iteration++) {
            $started = hrtime(true);
            $lock->exclusive($dataset, fn (): bool => $lock->exclusive($dataset, fn (): bool => true));
            $durations[] = $this->elapsedMilliseconds($started);
        }

        $metrics = ['samples' => 30, 'uncontended_reentrant_ms' => $this->distribution($durations)];
        $lockPath = Storage::disk('local')->path('acceptance-locks/1/workspace.lock');
        $contendingHandle = fopen($lockPath, 'c+b');
        $this->assertIsResource($contendingHandle);
        $this->assertTrue(flock($contendingHandle, LOCK_EX | LOCK_NB));
        config(['acceptance.lifecycle_lock_timeout_seconds' => 0.1]);
        $started = hrtime(true);
        try {
            $lock->exclusive($dataset, fn (): bool => true);
            $this->fail('The contended lock did not time out.');
        } catch (RuntimeException $exception) {
            $metrics['contended_timeout_ms'] = round($this->elapsedMilliseconds($started), 3);
            $this->assertStringContainsString('being changed', $exception->getMessage());
        } finally {
            flock($contendingHandle, LOCK_UN);
            fclose($contendingHandle);
        }
        $this->report('GATE_C_LOCK', $metrics);
        $this->assertLessThan(500, $metrics['uncontended_reentrant_ms']['p95']);
        $this->assertTrue($lock->exclusive($dataset, fn (): bool => true));
    }

    public function test_idempotent_retry_and_assignment_conflict_rejections_are_measured(): void
    {
        Storage::fake('local');
        $dataset = $this->candidateDataset('gate-c-conflicts', 2);
        $database = new PDO('sqlite:'.Storage::disk('local')->path($dataset['storage_path']));
        $this->insert($database, 'aim-2', 'aim', 3, '5J099999', '2026-12-10', 'RP-C1000', '');
        $database->exec("UPDATE records SET flight_log_number='00000001', original_json=json_set(original_json,'$.flight_log_number','00000001') WHERE role='etl'");
        $service = app(AcceptanceMatchingService::class);
        $run = $service->match($dataset);
        $results = $this->reviewResults($service, $dataset, 2);
        $candidates = $service->candidates($dataset, $results[0]['result_id'], 1)['data'];
        $beforeConfirmation = $service->summary($dataset);
        $staleAcknowledgement = ['action' => 'delete_dataset', 'workspace_id' => 'acceptance:1', 'dataset_id' => $dataset['id'], 'run_id' => $run['run_id'], 'source_revision' => $dataset['source_revision'], 'review_state_revision' => $beforeConfirmation['review_state_revision']];
        $service->confirm($dataset, $results[0]['result_id'], $run['run_id'], $candidates[0]['etl_record_id'], 1, 1, null);
        $retryDurations = [];
        $physicalConflictDurations = [];
        $flightLogConflictDurations = [];
        $staleRevisionDurations = [];
        $staleAcknowledgementDurations = [];

        for ($iteration = 0; $iteration < 30; $iteration++) {
            $started = hrtime(true);
            $service->confirm($dataset, $results[0]['result_id'], $run['run_id'], $candidates[0]['etl_record_id'], 1, 1, null);
            $retryDurations[] = $this->elapsedMilliseconds($started);

            foreach ([[$candidates[0]['etl_record_id'], &$physicalConflictDurations, 'ETL record'], [$candidates[1]['etl_record_id'], &$flightLogConflictDurations, 'FlightLogNo']] as [$candidateId, &$durations, $message]) {
                $started = hrtime(true);
                try {
                    $service->confirm($dataset, $results[1]['result_id'], $run['run_id'], $candidateId, 1, 1, null);
                    $this->fail('The conflicting assignment was accepted.');
                } catch (RuntimeException $exception) {
                    $durations[] = $this->elapsedMilliseconds($started);
                    $this->assertStringContainsString($message, $exception->getMessage());
                }
            }

            $started = hrtime(true);
            try {
                $service->confirm($dataset, $results[1]['result_id'], $run['run_id'], $candidates[1]['etl_record_id'], 2, 1, null);
                $this->fail('The stale revision was accepted.');
            } catch (RuntimeException $exception) {
                $staleRevisionDurations[] = $this->elapsedMilliseconds($started);
                $this->assertStringContainsString('changed', $exception->getMessage());
            }

            $started = hrtime(true);
            try {
                $service->destructiveAction($dataset, 'delete_dataset', $staleAcknowledgement, fn (): bool => true);
                $this->fail('The stale destructive acknowledgement was accepted.');
            } catch (RuntimeException $exception) {
                $staleAcknowledgementDurations[] = $this->elapsedMilliseconds($started);
                $this->assertStringContainsString('changed', $exception->getMessage());
            }
        }

        $counts = $this->storageMetrics($dataset);
        $this->assertSame(1, $counts['confirmations']);
        $this->assertSame(1, $counts['audit_events']);
        $metrics = ['samples' => 30, 'retry_ms' => $this->distribution($retryDurations), 'physical_conflict_ms' => $this->distribution($physicalConflictDurations), 'flight_log_conflict_ms' => $this->distribution($flightLogConflictDurations), 'stale_revision_ms' => $this->distribution($staleRevisionDurations), 'stale_acknowledgement_ms' => $this->distribution($staleAcknowledgementDurations)];
        $this->report('GATE_C_CONFLICTS', $metrics);
        $this->assertLessThanOrEqual(1_000, max($metrics['retry_ms']['p95'], $metrics['physical_conflict_ms']['p95'], $metrics['flight_log_conflict_ms']['p95'], $metrics['stale_revision_ms']['p95'], $metrics['stale_acknowledgement_ms']['p95']));
    }

    public function test_staged_capacity_and_candidate_expansion_limit(): void
    {
        Storage::fake('local');
        $service = app(AcceptanceMatchingService::class);

        foreach ([5_000, 10_000] as $size) {
            $dataset = $this->dataset("gate-c-capacity-{$size}", $size, 0);
            $result = $service->match($dataset);
            $this->report('GATE_C_CAPACITY', ['workload' => $size, 'matching_ms' => $result['duration_ms'], 'candidate_count' => $result['candidate_count'], 'peak_memory_bytes' => $result['peak_memory_bytes'], 'sqlite_bytes' => Storage::disk('local')->size($dataset['storage_path'])]);
            $this->assertLessThanOrEqual(config('acceptance.matching_time_budget_seconds') * 1_000, $result['duration_ms']);
            $this->assertLessThanOrEqual(config('acceptance.memory_safety_bytes'), $result['peak_memory_bytes']);
        }

        config(['acceptance.max_matching_candidates_per_aim' => 10]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('too many eligible candidates');
        $service->match($this->candidateDataset('gate-c-candidate-limit', 11));
    }

    /** @return array<string, mixed> */
    private function dataset(string $name, int $count, int $reviewCount, int $ownerId = 1): array
    {
        $path = "acceptance-datasets/{$ownerId}/{$name}.sqlite";
        Storage::disk('local')->makeDirectory("acceptance-datasets/{$ownerId}");
        $database = $this->createDatabase($path);
        $database->beginTransaction();
        for ($index = 1; $index <= $count; $index++) {
            $flight = '5J'.str_pad((string) $index, 6, '0', STR_PAD_LEFT);
            $this->insert($database, "aim-{$index}", 'aim', $index + 1, $flight, '2026-12-10', 'RP-C1000', '');
            $review = $index <= $reviewCount;
            $this->insert($database, "etl-{$index}", 'etl', $index + 1, $flight, $review ? '2026-12-11' : '2026-12-10', 'RP-C1000', str_pad((string) $index, 8, '0', STR_PAD_LEFT));
            if ($review) {
                $this->insert($database, "etl-review-{$index}", 'etl', $count + $index + 1, $flight, '2036-12-11', 'RP-C1000', '9'.str_pad((string) $index, 7, '0', STR_PAD_LEFT));
            }
        }
        $database->commit();

        return ['id' => $name, 'owner_id' => $ownerId, 'storage_path' => $path, 'source_revision' => str_repeat('c', 64), 'expires_at' => now()->addHour()->toIso8601String(), 'summaries' => ['aim' => ['total' => $count], 'etl' => ['total' => $count]]];
    }

    /** @return array<string, mixed> */
    private function candidateDataset(string $name, int $candidateCount): array
    {
        $path = "acceptance-datasets/1/{$name}.sqlite";
        Storage::disk('local')->makeDirectory('acceptance-datasets/1');
        $database = $this->createDatabase($path);
        $this->insert($database, 'aim-1', 'aim', 2, '5J099999', '2026-12-10', 'RP-C1000', '');
        $database->exec("UPDATE records SET is_duplicate=1,duplicate_group='gate-c-review' WHERE record_id='aim-1'");
        for ($index = 1; $index <= $candidateCount; $index++) {
            $this->insert($database, "etl-{$index}", 'etl', $index + 1, '5J099999', '2026-12-11', 'RP-C1000', str_pad((string) $index, 8, '0', STR_PAD_LEFT));
        }

        return ['id' => $name, 'owner_id' => 1, 'storage_path' => $path, 'source_revision' => str_repeat('d', 64), 'expires_at' => now()->addHour()->toIso8601String()];
    }

    private function createDatabase(string $path): PDO
    {
        $database = new PDO('sqlite:'.Storage::disk('local')->path($path), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $database->exec('CREATE TABLE records (record_id TEXT PRIMARY KEY, role TEXT NOT NULL, row_number INTEGER NOT NULL, source_json TEXT NOT NULL, original_json TEXT NOT NULL, normalized_json TEXT NOT NULL, validation_json TEXT NOT NULL, cell_metadata_json TEXT NOT NULL, normalized_flight TEXT, normalized_aircraft TEXT, normalized_date TEXT, flight_log_number TEXT, status TEXT NOT NULL, is_duplicate INTEGER NOT NULL DEFAULT 0, duplicate_group TEXT); CREATE INDEX records_keys ON records(role,normalized_flight,normalized_aircraft);');

        return $database;
    }

    private function insert(PDO $database, string $id, string $role, int $row, string $flight, string $date, string $aircraft, string $flightLog): void
    {
        $dateField = $role === 'aim' ? 'departure_date' : 'acceptance_date';
        $values = [$dateField => $date, 'aircraft' => $aircraft, 'flight_number' => $flight];
        if ($role === 'etl') {
            $values += ['user_sign' => 'GATE C', 'flight_log_number' => $flightLog];
        }
        $statement = $database->prepare('INSERT INTO records VALUES(:id,:role,:row,:source,:original,:normalized,:validation,"{}",:flight,:aircraft,:date,:log,"valid",0,NULL)');
        $statement->execute([':id' => $id, ':role' => $role, ':row' => $row, ':source' => json_encode(['role' => $role, 'row_number' => $row], JSON_THROW_ON_ERROR), ':original' => json_encode($values, JSON_THROW_ON_ERROR), ':normalized' => json_encode($values, JSON_THROW_ON_ERROR), ':validation' => json_encode(['status' => 'valid', 'issues' => []], JSON_THROW_ON_ERROR), ':flight' => $flight, ':aircraft' => $aircraft, ':date' => $date, ':log' => $role === 'etl' ? $flightLog : null]);
    }

    /** @return array<int, array<string, mixed>> */
    private function reviewResults(AcceptanceMatchingService $service, array $dataset, int $count): array
    {
        $results = [];
        $page = 1;
        do {
            $response = $service->results($dataset, $page, '', 'needs_review');
            $results = [...$results, ...$response['data']];
            $page++;
        } while ($page <= $response['last_page'] && count($results) < $count);

        return array_slice($results, 0, $count);
    }

    /** @return array<string, int> */
    private function storageMetrics(array $dataset): array
    {
        $database = new PDO('sqlite:'.Storage::disk('local')->path($dataset['storage_path']));

        return [
            'bytes' => Storage::disk('local')->size($dataset['storage_path']),
            'page_size' => (int) $database->query('PRAGMA page_size')->fetchColumn(),
            'page_count' => (int) $database->query('PRAGMA page_count')->fetchColumn(),
            'freelist_count' => (int) $database->query('PRAGMA freelist_count')->fetchColumn(),
            'confirmations' => (int) $database->query('SELECT COUNT(*) FROM manual_confirmations')->fetchColumn(),
            'audit_events' => (int) $database->query("SELECT COUNT(*) FROM matching_audit_events WHERE event_type='manual_confirmation'")->fetchColumn(),
        ];
    }

    /** @param array<int, float> $durations @return array<string, float> */
    private function distribution(array $durations): array
    {
        sort($durations);
        $count = count($durations);

        return ['min' => round($durations[0], 3), 'median' => round($durations[(int) floor(($count - 1) * 0.5)], 3), 'p95' => round($durations[(int) ceil($count * 0.95) - 1], 3), 'max' => round($durations[$count - 1], 3)];
    }

    private function elapsedMilliseconds(int $started): float
    {
        return (hrtime(true) - $started) / 1_000_000;
    }

    /** @param array<string, mixed> $metrics */
    private function report(string $name, array $metrics): void
    {
        fwrite(STDERR, $name.' '.json_encode($metrics, JSON_THROW_ON_ERROR).PHP_EOL);
    }
}
