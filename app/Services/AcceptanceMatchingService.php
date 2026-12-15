<?php

namespace App\Services;

use DateTimeImmutable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

class AcceptanceMatchingService
{
    public const RULE_VERSION = 'acceptance-matching-v1';

    public function __construct(private readonly AcceptanceDatasetLock $lifecycleLock) {}

    /** @param array<string, mixed> $dataset @return array<string, mixed> */
    public function match(array $dataset, bool $resetConfirmed = false, ?int $userId = null, ?string $expectedRunId = null, ?int $expectedConfirmationCount = null, array $acknowledgement = []): array
    {
        return $this->lifecycleLock->exclusive($dataset, fn (): array => $this->matchUnlocked($dataset, $resetConfirmed, $userId, $expectedRunId, $expectedConfirmationCount, $acknowledgement));
    }

    /** @param array<string, mixed> $dataset @return array<string, mixed> */
    private function matchUnlocked(array $dataset, bool $resetConfirmed, ?int $userId, ?string $expectedRunId, ?int $expectedConfirmationCount, array $acknowledgement): array
    {
        $database = $this->database($dataset);
        $this->ensureSchema($database);
        $current = $this->currentRun($database);
        $currentConfirmationCount = $current === null ? 0 : $this->confirmationCount($database, $current['run_id']);
        if ($currentConfirmationCount > 0) {
            $this->assertDestructiveAcknowledgement($dataset, $database, $current, 'rerun_matching', $acknowledgement);
        }
        $runId = (string) Str::uuid();
        $startedAt = microtime(true);
        $candidateCount = 0;

        try {
            $database->beginTransaction();
            $database->prepare('INSERT INTO matching_runs(run_id,status,rule_version,started_at) VALUES(:run_id,"processing",:rule_version,:started_at)')->execute([':run_id' => $runId, ':rule_version' => self::RULE_VERSION, ':started_at' => now()->toIso8601String()]);
            $aimRecords = $database->query("SELECT * FROM records WHERE role='aim' ORDER BY row_number,record_id");
            while ($aim = $aimRecords->fetch()) {
                $this->assertResources($startedAt);
                $this->insertResult($database, $this->classifyAim($database, $dataset['id'], $runId, $aim, $candidateCount));
            }
            $this->resolveAssignmentConflicts($database, $runId);
            $summary = $this->summaryForRun($database, $runId);
            $duration = (int) round((microtime(true) - $startedAt) * 1000);
            $database->prepare('UPDATE matching_runs SET status="complete",completed_at=:completed_at,duration_ms=:duration,candidate_count=:candidates,summary_json=:summary WHERE run_id=:run_id')->execute([':completed_at' => now()->toIso8601String(), ':duration' => $duration, ':candidates' => $candidateCount, ':summary' => json_encode($summary, JSON_THROW_ON_ERROR), ':run_id' => $runId]);
            $database->prepare('INSERT INTO matching_state(id,current_run_id) VALUES(1,:run_id) ON CONFLICT(id) DO UPDATE SET current_run_id=excluded.current_run_id')->execute([':run_id' => $runId]);
            if ($current !== null && $resetConfirmed && $currentConfirmationCount > 0) {
                $database->prepare('INSERT INTO matching_audit_events(event_id,event_type,dataset_id,run_id,user_id,created_at,evidence_json) VALUES(:id,"confirmations_reset",:dataset,:run,:user,:created,:evidence)')->execute([':id' => (string) Str::uuid(), ':dataset' => $dataset['id'], ':run' => $runId, ':user' => $userId, ':created' => now()->utc()->toIso8601String(), ':evidence' => json_encode(['previous_run_id' => $current['run_id']], JSON_THROW_ON_ERROR)]);
            }
            foreach (['matching_candidates', 'matching_results', 'matching_runs'] as $table) {
                $database->prepare("DELETE FROM {$table} WHERE run_id != :run_id")->execute([':run_id' => $runId]);
            }
            $database->commit();

            return ['run_id' => $runId, 'rule_version' => self::RULE_VERSION, 'summary' => $summary, 'candidate_count' => $candidateCount, 'duration_ms' => $duration, 'peak_memory_bytes' => memory_get_peak_usage(true)];
        } catch (Throwable $exception) {
            if ($database->inTransaction()) {
                $database->rollBack();
            }
            throw $exception;
        }
    }

    /** @param array<string, mixed> $dataset @return array<string, mixed>|null */
    public function summary(array $dataset): ?array
    {
        $database = $this->database($dataset);
        $this->ensureSchema($database);
        $run = $this->currentRun($database);

        return $run === null ? null : $this->runMetadata($run, $database);
    }

    /** @param array<string, mixed> $dataset @param array<string, mixed> $acknowledgement */
    public function destructiveAction(array $dataset, string $action, array $acknowledgement, callable $operation, ?string $targetRevision = null): mixed
    {
        return $this->lifecycleLock->exclusive($dataset, function () use ($dataset, $action, $acknowledgement, $operation, $targetRevision): mixed {
            $database = $this->database($dataset);
            $this->ensureSchema($database);
            $run = $this->currentRun($database);
            if ($run !== null && $this->confirmationCount($database, $run['run_id']) > 0) {
                $this->assertDestructiveAcknowledgement($dataset, $database, $run, $action, $acknowledgement, $targetRevision);
            }
            $database = null;

            return $operation();
        });
    }

    /** @param array<string, mixed> $dataset @param array<string, mixed> $run @param array<string, mixed> $acknowledgement */
    private function assertDestructiveAcknowledgement(array $dataset, PDO $database, array $run, string $action, array $acknowledgement, ?string $targetRevision = null): void
    {
        $valid = ($acknowledgement['action'] ?? null) === $action
            && ($acknowledgement['workspace_id'] ?? null) === 'acceptance:'.(string) $dataset['owner_id']
            && ($acknowledgement['dataset_id'] ?? null) === $dataset['id']
            && ($acknowledgement['run_id'] ?? null) === $run['run_id']
            && ($acknowledgement['source_revision'] ?? null) === ($dataset['source_revision'] ?? null)
            && hash_equals($this->reviewStateRevision($database, $run['run_id']), (string) ($acknowledgement['review_state_revision'] ?? ''))
            && ($targetRevision === null || hash_equals($targetRevision, (string) ($acknowledgement['target_revision'] ?? '')));
        if (! $valid) {
            throw new RuntimeException('The reviewed dataset changed. Refresh and acknowledge the current state before continuing.');
        }
    }

    /** @param array<string, mixed> $dataset @return array<string, mixed> */
    public function results(array $dataset, int $page, string $search, string $classification): array
    {
        $database = $this->database($dataset);
        $this->ensureSchema($database);
        $run = $this->requireCurrentRun($database);
        $where = ['run_id=:run_id'];
        $parameters = [':run_id' => $run['run_id']];
        if ($classification !== 'all') {
            $where[] = "COALESCE((SELECT 'matched' FROM manual_confirmations mc WHERE mc.run_id=matching_results.run_id AND mc.result_id=matching_results.result_id),classification)=:classification";
            $parameters[':classification'] = $classification;
        }
        if ($search !== '') {
            $where[] = '(aim_original_json LIKE :search OR aim_normalized_json LIKE :search OR selected_etl_original_json LIKE :search OR selected_etl_normalized_json LIKE :search)';
            $parameters[':search'] = '%'.$search.'%';
        }
        $clause = implode(' AND ', $where);
        $size = (int) config('acceptance.matching_preview_page_size');
        $count = $database->prepare("SELECT COUNT(*) FROM matching_results WHERE {$clause}");
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();
        $query = $database->prepare("SELECT * FROM matching_results WHERE {$clause} ORDER BY aim_row_number,result_id LIMIT :limit OFFSET :offset");
        foreach ($parameters as $key => $value) {
            $query->bindValue($key, $value);
        }
        $query->bindValue(':limit', $size, PDO::PARAM_INT);
        $query->bindValue(':offset', max(0, ($page - 1) * $size), PDO::PARAM_INT);
        $query->execute();

        return ['data' => array_map(fn (array $row): array => $this->decodeResult($row, false, $database), $query->fetchAll()), 'page' => $page, 'per_page' => $size, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $size)), 'run' => $this->runMetadata($run, $database)];
    }

    /** @param array<string, mixed> $dataset @return array<string, mixed>|null */
    public function result(array $dataset, string $resultId): ?array
    {
        $database = $this->database($dataset);
        $this->ensureSchema($database);
        $run = $this->requireCurrentRun($database);
        $query = $database->prepare('SELECT * FROM matching_results WHERE run_id=:run_id AND result_id=:result_id');
        $query->execute([':run_id' => $run['run_id'], ':result_id' => $resultId]);
        $result = $query->fetch();

        return is_array($result) ? $this->decodeResult($result, true, $database) : null;
    }

    /** @param array<string, mixed> $dataset @return array<string, mixed> */
    public function candidates(array $dataset, string $resultId, int $page): array
    {
        $database = $this->database($dataset);
        $this->ensureSchema($database);
        $run = $this->requireCurrentRun($database);
        $exists = $database->prepare('SELECT 1 FROM matching_results WHERE run_id=:run_id AND result_id=:result_id');
        $exists->execute([':run_id' => $run['run_id'], ':result_id' => $resultId]);
        if (! $exists->fetchColumn()) {
            throw new InvalidArgumentException('The matching result is unavailable.');
        }
        $size = (int) config('acceptance.matching_candidate_page_size');
        $count = $database->prepare('SELECT COUNT(*) FROM matching_candidates WHERE run_id=:run_id AND result_id=:result_id');
        $count->execute([':run_id' => $run['run_id'], ':result_id' => $resultId]);
        $total = (int) $count->fetchColumn();
        $query = $database->prepare('SELECT * FROM matching_candidates WHERE run_id=:run_id AND result_id=:result_id ORDER BY evidence_rank,etl_row_number,etl_record_id LIMIT :limit OFFSET :offset');
        $query->bindValue(':run_id', $run['run_id']);
        $query->bindValue(':result_id', $resultId);
        $query->bindValue(':limit', $size, PDO::PARAM_INT);
        $query->bindValue(':offset', max(0, ($page - 1) * $size), PDO::PARAM_INT);
        $query->execute();

        return ['data' => array_map(fn (array $row): array => $this->decodeCandidate($row, $database, $run['run_id']), $query->fetchAll()), 'page' => $page, 'per_page' => $size, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $size))];
    }

    /** @param array<string, mixed> $dataset @return array<string, mixed> */
    public function confirm(array $dataset, string $resultId, string $runId, string $etlRecordId, int $expectedRevision, int $userId, ?string $note): array
    {
        return $this->lifecycleLock->exclusive($dataset, fn (): array => $this->confirmUnlocked($dataset, $resultId, $runId, $etlRecordId, $expectedRevision, $userId, $note));
    }

    /** @param array<string, mixed> $dataset @return array<string, mixed> */
    private function confirmUnlocked(array $dataset, string $resultId, string $runId, string $etlRecordId, int $expectedRevision, int $userId, ?string $note): array
    {
        $database = $this->database($dataset);
        $this->ensureSchema($database);

        try {
            $database->exec('BEGIN IMMEDIATE');
            $run = $this->requireCurrentRun($database);
            if ($run['run_id'] !== $runId) {
                throw new RuntimeException('The matching run was superseded. Refresh results before confirming.');
            }
            $query = $database->prepare('SELECT * FROM matching_results WHERE run_id=:run AND result_id=:result');
            $query->execute([':run' => $runId, ':result' => $resultId]);
            $result = $query->fetch() ?: throw new InvalidArgumentException('The matching result is unavailable.');
            $existing = $this->confirmation($database, $runId, $resultId);
            if ($existing !== null) {
                if ($existing['etl_record_id'] !== $etlRecordId) {
                    throw new RuntimeException('This result was already confirmed with another ETL record.');
                }
                $database->exec('COMMIT');

                return ['result' => $this->decodeResult($result, true, $database), 'summary' => $this->summaryForRun($database, $runId), 'message' => 'This match was already confirmed.'];
            }
            if ($result['classification'] !== 'needs_review' || $expectedRevision !== 1) {
                throw new RuntimeException('The matching result changed. Refresh before confirming.');
            }
            $candidate = $database->prepare('SELECT mc.*,r.status etl_status,r.flight_log_number FROM matching_candidates mc JOIN records r ON r.record_id=mc.etl_record_id AND r.role="etl" WHERE mc.run_id=:run AND mc.result_id=:result AND mc.etl_record_id=:etl');
            $candidate->execute([':run' => $runId, ':result' => $resultId, ':etl' => $etlRecordId]);
            $selected = $candidate->fetch() ?: throw new InvalidArgumentException('The selected ETL record is not an eligible candidate.');
            $aimValidation = json_decode($result['aim_validation_json'], true, flags: JSON_THROW_ON_ERROR);
            if (($aimValidation['status'] ?? 'invalid') === 'invalid' || $selected['etl_status'] === 'invalid') {
                throw new InvalidArgumentException('The selected records have blocking validation errors.');
            }
            $aim = json_decode($result['aim_normalized_json'], true, flags: JSON_THROW_ON_ERROR);
            $etl = json_decode($selected['etl_normalized_json'], true, flags: JSON_THROW_ON_ERROR);
            if (($aim['flight_number'] ?? '') === '' || ($aim['flight_number'] ?? '') !== ($etl['flight_number'] ?? '') || abs((int) $selected['signed_date_difference']) > 1) {
                throw new InvalidArgumentException('The candidate does not satisfy exact-flight and one-day date eligibility.');
            }
            $assignmentConflict = $this->assignmentConflict($database, $runId, $etlRecordId, (string) $selected['flight_log_number']);
            if ($assignmentConflict !== null) {
                throw new RuntimeException($assignmentConflict['message']);
            }
            $createdAt = now()->utc()->toIso8601String();
            $evidence = ['signed_date_difference' => (int) $selected['signed_date_difference'], 'aircraft_comparison' => $selected['aircraft_comparison']];
            $database->prepare('INSERT INTO manual_confirmations(confirmation_id,dataset_id,run_id,result_id,aim_record_id,etl_record_id,flight_log_number,confirmed_by,confirmed_at,note,rule_version,contract_version,revision,evidence_json) VALUES(:id,:dataset,:run,:result,:aim,:etl,:log,:user,:created,:note,:rule,"acceptance-confirmation-v1",2,:evidence)')->execute([':id' => (string) Str::uuid(), ':dataset' => $dataset['id'], ':run' => $runId, ':result' => $resultId, ':aim' => $result['aim_record_id'], ':etl' => $etlRecordId, ':log' => trim((string) $selected['flight_log_number']) ?: null, ':user' => $userId, ':created' => $createdAt, ':note' => $note, ':rule' => self::RULE_VERSION, ':evidence' => json_encode($evidence, JSON_THROW_ON_ERROR)]);
            $database->prepare('INSERT INTO matching_audit_events(event_id,event_type,dataset_id,run_id,result_id,aim_record_id,etl_record_id,user_id,created_at,note,evidence_json) VALUES(:id,"manual_confirmation",:dataset,:run,:result,:aim,:etl,:user,:created,:note,:evidence)')->execute([':id' => (string) Str::uuid(), ':dataset' => $dataset['id'], ':run' => $runId, ':result' => $resultId, ':aim' => $result['aim_record_id'], ':etl' => $etlRecordId, ':user' => $userId, ':created' => $createdAt, ':note' => $note, ':evidence' => json_encode([...$evidence, 'previous_classification' => 'needs_review', 'new_classification' => 'matched', 'rule_version' => self::RULE_VERSION], JSON_THROW_ON_ERROR)]);
            $database->exec('COMMIT');

            return ['result' => $this->decodeResult($result, true, $database), 'summary' => $this->summaryForRun($database, $runId), 'message' => 'The eligible ETL candidate was confirmed.'];
        } catch (Throwable $exception) {
            try {
                $database->exec('ROLLBACK');
            } catch (Throwable) {
            }
            throw $exception;
        }
    }

    /** @param array<string, mixed> $dataset @return array<int, array<string, mixed>> */
    public function history(array $dataset, string $resultId): array
    {
        $database = $this->database($dataset);
        $this->ensureSchema($database);
        $run = $this->requireCurrentRun($database);
        $query = $database->prepare('SELECT event_id,event_type,result_id,aim_record_id,etl_record_id,user_id,created_at,note,evidence_json FROM matching_audit_events WHERE run_id=:run AND result_id=:result ORDER BY created_at,event_id');
        $query->execute([':run' => $run['run_id'], ':result' => $resultId]);

        return array_map(fn (array $event): array => [...$event, 'evidence' => json_decode($event['evidence_json'], true)], $query->fetchAll());
    }

    private function ensureSchema(PDO $database): void
    {
        $database->exec('CREATE TABLE IF NOT EXISTS matching_runs (run_id TEXT PRIMARY KEY,status TEXT NOT NULL,rule_version TEXT NOT NULL,started_at TEXT NOT NULL,completed_at TEXT,duration_ms INTEGER,candidate_count INTEGER NOT NULL DEFAULT 0,summary_json TEXT); CREATE TABLE IF NOT EXISTS matching_state (id INTEGER PRIMARY KEY CHECK(id=1),current_run_id TEXT); CREATE TABLE IF NOT EXISTS matching_results (result_id TEXT PRIMARY KEY,run_id TEXT NOT NULL,dataset_id TEXT NOT NULL,aim_record_id TEXT NOT NULL,aim_row_number INTEGER NOT NULL,aim_source_json TEXT NOT NULL,aim_original_json TEXT NOT NULL,aim_normalized_json TEXT NOT NULL,aim_validation_json TEXT NOT NULL,classification TEXT NOT NULL,reasons_json TEXT NOT NULL,explanation TEXT NOT NULL,eligible_candidate_count INTEGER NOT NULL,selected_etl_record_id TEXT,selected_etl_source_json TEXT,selected_etl_original_json TEXT,selected_etl_normalized_json TEXT,selected_etl_validation_json TEXT,signed_date_difference INTEGER,aircraft_comparison TEXT,duplicate_aim INTEGER NOT NULL DEFAULT 0,duplicate_etl INTEGER NOT NULL DEFAULT 0,duplicate_flight_log INTEGER NOT NULL DEFAULT 0,assignment_conflict INTEGER NOT NULL DEFAULT 0,rule_version TEXT NOT NULL,UNIQUE(run_id,aim_record_id)); CREATE TABLE IF NOT EXISTS matching_candidates (run_id TEXT NOT NULL,result_id TEXT NOT NULL,aim_record_id TEXT NOT NULL,etl_record_id TEXT NOT NULL,etl_row_number INTEGER NOT NULL,etl_source_json TEXT NOT NULL,etl_original_json TEXT NOT NULL,etl_normalized_json TEXT NOT NULL,etl_validation_json TEXT NOT NULL,signed_date_difference INTEGER NOT NULL,aircraft_comparison TEXT NOT NULL,is_duplicate_source INTEGER NOT NULL,is_duplicate_flight_log INTEGER NOT NULL,evidence_rank INTEGER NOT NULL,PRIMARY KEY(run_id,aim_record_id,etl_record_id)); CREATE INDEX IF NOT EXISTS matching_results_page ON matching_results(run_id,classification,aim_row_number); CREATE INDEX IF NOT EXISTS matching_results_assignment ON matching_results(run_id,selected_etl_record_id); CREATE INDEX IF NOT EXISTS matching_candidates_result ON matching_candidates(run_id,result_id,evidence_rank,etl_row_number);');
        $database->exec('CREATE TABLE IF NOT EXISTS manual_confirmations (confirmation_id TEXT PRIMARY KEY,dataset_id TEXT NOT NULL,run_id TEXT NOT NULL,result_id TEXT NOT NULL,aim_record_id TEXT NOT NULL,etl_record_id TEXT NOT NULL,flight_log_number TEXT,confirmed_by INTEGER NOT NULL,confirmed_at TEXT NOT NULL,note TEXT,rule_version TEXT NOT NULL,contract_version TEXT NOT NULL,revision INTEGER NOT NULL DEFAULT 2,evidence_json TEXT NOT NULL,UNIQUE(run_id,result_id),UNIQUE(run_id,etl_record_id)); CREATE UNIQUE INDEX IF NOT EXISTS manual_confirmation_log ON manual_confirmations(run_id,flight_log_number) WHERE flight_log_number IS NOT NULL AND flight_log_number != ""; CREATE INDEX IF NOT EXISTS manual_confirmation_result ON manual_confirmations(run_id,result_id); CREATE TABLE IF NOT EXISTS matching_audit_events (event_id TEXT PRIMARY KEY,event_type TEXT NOT NULL,dataset_id TEXT NOT NULL,run_id TEXT NOT NULL,result_id TEXT,aim_record_id TEXT,etl_record_id TEXT,user_id INTEGER,created_at TEXT NOT NULL,note TEXT,evidence_json TEXT NOT NULL); CREATE INDEX IF NOT EXISTS matching_audit_result ON matching_audit_events(run_id,result_id,created_at);');
    }

    /** @param array<string, mixed> $aim @return array<string, mixed> */
    private function classifyAim(PDO $database, string $datasetId, string $runId, array $aim, int &$candidateCount): array
    {
        $resultId = hash('sha256', "{$runId}|{$aim['record_id']}");
        $normalized = json_decode($aim['normalized_json'], true, flags: JSON_THROW_ON_ERROR);
        $validation = json_decode($aim['validation_json'], true, flags: JSON_THROW_ON_ERROR);
        $result = $this->baseResult($datasetId, $runId, $resultId, $aim);
        if ($validation['status'] === 'invalid' || empty($normalized['flight_number']) || empty($normalized['departure_date'])) {
            return $this->classify($result, 'unmatched', ['invalid_aim_record', 'insufficient_matching_information']);
        }

        $date = new DateTimeImmutable($normalized['departure_date']);
        $query = $database->prepare("SELECT * FROM records WHERE role='etl' AND status != 'invalid' AND normalized_flight=:flight AND normalized_date BETWEEN :from_date AND :to_date ORDER BY normalized_date,row_number,record_id");
        $query->execute([':flight' => $normalized['flight_number'], ':from_date' => $date->modify('-1 day')->format('Y-m-d'), ':to_date' => $date->modify('+1 day')->format('Y-m-d')]);
        $candidates = $query->fetchAll();
        if (count($candidates) > config('acceptance.max_matching_candidates_per_aim')) {
            throw new RuntimeException('A flight number produced too many eligible candidates for safe deterministic matching.');
        }

        $exactCandidates = [];
        foreach ($candidates as $candidate) {
            $candidateCount++;
            $evidence = $this->candidateEvidence($normalized, $candidate);
            $this->insertCandidate($database, $runId, $resultId, $aim['record_id'], $candidate, $evidence);
            if ($evidence['signed_date_difference'] === 0 && $evidence['aircraft_comparison'] === 'exact') {
                $exactCandidates[] = [$candidate, $evidence];
            }
        }
        $result['eligible_candidate_count'] = count($candidates);
        if ($candidates === []) {
            return $this->classifyNoCandidates($database, $result, $normalized['flight_number']);
        }

        $reasons = (bool) $aim['is_duplicate'] ? ['duplicate_aim_record'] : [];
        if (count($exactCandidates) > 1) {
            $reasons[] = 'multiple_exact_candidates';
        } elseif (count($exactCandidates) === 1) {
            [$selected, $evidence] = $exactCandidates[0];
            if ((bool) $selected['is_duplicate']) {
                $reasons[] = 'duplicate_etl_record';
            }
            if ($this->hasIssue($selected['validation_json'], 'duplicate_flight_log_number')) {
                $reasons[] = 'duplicate_flight_log_number';
            }
            if ($reasons === []) {
                return $this->classify($this->selectCandidate($result, $selected, $evidence), 'matched', ['exact_match']);
            }
        }
        if (count($candidates) > 1) {
            $reasons[] = 'multiple_eligible_candidates';
        }
        if ($exactCandidates === []) {
            $reasons = [...$reasons, ...$this->differenceReasons($candidates, $normalized)];
        }

        return $this->classify($result, 'needs_review', array_values(array_unique($reasons ?: ['multiple_eligible_candidates'])));
    }

    /** @param array<string, mixed> $result @return array<string, mixed> */
    private function classifyNoCandidates(PDO $database, array $result, string $flight): array
    {
        $all = $database->prepare("SELECT COUNT(*) FROM records WHERE role='etl' AND normalized_flight=:flight");
        $all->execute([':flight' => $flight]);
        $valid = $database->prepare("SELECT COUNT(*) FROM records WHERE role='etl' AND status != 'invalid' AND normalized_flight=:flight");
        $valid->execute([':flight' => $flight]);
        if ((int) $all->fetchColumn() === 0) {
            return $this->classify($result, 'unmatched', ['no_exact_flight_candidate']);
        }
        if ((int) $valid->fetchColumn() === 0) {
            return $this->classify($result, 'unmatched', ['no_valid_etl_candidate']);
        }

        return $this->classify($result, 'unmatched', ['date_outside_allowed_window']);
    }

    /** @param array<string, mixed> $aimNormalized @param array<string, mixed> $candidate @return array<string, mixed> */
    private function candidateEvidence(array $aimNormalized, array $candidate): array
    {
        $etl = json_decode($candidate['normalized_json'], true, flags: JSON_THROW_ON_ERROR);
        $signed = (int) (new DateTimeImmutable($aimNormalized['departure_date']))->diff(new DateTimeImmutable($etl['acceptance_date']))->format('%r%a');
        $aircraft = empty($aimNormalized['aircraft']) || empty($etl['aircraft']) ? 'missing' : ($aimNormalized['aircraft'] === $etl['aircraft'] ? 'exact' : 'different');
        $rank = match (true) {
            $signed === 0 && $aircraft === 'exact' => 1, $signed === 0 => 2, $aircraft === 'exact' => 3, default => 4
        };

        return ['signed_date_difference' => $signed, 'aircraft_comparison' => $aircraft, 'evidence_rank' => $rank];
    }

    /** @param array<int, array<string, mixed>> $candidates @param array<string, mixed> $aimNormalized @return array<int, string> */
    private function differenceReasons(array $candidates, array $aimNormalized): array
    {
        $reasons = [];
        foreach ($candidates as $candidate) {
            $evidence = $this->candidateEvidence($aimNormalized, $candidate);
            if (abs($evidence['signed_date_difference']) === 1) {
                $reasons[] = 'date_difference_one_day';
            }
            $reasons[] = match ($evidence['aircraft_comparison']) {
                'different' => 'aircraft_mismatch', 'missing' => 'missing_aircraft', default => null
            };
            if ((bool) $candidate['is_duplicate']) {
                $reasons[] = 'duplicate_etl_record';
            }
            if ($this->hasIssue($candidate['validation_json'], 'duplicate_flight_log_number')) {
                $reasons[] = 'duplicate_flight_log_number';
            }
        }

        return array_values(array_unique(array_filter($reasons)));
    }

    /** @param array<string, mixed> $aim @return array<string, mixed> */
    private function baseResult(string $datasetId, string $runId, string $resultId, array $aim): array
    {
        return ['result_id' => $resultId, 'run_id' => $runId, 'dataset_id' => $datasetId, 'aim_record_id' => $aim['record_id'], 'aim_row_number' => (int) $aim['row_number'], 'aim_source_json' => $aim['source_json'], 'aim_original_json' => $aim['original_json'], 'aim_normalized_json' => $aim['normalized_json'], 'aim_validation_json' => $aim['validation_json'], 'classification' => 'unmatched', 'reasons' => [], 'explanation' => '', 'eligible_candidate_count' => 0, 'selected_etl_record_id' => null, 'selected_etl_source_json' => null, 'selected_etl_original_json' => null, 'selected_etl_normalized_json' => null, 'selected_etl_validation_json' => null, 'signed_date_difference' => null, 'aircraft_comparison' => null, 'duplicate_aim' => (bool) $aim['is_duplicate'], 'duplicate_etl' => false, 'duplicate_flight_log' => false, 'assignment_conflict' => false, 'rule_version' => self::RULE_VERSION];
    }

    /** @param array<string, mixed> $result @param array<string, mixed> $candidate @param array<string, mixed> $evidence @return array<string, mixed> */
    private function selectCandidate(array $result, array $candidate, array $evidence): array
    {
        foreach (['source_json', 'original_json', 'normalized_json', 'validation_json'] as $field) {
            $result['selected_etl_'.$field] = $candidate[$field];
        }
        $result['selected_etl_record_id'] = $candidate['record_id'];
        $result['signed_date_difference'] = $evidence['signed_date_difference'];
        $result['aircraft_comparison'] = $evidence['aircraft_comparison'];
        $result['duplicate_etl'] = (bool) $candidate['is_duplicate'];
        $result['duplicate_flight_log'] = $this->hasIssue($candidate['validation_json'], 'duplicate_flight_log_number');

        return $result;
    }

    /** @param array<string, mixed> $result @param array<int, string> $reasons @return array<string, mixed> */
    private function classify(array $result, string $classification, array $reasons): array
    {
        $result['classification'] = $classification;
        $result['reasons'] = array_values(array_unique($reasons));
        $result['explanation'] = implode(' ', array_map($this->reasonMessage(...), $result['reasons']));

        return $result;
    }

    /** @param array<string, mixed> $candidate @param array<string, mixed> $evidence */
    private function insertCandidate(PDO $database, string $runId, string $resultId, string $aimRecordId, array $candidate, array $evidence): void
    {
        $statement = $database->prepare('INSERT INTO matching_candidates(run_id,result_id,aim_record_id,etl_record_id,etl_row_number,etl_source_json,etl_original_json,etl_normalized_json,etl_validation_json,signed_date_difference,aircraft_comparison,is_duplicate_source,is_duplicate_flight_log,evidence_rank) VALUES(:run_id,:result_id,:aim_id,:etl_id,:etl_row,:source,:original,:normalized,:validation,:date_difference,:aircraft,:duplicate_source,:duplicate_log,:rank)');
        $statement->execute([':run_id' => $runId, ':result_id' => $resultId, ':aim_id' => $aimRecordId, ':etl_id' => $candidate['record_id'], ':etl_row' => $candidate['row_number'], ':source' => $candidate['source_json'], ':original' => $candidate['original_json'], ':normalized' => $candidate['normalized_json'], ':validation' => $candidate['validation_json'], ':date_difference' => $evidence['signed_date_difference'], ':aircraft' => $evidence['aircraft_comparison'], ':duplicate_source' => $candidate['is_duplicate'], ':duplicate_log' => (int) $this->hasIssue($candidate['validation_json'], 'duplicate_flight_log_number'), ':rank' => $evidence['evidence_rank']]);
    }

    /** @param array<string, mixed> $result */
    private function insertResult(PDO $database, array $result): void
    {
        $statement = $database->prepare('INSERT INTO matching_results(result_id,run_id,dataset_id,aim_record_id,aim_row_number,aim_source_json,aim_original_json,aim_normalized_json,aim_validation_json,classification,reasons_json,explanation,eligible_candidate_count,selected_etl_record_id,selected_etl_source_json,selected_etl_original_json,selected_etl_normalized_json,selected_etl_validation_json,signed_date_difference,aircraft_comparison,duplicate_aim,duplicate_etl,duplicate_flight_log,assignment_conflict,rule_version) VALUES(:result_id,:run_id,:dataset_id,:aim_id,:aim_row,:aim_source,:aim_original,:aim_normalized,:aim_validation,:classification,:reasons,:explanation,:candidate_count,:etl_id,:etl_source,:etl_original,:etl_normalized,:etl_validation,:date_difference,:aircraft,:duplicate_aim,:duplicate_etl,:duplicate_log,:conflict,:rule_version)');
        $statement->execute([':result_id' => $result['result_id'], ':run_id' => $result['run_id'], ':dataset_id' => $result['dataset_id'], ':aim_id' => $result['aim_record_id'], ':aim_row' => $result['aim_row_number'], ':aim_source' => $result['aim_source_json'], ':aim_original' => $result['aim_original_json'], ':aim_normalized' => $result['aim_normalized_json'], ':aim_validation' => $result['aim_validation_json'], ':classification' => $result['classification'], ':reasons' => json_encode($result['reasons'], JSON_THROW_ON_ERROR), ':explanation' => $result['explanation'], ':candidate_count' => $result['eligible_candidate_count'], ':etl_id' => $result['selected_etl_record_id'], ':etl_source' => $result['selected_etl_source_json'], ':etl_original' => $result['selected_etl_original_json'], ':etl_normalized' => $result['selected_etl_normalized_json'], ':etl_validation' => $result['selected_etl_validation_json'], ':date_difference' => $result['signed_date_difference'], ':aircraft' => $result['aircraft_comparison'], ':duplicate_aim' => (int) $result['duplicate_aim'], ':duplicate_etl' => (int) $result['duplicate_etl'], ':duplicate_log' => (int) $result['duplicate_flight_log'], ':conflict' => (int) $result['assignment_conflict'], ':rule_version' => $result['rule_version']]);
    }

    private function resolveAssignmentConflicts(PDO $database, string $runId): void
    {
        $groups = $database->prepare("SELECT selected_etl_record_id FROM matching_results WHERE run_id=:run_id AND classification='matched' AND selected_etl_record_id IS NOT NULL GROUP BY selected_etl_record_id HAVING COUNT(*) > 1");
        $groups->execute([':run_id' => $runId]);
        foreach ($groups->fetchAll() as $group) {
            $select = $database->prepare('SELECT result_id,reasons_json FROM matching_results WHERE run_id=:run_id AND selected_etl_record_id=:etl_id');
            $select->execute([':run_id' => $runId, ':etl_id' => $group['selected_etl_record_id']]);
            foreach ($select->fetchAll() as $result) {
                $reasons = array_values(array_unique([...json_decode($result['reasons_json'], true, flags: JSON_THROW_ON_ERROR), 'etl_assignment_conflict']));
                $update = $database->prepare('UPDATE matching_results SET classification="needs_review",reasons_json=:reasons,explanation=:explanation,selected_etl_record_id=NULL,selected_etl_source_json=NULL,selected_etl_original_json=NULL,selected_etl_normalized_json=NULL,selected_etl_validation_json=NULL,signed_date_difference=NULL,aircraft_comparison=NULL,assignment_conflict=1 WHERE result_id=:result_id');
                $update->execute([':reasons' => json_encode($reasons, JSON_THROW_ON_ERROR), ':explanation' => implode(' ', array_map($this->reasonMessage(...), $reasons)), ':result_id' => $result['result_id']]);
            }
        }
    }

    /** @return array<string, int> */
    private function summaryForRun(PDO $database, string $runId): array
    {
        $query = $database->prepare('SELECT COUNT(*) total_aim,SUM(classification="matched") automatically_matched,SUM(classification="needs_review" AND EXISTS(SELECT 1 FROM manual_confirmations mc WHERE mc.run_id=matching_results.run_id AND mc.result_id=matching_results.result_id)) manually_confirmed,SUM(classification="needs_review" AND NOT EXISTS(SELECT 1 FROM manual_confirmations mc WHERE mc.run_id=matching_results.run_id AND mc.result_id=matching_results.result_id)) needs_review,SUM(classification="unmatched") unmatched FROM matching_results WHERE run_id=:run_id');
        $query->execute([':run_id' => $runId]);
        $summary = array_map('intval', $query->fetch());
        $summary['matched'] = $summary['automatically_matched'] + $summary['manually_confirmed'];
        $summary['total_etl'] = (int) $database->query("SELECT COUNT(*) FROM records WHERE role='etl'")->fetchColumn();

        return $summary;
    }

    /** @return array<string, mixed>|null */
    private function currentRun(PDO $database): ?array
    {
        $run = $database->query('SELECT matching_runs.* FROM matching_state JOIN matching_runs ON matching_runs.run_id=matching_state.current_run_id WHERE matching_state.id=1 AND matching_runs.status="complete"')->fetch();

        return is_array($run) ? $run : null;
    }

    /** @return array<string, mixed> */
    private function requireCurrentRun(PDO $database): array
    {
        return $this->currentRun($database) ?? throw new InvalidArgumentException('Run deterministic matching before viewing results.');
    }

    /** @param array<string, mixed> $run @return array<string, mixed> */
    private function runMetadata(array $run, ?PDO $database = null): array
    {
        $confirmationCount = $database === null ? 0 : $this->confirmationCount($database, $run['run_id']);

        return ['run_id' => $run['run_id'], 'status' => $run['status'], 'rule_version' => $run['rule_version'], 'completed_at' => $run['completed_at'], 'duration_ms' => (int) $run['duration_ms'], 'candidate_count' => (int) $run['candidate_count'], 'summary' => $database === null ? json_decode($run['summary_json'], true) : $this->summaryForRun($database, $run['run_id']), 'has_manual_confirmations' => $confirmationCount > 0, 'manual_confirmation_count' => $confirmationCount, 'review_state_revision' => $database === null ? null : $this->reviewStateRevision($database, $run['run_id'])];
    }

    private function reviewStateRevision(PDO $database, string $runId): string
    {
        $query = $database->prepare('SELECT confirmation_id,etl_record_id,confirmed_at FROM manual_confirmations WHERE run_id=:run ORDER BY confirmation_id');
        $query->execute([':run' => $runId]);

        return hash('sha256', $runId.'|'.json_encode($query->fetchAll(), JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function decodeResult(array $row, bool $includeValidation = false, ?PDO $database = null): array
    {
        $confirmation = $database === null ? null : $this->confirmation($database, $row['run_id'], $row['result_id']);
        $selected = $confirmation === null ? null : $this->candidate($database, $row['run_id'], $row['result_id'], $confirmation['etl_record_id']);
        $selectedId = $confirmation['etl_record_id'] ?? $row['selected_etl_record_id'];
        $result = ['result_id' => $row['result_id'], 'dataset_id' => $row['dataset_id'], 'run_id' => $row['run_id'], 'aim_record_id' => $row['aim_record_id'], 'aim' => ['source' => json_decode($row['aim_source_json'], true), 'original' => json_decode($row['aim_original_json'], true), 'normalized' => json_decode($row['aim_normalized_json'], true)], 'original_classification' => $row['classification'], 'classification' => $confirmation === null ? $row['classification'] : 'matched', 'match_method' => $confirmation === null ? ($row['classification'] === 'matched' ? 'automatic' : null) : 'manual', 'revision' => (int) ($confirmation['revision'] ?? 1), 'confirmation' => $confirmation === null ? null : ['confirmed_by' => (int) $confirmation['confirmed_by'], 'confirmed_at' => $confirmation['confirmed_at'], 'note' => $confirmation['note'], 'contract_version' => $confirmation['contract_version']], 'reasons' => json_decode($row['reasons_json'], true), 'explanation' => $row['explanation'], 'eligible_candidate_count' => (int) $row['eligible_candidate_count'], 'selected_etl_record_id' => $selectedId, 'selected_etl' => $selected === null ? ($row['selected_etl_record_id'] === null ? null : ['source' => json_decode($row['selected_etl_source_json'], true), 'original' => json_decode($row['selected_etl_original_json'], true), 'normalized' => json_decode($row['selected_etl_normalized_json'], true)]) : ['source' => json_decode($selected['etl_source_json'], true), 'original' => json_decode($selected['etl_original_json'], true), 'normalized' => json_decode($selected['etl_normalized_json'], true)], 'date_difference' => ($selected['signed_date_difference'] ?? $row['signed_date_difference']) === null ? null : ['signed_days' => (int) ($selected['signed_date_difference'] ?? $row['signed_date_difference']), 'absolute_days' => abs((int) ($selected['signed_date_difference'] ?? $row['signed_date_difference']))], 'aircraft_comparison' => $selected['aircraft_comparison'] ?? $row['aircraft_comparison'], 'duplicate' => ['aim' => (bool) $row['duplicate_aim'], 'etl' => (bool) $row['duplicate_etl'], 'flight_log_number' => (bool) $row['duplicate_flight_log']], 'assignment_conflict' => (bool) $row['assignment_conflict'], 'rule_version' => $row['rule_version']];
        if ($includeValidation) {
            $result['aim']['validation'] = json_decode($row['aim_validation_json'], true);
            if ($result['selected_etl'] !== null) {
                $result['selected_etl']['validation'] = json_decode($row['selected_etl_validation_json'], true);
            }
        }

        return $result;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function decodeCandidate(array $row, ?PDO $database = null, ?string $runId = null): array
    {
        $original = json_decode($row['etl_original_json'], true);
        $conflict = $database !== null && $runId !== null ? $this->assignmentConflict($database, $runId, $row['etl_record_id'], (string) ($original['flight_log_number'] ?? '')) : null;

        return ['etl_record_id' => $row['etl_record_id'], 'source' => json_decode($row['etl_source_json'], true), 'original' => $original, 'normalized' => json_decode($row['etl_normalized_json'], true), 'validation' => json_decode($row['etl_validation_json'], true), 'date_difference' => ['signed_days' => (int) $row['signed_date_difference'], 'absolute_days' => abs((int) $row['signed_date_difference'])], 'aircraft_comparison' => $row['aircraft_comparison'], 'duplicate' => ['source' => (bool) $row['is_duplicate_source'], 'flight_log_number' => (bool) $row['is_duplicate_flight_log']], 'eligible' => true, 'available' => $conflict === null, 'blocking_code' => $conflict['code'] ?? null, 'blocking_reason' => $conflict['message'] ?? null, 'evidence_rank' => (int) $row['evidence_rank']];
    }

    private function confirmationCount(PDO $database, string $runId): int
    {
        $query = $database->prepare('SELECT COUNT(*) FROM manual_confirmations WHERE run_id=:run');
        $query->execute([':run' => $runId]);

        return (int) $query->fetchColumn();
    }

    /** @return array<string, mixed>|null */
    private function confirmation(PDO $database, string $runId, string $resultId): ?array
    {
        $query = $database->prepare('SELECT * FROM manual_confirmations WHERE run_id=:run AND result_id=:result');
        $query->execute([':run' => $runId, ':result' => $resultId]);
        $row = $query->fetch();

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    private function candidate(PDO $database, string $runId, string $resultId, string $etlId): ?array
    {
        $query = $database->prepare('SELECT * FROM matching_candidates WHERE run_id=:run AND result_id=:result AND etl_record_id=:etl');
        $query->execute([':run' => $runId, ':result' => $resultId, ':etl' => $etlId]);
        $row = $query->fetch();

        return is_array($row) ? $row : null;
    }

    private function assignmentUnavailable(PDO $database, string $runId, string $etlId, string $flightLog): bool
    {
        return $this->assignmentConflict($database, $runId, $etlId, $flightLog) !== null;
    }

    /** @return array{code: string, message: string}|null */
    private function assignmentConflict(PDO $database, string $runId, string $etlId, string $flightLog): ?array
    {
        $physical = $database->prepare('SELECT EXISTS(SELECT 1 FROM matching_results WHERE run_id=:run AND classification="matched" AND selected_etl_record_id=:etl) OR EXISTS(SELECT 1 FROM manual_confirmations WHERE run_id=:run AND etl_record_id=:etl)');
        $physical->execute([':run' => $runId, ':etl' => $etlId]);
        if ((bool) $physical->fetchColumn()) {
            return ['code' => 'etl_record_already_assigned', 'message' => 'This ETL record has already been assigned to another AIM record.'];
        }

        $normalizedFlightLog = trim($flightLog);
        if ($normalizedFlightLog === '') {
            return null;
        }

        $duplicateFlightLog = $database->prepare('SELECT EXISTS(SELECT 1 FROM manual_confirmations WHERE run_id=:run AND flight_log_number=:log) OR EXISTS(SELECT 1 FROM matching_results mr JOIN records r ON r.record_id=mr.selected_etl_record_id AND r.role="etl" WHERE mr.run_id=:run AND mr.classification="matched" AND r.flight_log_number=:log)');
        $duplicateFlightLog->execute([':run' => $runId, ':log' => $normalizedFlightLog]);
        if ((bool) $duplicateFlightLog->fetchColumn()) {
            return ['code' => 'flight_log_number_already_assigned', 'message' => 'Another matched record already uses this nonblank FlightLogNo.'];
        }

        return null;
    }

    private function reasonMessage(string $reason): string
    {
        return match ($reason) {
            'exact_match' => 'A unique exact flight, date, and aircraft match was found.', 'date_difference_one_day' => 'An exact-flight candidate differs by one calendar day.', 'aircraft_mismatch' => 'An eligible candidate has a different aircraft.', 'missing_aircraft' => 'Aircraft is missing from one side of an eligible candidate.', 'multiple_exact_candidates' => 'Multiple exact candidates prevent automatic assignment.', 'multiple_eligible_candidates' => 'Multiple eligible candidates require review.', 'duplicate_aim_record' => 'The AIM source combination is duplicated.', 'duplicate_etl_record' => 'An ETL candidate source combination is duplicated.', 'duplicate_flight_log_number' => 'An ETL candidate has a duplicated FlightLogNo.', 'etl_assignment_conflict' => 'Another AIM record competes for the same ETL record.', 'no_exact_flight_candidate' => 'No ETL record has the exact normalized flight number.', 'date_outside_allowed_window' => 'Exact-flight ETL records are outside the one-day date window.', 'invalid_aim_record' => 'The AIM record has blocking validation errors.', 'no_valid_etl_candidate' => 'Exact-flight ETL records exist but none are valid matching candidates.', 'insufficient_matching_information' => 'Required matching information is unavailable.', default => 'The record requires deterministic review.'
        };
    }

    private function hasIssue(string $validationJson, string $code): bool
    {
        $validation = json_decode($validationJson, true, flags: JSON_THROW_ON_ERROR);

        return collect($validation['issues'])->contains(fn (array $issue): bool => $issue['code'] === $code);
    }

    /** @param array<string, mixed> $dataset */
    private function database(array $dataset): PDO
    {
        if (now()->greaterThanOrEqualTo($dataset['expires_at']) || ! Storage::disk('local')->exists($dataset['storage_path'])) {
            throw new InvalidArgumentException('This dataset has expired. Extract it again.');
        }
        $database = new PDO('sqlite:'.Storage::disk('local')->path($dataset['storage_path']), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $database->exec('PRAGMA busy_timeout=100;');

        return $database;
    }

    private function assertResources(float $startedAt): void
    {
        if (microtime(true) - $startedAt > config('acceptance.matching_time_budget_seconds')) {
            throw new RuntimeException('Matching exceeded the configured processing time budget.');
        }
        if (memory_get_usage(true) > config('acceptance.memory_safety_bytes')) {
            throw new RuntimeException('Matching approached the configured memory safety limit.');
        }
    }
}
