<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AcceptanceMatchingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AcceptanceManualConfirmationDecisionTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('eligibleDecisions')]
    public function test_allows_each_eligible_manual_confirmation_decision(string $name, array $aim, array $etl): void
    {
        Storage::fake('local');
        $user = User::factory()->create(['name' => 'Authoritative Reviewer']);
        $dataset = $this->dataset($name, [$aim], [$etl, [...$etl, 'user_sign' => $etl['user_sign'].' ALTERNATE', 'flight_log' => $etl['flight_log'].'-ALT']], $user->id);
        [$service, $run, $result, $candidate] = $this->reviewCandidate($dataset);

        $response = $this->actingAs($user)->withSession(['acceptance.dataset' => $dataset])->postJson(route('acceptance.matches.confirm', [$dataset['id'], $result['result_id']]), ['run_id' => $run['run_id'], 'etl_record_id' => $candidate['etl_record_id'], 'expected_revision' => 1, 'note' => 'B6 decision']);

        $response->assertOk()->assertJsonPath('result.original_classification', 'needs_review')->assertJsonPath('result.classification', 'matched')->assertJsonPath('result.match_method', 'manual')->assertJsonPath('result.selected_etl_record_id', $candidate['etl_record_id'])->assertJsonPath('result.aim.original.flight_number', $aim['flight'])->assertJsonPath('result.selected_etl.original.user_sign', $etl['user_sign'])->assertJsonPath('result.selected_etl.original.flight_log_number', $etl['flight_log'])->assertJsonPath('result.confirmation.reviewer_display_name', 'Authoritative Reviewer')->assertJsonPath('summary.manually_confirmed', 1);
        $this->assertNotEmpty($response->json('result.confirmation.confirmed_at'));
        $this->assertNotEmpty($response->json('result.reasons'));
        $this->assertCount(1, $service->history($dataset, $result['result_id']));
        $this->assertCounters($service->summary($dataset)['summary'], 1);
    }

    public static function eligibleDecisions(): array
    {
        $aim = ['flight' => '05J-101', 'date' => '2028-02-29', 'aircraft' => 'RP-C 1001'];

        return [
            'B6-01 exact flight plus one day' => ['plus-one', $aim, ['flight' => '05J-101', 'date' => '2028-03-01', 'aircraft' => 'RP-C 1001', 'user_sign' => 'USER +1', 'flight_log' => '0000101']],
            'B6-02 exact flight minus one day' => ['minus-one', $aim, ['flight' => '05J-101', 'date' => '2028-02-28', 'aircraft' => 'RP-C 1001', 'user_sign' => 'USER -1', 'flight_log' => '0000102']],
            'B6-06 duplicate source candidate' => ['duplicate-source', $aim + ['duplicate' => true], ['flight' => '05J-101', 'date' => '2028-02-29', 'aircraft' => 'RP-C 1001', 'user_sign' => 'DUPLICATE', 'flight_log' => '0000106', 'duplicate' => true]],
            'B6-07 missing user sign' => ['blank-user', $aim, ['flight' => '05J-101', 'date' => '2028-03-01', 'aircraft' => 'RP-C 1001', 'user_sign' => '', 'flight_log' => '0000107', 'warning' => 'missing_user_sign']],
            'B6-08 blank flight log' => ['blank-log', $aim, ['flight' => '05J-101', 'date' => '2028-03-01', 'aircraft' => 'RP-C 1001', 'user_sign' => 'BLANK LOG', 'flight_log' => '', 'warning' => 'missing_flight_log_number']],
        ];
    }

    public function test_b6_05_confirms_the_explicitly_selected_nonfirst_candidate(): void
    {
        Storage::fake('local');
        $dataset = $this->dataset('explicit-second', [['flight' => '5J500', 'date' => '2026-12-10', 'aircraft' => 'RP-C500']], [['flight' => '5J500', 'date' => '2026-12-10', 'aircraft' => 'RP-C500', 'user_sign' => 'FIRST', 'flight_log' => '0000500'], ['flight' => '5J500', 'date' => '2026-12-11', 'aircraft' => 'RP-C500', 'user_sign' => 'SECOND SELECTED', 'flight_log' => '0000501']]);
        [$service, $run, $result] = $this->reviewCandidate($dataset);
        $candidates = $service->candidates($dataset, $result['result_id'], 1)['data'];
        $confirmed = $service->confirm($dataset, $result['result_id'], $run['run_id'], $candidates[1]['etl_record_id'], 1, 1, null);
        $this->assertSame('SECOND SELECTED', $confirmed['result']['selected_etl']['original']['user_sign']);
        $this->assertSame('0000501', $confirmed['result']['selected_etl']['original']['flight_log_number']);
    }

    public function test_b6_09_allows_distinct_blank_flight_logs(): void
    {
        Storage::fake('local');
        $dataset = $this->dataset('blank-logs', [['flight' => '5J901', 'date' => '2026-12-10', 'aircraft' => 'A1'], ['flight' => '5J902', 'date' => '2026-12-10', 'aircraft' => 'A2']], [['flight' => '5J901', 'date' => '2026-12-11', 'aircraft' => 'A1', 'user_sign' => 'A', 'flight_log' => '', 'warning' => 'missing_flight_log_number'], ['flight' => '5J902', 'date' => '2026-12-11', 'aircraft' => 'A2', 'user_sign' => 'B', 'flight_log' => '', 'warning' => 'missing_flight_log_number']]);
        $service = app(AcceptanceMatchingService::class);
        $run = $service->match($dataset);
        foreach ($service->results($dataset, 1, '', 'needs_review')['data'] as $result) {
            $candidate = $service->candidates($dataset, $result['result_id'], 1)['data'][0];
            $service->confirm($dataset, $result['result_id'], $run['run_id'], $candidate['etl_record_id'], 1, 1, null);
        }
        $this->assertCounters($service->summary($dataset)['summary'], 0);
        $this->assertSame(2, $service->summary($dataset)['summary']['matched']);
    }

    #[DataProvider('calendarBoundaries')]
    public function test_preserves_calendar_date_boundaries(string $name, string $aimDate, string $etlDate, string $classification): void
    {
        Storage::fake('local');
        $dataset = $this->dataset($name, [['flight' => '5J700', 'date' => $aimDate, 'aircraft' => 'RP-C700']], [['flight' => '5J700', 'date' => $etlDate, 'aircraft' => 'RP-C700', 'user_sign' => 'DATE', 'flight_log' => '0000700']]);
        $service = app(AcceptanceMatchingService::class);
        $service->match($dataset);
        $result = $service->results($dataset, 1, '', 'all')['data'][0];
        $this->assertSame($classification, $result['classification']);
        $this->assertSame($aimDate, $result['aim']['original']['departure_date']);
    }

    public static function calendarBoundaries(): array
    {
        return [
            'month end plus one' => ['month-end', '2026-04-30', '2026-05-01', 'matched'], 'month start minus one' => ['month-start', '2026-05-01', '2026-04-30', 'matched'],
            'year end plus one' => ['year-end', '2026-12-31', '2027-01-01', 'matched'], 'year start minus one' => ['year-start', '2027-01-01', '2026-12-31', 'matched'],
            'leap February 28 to 29' => ['leap-28-29', '2028-02-28', '2028-02-29', 'matched'], 'leap February 29 to March 1' => ['leap-29-mar', '2028-02-29', '2028-03-01', 'matched'],
            'outside month boundary' => ['outside-month', '2026-04-30', '2026-05-02', 'matched'],
        ];
    }

    #[DataProvider('ineligibleMutations')]
    public function test_rejects_authoritatively_ineligible_candidate_mutations(string $name, string $mutation): void
    {
        Storage::fake('local');
        $dataset = $this->dataset($name, [['flight' => '5J800', 'date' => '2026-12-10', 'aircraft' => 'RP-C800']], [['flight' => '5J800', 'date' => '2026-12-11', 'aircraft' => 'RP-C800', 'user_sign' => 'SAFE', 'flight_log' => '0000800'], ['flight' => '5J800', 'date' => '2036-12-11', 'aircraft' => 'RP-C800', 'user_sign' => 'ALTERNATE', 'flight_log' => '0000801']]);
        [$service, $run, $result, $candidate] = $this->reviewCandidate($dataset);
        $database = $this->database($dataset);
        $database->exec($mutation);
        try {
            $service->confirm($dataset, $result['result_id'], $run['run_id'], $candidate['etl_record_id'], 1, 1, null);
            $this->fail('The ineligible candidate was confirmed.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
        $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM manual_confirmations')->fetchColumn());
        $this->assertSame(0, (int) $database->query("SELECT COUNT(*) FROM matching_audit_events WHERE event_type='manual_confirmation'")->fetchColumn());
        $this->assertCounters($service->summary($dataset)['summary'], 0);
    }

    public static function ineligibleMutations(): array
    {
        return [
            'B6-16 different normalized flight' => ['different-flight', "UPDATE matching_candidates SET etl_normalized_json=json_set(etl_normalized_json,'$.flight_number','5J999')"],
            'B6-19 invalid AIM' => ['invalid-aim', "UPDATE matching_results SET aim_validation_json=json_set(aim_validation_json,'$.status','invalid')"], 'B6-20 invalid ETL' => ['invalid-etl', "UPDATE records SET status='invalid' WHERE role='etl'"],
            'B6-23 missing flight number' => ['missing-flight', "UPDATE matching_results SET aim_normalized_json=json_set(aim_normalized_json,'$.flight_number','')"],
            'B6-24 different aircraft' => ['different-aircraft', "UPDATE matching_candidates SET etl_normalized_json=json_set(etl_normalized_json,'$.aircraft','RP-C999')"],
        ];
    }

    public function test_b6_21_rejects_candidate_outside_persisted_relationship(): void
    {
        Storage::fake('local');
        $dataset = $this->dataset('outside-relationship', null, [['flight' => '5J600', 'date' => '2026-12-11', 'aircraft' => 'RP-C600', 'user_sign' => 'A', 'flight_log' => '0000600'], ['flight' => '5J600', 'date' => '2036-12-11', 'aircraft' => 'RP-C600', 'user_sign' => 'A2', 'flight_log' => '0000601'], ['flight' => '5J999', 'date' => '2026-12-11', 'aircraft' => 'RP-C600', 'user_sign' => 'B', 'flight_log' => '0000999']]);
        [$service, $run, $result] = $this->reviewCandidate($dataset);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('not an eligible candidate');
        $service->confirm($dataset, $result['result_id'], $run['run_id'], 'outside-relationship-etl-4', 1, 1, null);
    }

    public function test_b6_22_rejects_candidate_identifier_from_another_dataset(): void
    {
        Storage::fake('local');
        $dataset = $this->dataset('first-dataset');
        $otherDataset = $this->dataset('other-dataset', null, [['flight' => '5J600', 'date' => '2026-12-11', 'aircraft' => 'RP-C600', 'user_sign' => 'A', 'flight_log' => '0000600'], ['flight' => '5J600', 'date' => '2026-12-11', 'aircraft' => 'RP-C600', 'user_sign' => 'B', 'flight_log' => '0000601']]);
        [$otherService, , $otherResult] = $this->reviewCandidate($otherDataset);
        $otherCandidate = $otherService->candidates($otherDataset, $otherResult['result_id'], 1)['data'][1];
        [$service, $run, $result] = $this->reviewCandidate($dataset);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('not an eligible candidate');
        $service->confirm($dataset, $result['result_id'], $run['run_id'], $otherCandidate['etl_record_id'], 1, 1, null);
    }

    #[DataProvider('automaticAssignmentConflicts')]
    public function test_rejects_assignments_reserved_by_automatic_matches(string $expectedMessage, bool $samePhysicalRecord): void
    {
        Storage::fake('local');
        $dataset = $this->dataset('automatic-conflict-'.(int) $samePhysicalRecord, [['flight' => '5J100', 'date' => '2026-12-10', 'aircraft' => 'A1'], ['flight' => '5J200', 'date' => '2026-12-10', 'aircraft' => 'A2']], [['flight' => '5J100', 'date' => '2026-12-10', 'aircraft' => 'A1', 'user_sign' => 'AUTO', 'flight_log' => '0001000'], ['flight' => '5J200', 'date' => '2026-12-11', 'aircraft' => 'A2', 'user_sign' => 'REVIEW', 'flight_log' => '0001000'], ['flight' => '5J200', 'date' => '2036-12-11', 'aircraft' => 'A2', 'user_sign' => 'REVIEW ALT', 'flight_log' => '0002001']]);
        [$service, $run, $result, $candidate] = $this->reviewCandidate($dataset);
        $database = $this->database($dataset);
        if ($samePhysicalRecord) {
            $automaticId = (string) $database->query("SELECT selected_etl_record_id FROM matching_results WHERE classification='matched'")->fetchColumn();
            $mutation = $database->prepare("UPDATE matching_candidates SET etl_record_id=:automatic,etl_normalized_json=json_set(etl_normalized_json,'$.flight_number','5J200','$.aircraft','A2') WHERE etl_record_id=:candidate");
            $mutation->execute([':automatic' => $automaticId, ':candidate' => $candidate['etl_record_id']]);
            $candidate['etl_record_id'] = $automaticId;
        }
        $before = $service->summary($dataset)['summary'];
        try {
            $service->confirm($dataset, $result['result_id'], $run['run_id'], $candidate['etl_record_id'], 1, 1, null);
            $this->fail('The automatic assignment conflict was accepted.');
        } catch (\RuntimeException $exception) {
            $this->assertSame($expectedMessage, $exception->getMessage());
        }
        $this->assertSame($before, $service->summary($dataset)['summary']);
        $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM manual_confirmations')->fetchColumn());
    }

    public static function automaticAssignmentConflicts(): array
    {
        return [
            'B6-10 physical ETL automatically assigned' => ['This ETL record has already been assigned to another AIM record.', true],
            'B6-12 nonblank FlightLogNo automatically assigned' => ['Another matched record already uses this nonblank FlightLogNo.', false],
        ];
    }

    public function test_lifecycle_revision_and_result_classification_rejections(): void
    {
        Storage::fake('local');
        $service = app(AcceptanceMatchingService::class);
        $dataset = $this->dataset('lifecycle-decisions', [['flight' => '5J100', 'date' => '2026-12-10', 'aircraft' => 'A1'], ['flight' => '5J200', 'date' => '2026-12-10', 'aircraft' => 'A2'], ['flight' => '5J300', 'date' => '2026-12-10', 'aircraft' => 'A3']], [['flight' => '5J100', 'date' => '2026-12-11', 'aircraft' => 'A1', 'user_sign' => 'REVIEW', 'flight_log' => '0001000'], ['flight' => '5J100', 'date' => '2036-12-11', 'aircraft' => 'A1', 'user_sign' => 'REVIEW ALT', 'flight_log' => '0001001'], ['flight' => '5J200', 'date' => '2026-12-10', 'aircraft' => 'A2', 'user_sign' => 'AUTO', 'flight_log' => '0002000']]);
        $run = $service->match($dataset);
        $all = $service->results($dataset, 1, '', 'all')['data'];
        $review = collect($all)->firstWhere('classification', 'needs_review');
        $candidate = $service->candidates($dataset, $review['result_id'], 1)['data'][0];

        foreach ([[2, $review['result_id'], $candidate['etl_record_id'], 'changed'], [1, collect($all)->firstWhere('classification', 'matched')['result_id'], 'etl-2', 'changed'], [1, collect($all)->firstWhere('classification', 'unmatched')['result_id'], 'etl-2', 'changed']] as [$revision, $resultId, $etlId, $message]) {
            try {
                $service->confirm($dataset, $resultId, $run['run_id'], $etlId, $revision, 1, null);
                $this->fail('The invalid result state was accepted.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString($message, $exception->getMessage());
            }
        }

        $newRun = $service->match($dataset);
        try {
            $service->confirm($dataset, $review['result_id'], $run['run_id'], $candidate['etl_record_id'], 1, 1, null);
            $this->fail('The superseded run was accepted.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('superseded', $exception->getMessage());
        }
        $this->assertNotSame($run['run_id'], $newRun['run_id']);
    }

    public function test_identical_retry_is_idempotent_and_conflicting_retry_is_rejected(): void
    {
        Storage::fake('local');
        $dataset = $this->dataset('retry-decisions', null, [['flight' => '5J600', 'date' => '2026-12-11', 'aircraft' => 'RP-C600', 'user_sign' => 'FIRST', 'flight_log' => '0000600'], ['flight' => '5J600', 'date' => '2026-12-11', 'aircraft' => 'RP-C600', 'user_sign' => 'SECOND', 'flight_log' => '0000601']]);
        [$service, $run, $result] = $this->reviewCandidate($dataset);
        $candidates = $service->candidates($dataset, $result['result_id'], 1)['data'];
        $service->confirm($dataset, $result['result_id'], $run['run_id'], $candidates[0]['etl_record_id'], 1, 1, null);
        $retry = $service->confirm($dataset, $result['result_id'], $run['run_id'], $candidates[0]['etl_record_id'], 1, 1, null);
        $this->assertSame('This match was already confirmed.', $retry['message']);
        try {
            $service->confirm($dataset, $result['result_id'], $run['run_id'], $candidates[1]['etl_record_id'], 1, 1, null);
            $this->fail('The conflicting retry was accepted.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('already confirmed', $exception->getMessage());
        }
        $database = $this->database($dataset);
        $this->assertSame(1, (int) $database->query('SELECT COUNT(*) FROM manual_confirmations')->fetchColumn());
        $this->assertSame(1, (int) $database->query("SELECT COUNT(*) FROM matching_audit_events WHERE event_type='manual_confirmation'")->fetchColumn());
        $this->assertCounters($service->summary($dataset)['summary'], 1);
    }

    public function test_b6_27_and_b6_28_reject_expired_and_deleted_datasets_without_recreation(): void
    {
        Storage::fake('local');
        $service = app(AcceptanceMatchingService::class);
        $expired = $this->dataset('expired-decision');
        $expired['expires_at'] = now()->subMinute()->toIso8601String();
        try {
            $service->confirm($expired, 'result', 'run', 'etl', 1, 1, null);
            $this->fail('The expired dataset was accepted.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('expired', $exception->getMessage());
        }
        $deleted = $this->dataset('deleted-decision');
        Storage::disk('local')->delete($deleted['storage_path']);
        try {
            $service->confirm($deleted, 'result', 'run', 'etl', 1, 1, null);
            $this->fail('The deleted dataset was recreated.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('expired', $exception->getMessage());
        }
        Storage::disk('local')->assertMissing($deleted['storage_path']);
    }

    public function test_b6_29_to_b6_31_enforce_confirmation_authentication_owner_and_active_user(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $inactive = User::factory()->create(['is_active' => false]);
        $dataset = $this->dataset('authorization-decisions', null, null, $owner->id);
        [$service, $run, $result, $candidate] = $this->reviewCandidate($dataset);
        $uri = route('acceptance.matches.confirm', [$dataset['id'], $result['result_id']]);
        $payload = ['run_id' => $run['run_id'], 'etl_record_id' => $candidate['etl_record_id'], 'expected_revision' => 1];

        $this->postJson($uri, $payload)->assertUnauthorized();
        $this->actingAs($other)->withSession(['acceptance.dataset' => $dataset])->postJson($uri, $payload)->assertNotFound();
        $this->actingAs($inactive)->withSession(['acceptance.dataset' => [...$dataset, 'owner_id' => $inactive->id]])->postJson($uri, $payload)->assertRedirect(route('login'))->assertSessionHasErrors('email');
        $this->assertSame(0, (int) $this->database($dataset)->query('SELECT COUNT(*) FROM manual_confirmations')->fetchColumn());
    }

    public function test_b6_39_rejects_invalid_or_oversized_reviewer_notes(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $dataset = $this->dataset('reviewer-note', null, null, $user->id);
        [$service, $run, $result, $candidate] = $this->reviewCandidate($dataset);
        $uri = route('acceptance.matches.confirm', [$dataset['id'], $result['result_id']]);
        $base = ['run_id' => $run['run_id'], 'etl_record_id' => $candidate['etl_record_id'], 'expected_revision' => 1];

        $this->actingAs($user)->withSession(['acceptance.dataset' => $dataset])->postJson($uri, [...$base, 'note' => str_repeat('x', 501)])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->postJson($uri, [...$base, 'note' => ['not a string']])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->assertSame(0, (int) $this->database($dataset)->query('SELECT COUNT(*) FROM manual_confirmations')->fetchColumn());
    }

    public function test_b6_40_client_identity_and_timestamp_cannot_override_server_authority(): void
    {
        Storage::fake('local');
        $user = User::factory()->create(['name' => 'Server Reviewer']);
        $dataset = $this->dataset('server-authority', null, null, $user->id);
        [$service, $run, $result, $candidate] = $this->reviewCandidate($dataset);
        $response = $this->actingAs($user)->withSession(['acceptance.dataset' => $dataset])->postJson(route('acceptance.matches.confirm', [$dataset['id'], $result['result_id']]), ['run_id' => $run['run_id'], 'etl_record_id' => $candidate['etl_record_id'], 'expected_revision' => 1, 'confirmed_by' => 999999, 'confirmed_at' => '2000-01-01T00:00:00Z']);

        $response->assertOk()->assertJsonPath('result.confirmation.confirmed_by', $user->id)->assertJsonPath('result.confirmation.reviewer_display_name', 'Server Reviewer');
        $this->assertNotSame('2000-01-01T00:00:00Z', $response->json('result.confirmation.confirmed_at'));
        $event = $service->history($dataset, $result['result_id'])[0];
        $this->assertSame($user->id, $event['user_id']);
        $this->assertNotSame('2000-01-01T00:00:00Z', $event['created_at']);
    }

    #[DataProvider('rollbackTargets')]
    public function test_confirmation_transaction_rolls_back_when_confirmation_or_audit_insert_fails(string $table): void
    {
        Storage::fake('local');
        $dataset = $this->dataset($table);
        $service = app(AcceptanceMatchingService::class);
        $run = $service->match($dataset);
        $result = $service->results($dataset, 1, '', 'needs_review')['data'][0];
        $candidate = $service->candidates($dataset, $result['result_id'], 1)['data'][0];
        $database = $this->database($dataset);
        $database->exec("CREATE TRIGGER b6_failure BEFORE INSERT ON {$table} BEGIN SELECT RAISE(ABORT, 'controlled B6 failure'); END");

        try {
            $service->confirm($dataset, $result['result_id'], $run['run_id'], $candidate['etl_record_id'], 1, 1, null);
            $this->fail('The controlled failure did not occur.');
        } catch (PDOException $exception) {
            $this->assertStringContainsString('controlled B6 failure', $exception->getMessage());
        }

        $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM manual_confirmations')->fetchColumn());
        $this->assertSame(0, (int) $database->query("SELECT COUNT(*) FROM matching_audit_events WHERE event_type='manual_confirmation'")->fetchColumn());
        $database->exec('DROP TRIGGER b6_failure');
        $this->assertSame('matched', $service->confirm($dataset, $result['result_id'], $run['run_id'], $candidate['etl_record_id'], 1, 1, null)['result']['classification']);
    }

    public static function rollbackTargets(): array
    {
        return ['B6-37 confirmation insert failure' => ['manual_confirmations'], 'B6-38 audit insert failure' => ['matching_audit_events']];
    }

    private function dataset(string $name, ?array $aimRows = null, ?array $etlRows = null, int $ownerId = 1): array
    {
        $path = "acceptance-datasets/{$ownerId}/{$name}.sqlite";
        Storage::disk('local')->makeDirectory("acceptance-datasets/{$ownerId}");
        $database = new PDO('sqlite:'.Storage::disk('local')->path($path));
        $database->exec('CREATE TABLE records (record_id TEXT PRIMARY KEY, role TEXT NOT NULL, row_number INTEGER NOT NULL, source_json TEXT NOT NULL, original_json TEXT NOT NULL, normalized_json TEXT NOT NULL, validation_json TEXT NOT NULL, cell_metadata_json TEXT NOT NULL, normalized_flight TEXT, normalized_aircraft TEXT, normalized_date TEXT, flight_log_number TEXT, status TEXT NOT NULL, is_duplicate INTEGER NOT NULL DEFAULT 0, duplicate_group TEXT)');
        $aimRows ??= [['flight' => '5J600', 'date' => '2026-12-10', 'aircraft' => 'RP-C600']];
        $etlRows ??= [
            ['flight' => '5J600', 'date' => '2026-12-11', 'aircraft' => 'RP-C600', 'user_sign' => 'ROLLBACK A', 'flight_log' => '0000600'],
            ['flight' => '5J600', 'date' => '2036-12-11', 'aircraft' => 'RP-C600', 'user_sign' => 'ROLLBACK B', 'flight_log' => '0000601'],
        ];
        foreach ([['aim', $aimRows], ['etl', $etlRows]] as [$role, $rows]) {
            foreach ($rows as $index => $row) {
                $this->insertRecord($database, $name, $role, $index + 2, $row);
            }
        }

        return ['id' => hash('sha256', $name), 'owner_id' => $ownerId, 'storage_path' => $path, 'source_revision' => str_repeat('b', 64), 'expires_at' => now()->addHour()->toIso8601String()];
    }

    private function insertRecord(PDO $database, string $datasetName, string $role, int $rowNumber, array $row): void
    {
        $dateField = $role === 'aim' ? 'departure_date' : 'acceptance_date';
        $values = [$dateField => $row['date'], 'aircraft' => $row['aircraft'], 'flight_number' => $row['flight']];
        if ($role === 'etl') {
            $values += ['user_sign' => $row['user_sign'], 'flight_log_number' => $row['flight_log']];
        }
        $issues = isset($row['warning']) ? [['code' => $row['warning'], 'field' => 'metadata', 'severity' => 'warning', 'message' => 'Synthetic warning.']] : [];
        $status = ($row['invalid'] ?? false) ? 'invalid' : ($issues === [] ? 'valid' : 'warning');
        $statement = $database->prepare('INSERT INTO records VALUES(:id,:role,:row,:source,:original,:normalized,:validation,"{}",:flight,:aircraft,:date,:log,:status,:duplicate,:group)');
        $statement->execute([':id' => "{$datasetName}-{$role}-{$rowNumber}", ':role' => $role, ':row' => $rowNumber, ':source' => json_encode(['role' => $role, 'row_number' => $rowNumber]), ':original' => json_encode($values), ':normalized' => json_encode($values), ':validation' => json_encode(['status' => $status, 'issues' => $issues]), ':flight' => $row['flight'], ':aircraft' => $row['aircraft'], ':date' => $row['date'], ':log' => $role === 'etl' ? $row['flight_log'] : null, ':status' => $status, ':duplicate' => (int) ($row['duplicate'] ?? false), ':group' => ($row['duplicate'] ?? false) ? 'b6-duplicate' : null]);
    }

    private function database(array $dataset): PDO
    {
        return new PDO('sqlite:'.Storage::disk('local')->path($dataset['storage_path']), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    private function reviewCandidate(array $dataset): array
    {
        $service = app(AcceptanceMatchingService::class);
        $run = $service->match($dataset);
        $result = $service->results($dataset, 1, '', 'needs_review')['data'][0];
        $candidate = $service->candidates($dataset, $result['result_id'], 1)['data'][0];

        return [$service, $run, $result, $candidate];
    }

    private function assertCounters(array $summary, int $manual): void
    {
        $this->assertSame($summary['total_aim'], $summary['matched'] + $summary['needs_review'] + $summary['unmatched']);
        $this->assertSame($summary['matched'], $summary['automatically_matched'] + $summary['manually_confirmed']);
        $this->assertSame($manual, $summary['manually_confirmed']);
    }
}
