<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AcceptanceExportReadinessService;
use App\Services\AcceptanceMatchingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PDO;
use RuntimeException;
use Tests\TestCase;

class AcceptanceMatchControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_runs_deterministic_matching_and_exposes_paginated_evidence(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $dataset = $this->dataset($user->id);

        $response = $this->actingAs($user)->withSession(['acceptance.dataset' => $dataset])->postJson(route('acceptance.matches.store', $dataset['id']));
        $response->assertOk()->assertJsonPath('matching.rule_version', 'acceptance-matching-v2')->assertJsonPath('matching.summary.total_aim', 6)->assertJsonPath('matching.summary.matched', 2)->assertJsonPath('matching.summary.needs_review', 3)->assertJsonPath('matching.summary.unmatched', 1);
        $runId = $response->json('matching.run_id');

        $matched = $this->getJson(route('acceptance.matches.index', $dataset['id']).'?classification=matched');
        $matched->assertOk()->assertJsonPath('results.total', 2)->assertJsonPath('results.data.0.reasons.0', 'exact_match')->assertJsonPath('results.data.0.selected_etl.original.flight_log_number', '0000001')->assertJsonPath('results.data.1.selected_etl.original.flight_log_number', '');

        $review = $this->getJson(route('acceptance.matches.index', $dataset['id']).'?classification=needs_review&search=5J002');
        $review->assertOk()->assertJsonPath('results.total', 1)->assertJsonPath('results.data.0.selected_etl', null)->assertJsonPath('results.data.0.eligible_candidate_count', 2);
        $resultId = $review->json('results.data.0.result_id');
        $this->getJson(route('acceptance.matches.show', [$dataset['id'], $resultId]))->assertOk()->assertJsonPath('result.reasons.0', 'multiple_exact_candidates');
        $candidates = $this->getJson(route('acceptance.matches.candidates', [$dataset['id'], $resultId]));
        $candidates->assertOk()->assertJsonPath('candidates.total', 2)->assertJsonPath('candidates.data.0.date_difference.signed_days', 1)->assertJsonPath('candidates.data.0.available', true);
        $etlId = $candidates->json('candidates.data.0.etl_record_id');
        $confirmation = $this->postJson(route('acceptance.matches.confirm', [$dataset['id'], $resultId]), ['run_id' => $runId, 'etl_record_id' => $etlId, 'expected_revision' => 1, 'note' => '<reviewed safely>']);
        $confirmation->assertOk()->assertJsonPath('result.original_classification', 'needs_review')->assertJsonPath('result.classification', 'matched')->assertJsonPath('result.match_method', 'manual')->assertJsonPath('result.revision', 2)->assertJsonPath('result.confirmation.note', '<reviewed safely>')->assertJsonPath('summary.matched', 3)->assertJsonPath('summary.automatically_matched', 2)->assertJsonPath('summary.manually_confirmed', 1)->assertJsonPath('summary.needs_review', 2);
        $this->postJson(route('acceptance.matches.confirm', [$dataset['id'], $resultId]), ['run_id' => $runId, 'etl_record_id' => $etlId, 'expected_revision' => 1])->assertOk()->assertJsonPath('message', 'This match was already confirmed.');
        $this->getJson(route('acceptance.matches.history', [$dataset['id'], $resultId]))->assertOk()->assertJsonCount(1, 'history')->assertJsonPath('history.0.event_type', 'manual_confirmation');
        $state = app(AcceptanceMatchingService::class)->summary($dataset);
        try {
            app(AcceptanceMatchingService::class)->destructiveAction($dataset, 'replace_workbook:aim', ['action' => 'replace_workbook:aim', 'workspace_id' => 'acceptance:'.$dataset['owner_id'], 'dataset_id' => $dataset['id'], 'run_id' => $runId, 'source_revision' => $dataset['source_revision'], 'review_state_revision' => str_repeat('0', 64)], fn () => true);
            $this->fail('A stale destructive acknowledgement was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The reviewed dataset changed. Refresh and acknowledge the current state before continuing.', $exception->getMessage());
        }
        $this->assertTrue(app(AcceptanceMatchingService::class)->destructiveAction($dataset, 'replace_workbook:aim', ['action' => 'replace_workbook:aim', 'workspace_id' => 'acceptance:'.$dataset['owner_id'], 'dataset_id' => $dataset['id'], 'run_id' => $runId, 'source_revision' => $dataset['source_revision'], 'review_state_revision' => $state['review_state_revision']], fn () => true));
        $exportReady = app(AcceptanceExportReadinessService::class)->page($dataset);
        $this->assertSame($exportReady['effective_matched'], $exportReady['total']);
        $this->assertCount(3, $exportReady['data']);
        $this->assertSame('0000002', collect($exportReady['data'])->firstWhere('flight', '5J002')['flight_log_number']);

        $conflicts = $this->getJson(route('acceptance.matches.index', $dataset['id']).'?classification=needs_review&search=5J004');
        $conflicts->assertOk()->assertJsonPath('results.total', 2)->assertJsonPath('results.data.0.assignment_conflict', true)->assertJsonPath('results.data.1.assignment_conflict', true);
        $this->getJson(route('acceptance.matches.index', $dataset['id']).'?classification=invalid')->assertUnprocessable();
        $this->getJson(route('acceptance.matches.index', $dataset['id']).'?page=0')->assertUnprocessable();

        $this->postJson(route('acceptance.matches.store', $dataset['id']))->assertUnprocessable()->assertJsonPath('error', 'The reviewed dataset changed. Refresh and acknowledge the current state before continuing.');
        $this->postJson(route('acceptance.matches.store', $dataset['id']), ['reset_confirmations' => true, 'expected_run_id' => $runId, 'expected_confirmation_count' => 0])->assertUnprocessable();
        $rerun = $this->postJson(route('acceptance.matches.store', $dataset['id']), ['reset_confirmations' => true, 'expected_run_id' => $runId, 'expected_confirmation_count' => 1, 'acknowledgement' => ['action' => 'rerun_matching', 'workspace_id' => 'acceptance:'.$dataset['owner_id'], 'dataset_id' => $dataset['id'], 'run_id' => $runId, 'source_revision' => $dataset['source_revision'], 'review_state_revision' => $state['review_state_revision']]]);
        $rerun->assertOk()->assertJsonPath('matching.summary.matched', 2)->assertJsonPath('matching.summary.needs_review', 3)->assertJsonPath('matching.summary.unmatched', 1);
        $this->getJson(route('acceptance.matches.index', $dataset['id']))->assertOk()->assertJsonPath('results.total', 6);
    }

    public function test_rejects_unowned_expired_and_unavailable_runs(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $dataset = $this->dataset($owner->id);

        $this->actingAs($other)->withSession(['acceptance.dataset' => $dataset])->postJson(route('acceptance.matches.store', $dataset['id']))->assertNotFound();
        $this->actingAs($owner)->withSession(['acceptance.dataset' => $dataset])->getJson(route('acceptance.matches.index', $dataset['id']))->assertConflict();
        $dataset['expires_at'] = now()->subMinute()->toIso8601String();
        $this->withSession(['acceptance.dataset' => $dataset])->postJson(route('acceptance.matches.store', $dataset['id']))->assertGone();
    }

    public function test_v1_runs_require_controlled_rerun_without_mutating_confirmation_history(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $dataset = $this->dataset($user->id);
        $matching = app(AcceptanceMatchingService::class);
        $run = $matching->match($dataset);
        $review = $matching->results($dataset, 1, '5J002', 'needs_review')['data'][0];
        $candidate = $matching->candidates($dataset, $review['result_id'], 1)['data'][0];
        $matching->confirm($dataset, $review['result_id'], $run['run_id'], $candidate['etl_record_id'], 1, $user->id, 'Preserve V1 audit evidence');

        $database = new PDO('sqlite:'.Storage::disk('local')->path($dataset['storage_path']));
        $database->exec("UPDATE matching_runs SET rule_version='acceptance-matching-v1'; UPDATE matching_results SET rule_version='acceptance-matching-v1'; UPDATE manual_confirmations SET rule_version='acceptance-matching-v1'");
        $confirmationCount = (int) $database->query('SELECT COUNT(*) FROM manual_confirmations')->fetchColumn();
        $auditCount = (int) $database->query('SELECT COUNT(*) FROM matching_audit_events')->fetchColumn();

        $this->actingAs($user)->withSession(['acceptance.dataset' => $dataset]);
        $workspace = $this->getJson(route('acceptance.workspace.show'));
        $workspace->assertOk()
            ->assertJsonPath('workspace.matching.rule_version', 'acceptance-matching-v1')
            ->assertJsonPath('workspace.matching.policy_compatible', false)
            ->assertJsonPath('workspace.matching.requires_rerun', true)
            ->assertJsonPath('workspace.matching.has_manual_confirmations', true)
            ->assertJsonPath('workspace.matching.manual_confirmation_count', 1);

        $policyMessage = 'This matching run uses an earlier policy. Rerun matching before viewing, confirming, or exporting results.';
        $this->getJson(route('acceptance.matches.index', $dataset['id']))
            ->assertConflict()
            ->assertJsonPath('error', $policyMessage);
        $this->getJson(route('acceptance.export.xlsx', $dataset['id']))
            ->assertGone()
            ->assertJsonPath('error', $policyMessage);
        $this->postJson(route('acceptance.matches.store', $dataset['id']))->assertUnprocessable();

        $this->assertSame($confirmationCount, (int) $database->query('SELECT COUNT(*) FROM manual_confirmations')->fetchColumn());
        $this->assertSame($auditCount, (int) $database->query('SELECT COUNT(*) FROM matching_audit_events')->fetchColumn());
    }

    /** @return array<string, mixed> */
    private function dataset(int $ownerId): array
    {
        $id = '55555555-5555-4555-8555-555555555555';
        $path = "acceptance-datasets/{$ownerId}/{$id}.sqlite";
        Storage::disk('local')->makeDirectory("acceptance-datasets/{$ownerId}");
        $database = new PDO('sqlite:'.Storage::disk('local')->path($path));
        $database->exec('CREATE TABLE records (record_id TEXT PRIMARY KEY, role TEXT NOT NULL, row_number INTEGER NOT NULL, source_json TEXT NOT NULL, original_json TEXT NOT NULL, normalized_json TEXT NOT NULL, validation_json TEXT NOT NULL, cell_metadata_json TEXT NOT NULL, normalized_flight TEXT, normalized_aircraft TEXT, normalized_date TEXT, flight_log_number TEXT, status TEXT NOT NULL, is_duplicate INTEGER NOT NULL DEFAULT 0, duplicate_group TEXT); CREATE INDEX records_keys ON records(role,normalized_flight,normalized_date,normalized_aircraft);');
        $this->insert($database, 'aim-1', 'aim', 2, '2026-12-10', 'RP-C1001', '5J001');
        $this->insert($database, 'aim-2', 'aim', 3, '2026-12-10', 'RP-C1002', '5J002');
        $this->insert($database, 'aim-3', 'aim', 4, '2026-12-10', 'RP-C1003', '5J003');
        $this->insert($database, 'aim-4a', 'aim', 5, '2026-12-10', 'RP-C1004', '5J004');
        $this->insert($database, 'aim-4b', 'aim', 6, '2026-12-10', 'RP-C1004', '5J004');
        $this->insert($database, 'aim-5', 'aim', 7, '2026-12-10', 'RP-C1005', '5J005');
        $this->insert($database, 'etl-1', 'etl', 2, '2026-12-10', 'RP-C1001', '5J001', '0000001', [['code' => 'missing_user_sign', 'field' => 'user_sign', 'severity' => 'warning', 'message' => 'User Sign is blank.']]);
        $this->insert($database, 'etl-2', 'etl', 3, '2026-12-11', 'RP-C1002', '5J002', '0000002');
        $this->insert($database, 'etl-2b', 'etl', 6, '2036-12-11', 'RP-C1002', '5J002', '0000022');
        $this->insert($database, 'etl-4', 'etl', 4, '2026-12-10', 'RP-C1004', '5J004', '0000004');
        $this->insert($database, 'etl-5', 'etl', 5, '2026-12-10', 'RP-C1005', '5J005', '', [['code' => 'missing_flight_log_number', 'field' => 'flight_log_number', 'severity' => 'warning', 'message' => 'FlightLogNo is blank.']]);
        $database = null;

        return ['id' => $id, 'owner_id' => $ownerId, 'storage_path' => $path, 'source_revision' => str_repeat('a', 64), 'created_at' => now()->toIso8601String(), 'expires_at' => now()->addHour()->toIso8601String(), 'summaries' => []];
    }

    /** @param array<int, array<string, string>> $issues */
    private function insert(PDO $database, string $id, string $role, int $row, string $date, string $aircraft, string $flight, string $flightLog = '', array $issues = []): void
    {
        $dateField = $role === 'aim' ? 'departure_date' : 'acceptance_date';
        $original = [$dateField => $date, 'aircraft' => $aircraft, 'flight_number' => $flight];
        if ($role === 'etl') {
            $missingUserSign = collect($issues)->contains(fn (array $issue): bool => $issue['code'] === 'missing_user_sign');
            $original += ['user_sign' => $missingUserSign ? '' : 'SYNTHETIC USER', 'flight_log_number' => $flightLog];
        }
        $normalized = [$dateField => $date, 'aircraft' => $aircraft, 'flight_number' => $flight];
        $status = $issues === [] ? 'valid' : 'warning';
        $source = ['role' => $role, 'workbook_id' => 'synthetic', 'workbook_name' => 'synthetic.xlsx', 'worksheet_id' => $role, 'worksheet_name' => strtoupper($role), 'row_number' => $row, 'header_row' => 1, 'columns' => []];
        $statement = $database->prepare('INSERT INTO records VALUES(:id,:role,:row,:source,:original,:normalized,:validation,:metadata,:flight,:aircraft,:date,:flight_log,:status,0,NULL)');
        $statement->execute([':id' => $id, ':role' => $role, ':row' => $row, ':source' => json_encode($source), ':original' => json_encode($original), ':normalized' => json_encode($normalized), ':validation' => json_encode(['status' => $status, 'issues' => $issues]), ':metadata' => '{}', ':flight' => $flight, ':aircraft' => $aircraft, ':date' => $date, ':flight_log' => $flightLog, ':status' => $status]);
    }
}
