<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use PDO;
use RuntimeException;

class AcceptanceExportReadinessService
{
    public function __construct(private readonly AcceptanceDatasetLock $lifecycleLock) {}

    /** @param array<string, mixed> $dataset @return array<string, mixed> */
    public function page(array $dataset, int $page = 1, int $size = 25): array
    {
        return $this->lifecycleLock->exclusive($dataset, function () use ($dataset, $page, $size): array {
            $database = $this->database($dataset);

            return $this->read($database, $page, max(1, min(250, $size)));
        });
    }

    /** @param array<string, mixed> $dataset @return array<string, mixed> */
    public function snapshot(array $dataset): array
    {
        return $this->lifecycleLock->exclusive($dataset, function () use ($dataset): array {
            $database = $this->database($dataset);
            $maximumRows = (int) config('acceptance.max_extraction_rows_per_source');
            $snapshot = $this->read($database, 1, $maximumRows);
            if ($snapshot['total'] > $maximumRows || count($snapshot['data']) !== $snapshot['total']) {
                throw new RuntimeException('The export exceeds the configured safe row limit.');
            }

            return $snapshot;
        });
    }

    /** @return array<string, mixed> */
    private function read(PDO $database, int $page, int $size): array
    {
        $run = $database->query('SELECT matching_runs.run_id,matching_runs.rule_version FROM matching_state JOIN matching_runs ON matching_runs.run_id=matching_state.current_run_id WHERE matching_state.id=1 AND matching_runs.status="complete"')->fetch();
        if (! is_array($run)) {
            throw new RuntimeException('A completed current matching run is required.');
        }
        if ($run['rule_version'] !== AcceptanceMatchingService::RULE_VERSION) {
            throw new InvalidArgumentException(AcceptanceMatchingService::POLICY_RERUN_MESSAGE);
        }
        $runId = $run['run_id'];

        $assignmentSql = <<<'SQL'
            SELECT mr.result_id,mr.aim_record_id,mr.selected_etl_record_id etl_record_id,mr.aim_original_json, mr.selected_etl_original_json etl_original_json
            FROM matching_results mr
            WHERE mr.run_id=:run AND mr.classification='matched' AND mr.selected_etl_record_id IS NOT NULL
            UNION ALL
            SELECT mr.result_id,mr.aim_record_id,mc.etl_record_id,mr.aim_original_json,c.etl_original_json
            FROM manual_confirmations mc
            JOIN matching_results mr ON mr.run_id=mc.run_id AND mr.result_id=mc.result_id
            JOIN matching_candidates c ON c.run_id=mc.run_id AND c.result_id=mc.result_id AND c.etl_record_id=mc.etl_record_id
            WHERE mc.run_id=:run
            SQL;
        $assignments = $database->prepare("SELECT * FROM ({$assignmentSql}) ORDER BY aim_record_id LIMIT :limit OFFSET :offset");
        $assignments->bindValue(':run', $runId);
        $assignments->bindValue(':limit', $size, PDO::PARAM_INT);
        $assignments->bindValue(':offset', max(0, ($page - 1) * $size), PDO::PARAM_INT);
        $assignments->execute();

        $integrity = $database->prepare("SELECT COUNT(*) assignment_count,COUNT(DISTINCT aim_record_id) aim_count,COUNT(DISTINCT etl_record_id) etl_count FROM ({$assignmentSql})");
        $integrity->execute([':run' => $runId]);
        $counts = array_map('intval', $integrity->fetch());
        $effectiveMatched = $database->prepare('SELECT COALESCE(SUM(classification="matched"),0) + (SELECT COUNT(*) FROM manual_confirmations WHERE run_id=:run) FROM matching_results WHERE run_id=:run');
        $effectiveMatched->execute([':run' => $runId]);
        $matched = (int) $effectiveMatched->fetchColumn();
        $logs = $database->prepare("SELECT json_extract(etl_original_json,'$.flight_log_number') log_number,COUNT(*) total FROM ({$assignmentSql}) WHERE TRIM(COALESCE(json_extract(etl_original_json,'$.flight_log_number'),'')) != '' GROUP BY log_number HAVING COUNT(*) > 1");
        $logs->execute([':run' => $runId]);
        if ($counts['assignment_count'] !== $matched || $counts['assignment_count'] !== $counts['aim_count'] || $counts['assignment_count'] !== $counts['etl_count'] || $logs->fetchColumn() !== false) {
            throw new RuntimeException('The effective assignment state is inconsistent and is not export ready.');
        }

        $rows = array_map(function (array $assignment): array {
            $aim = json_decode($assignment['aim_original_json'], true, flags: JSON_THROW_ON_ERROR);
            $etl = json_decode($assignment['etl_original_json'], true, flags: JSON_THROW_ON_ERROR);

            return ['departure_date' => (string) ($aim['departure_date'] ?? ''), 'aircraft' => (string) ($aim['aircraft'] ?? ''), 'flight' => (string) ($aim['flight_number'] ?? ''), 'user_sign' => (string) ($etl['user_sign'] ?? ''), 'flight_log_number' => (string) ($etl['flight_log_number'] ?? '')];
        }, $assignments->fetchAll());

        return ['run_id' => $runId, 'data' => $rows, 'page' => $page, 'per_page' => $size, 'total' => $counts['assignment_count'], 'effective_matched' => $matched];
    }

    /** @param array<string, mixed> $dataset */
    private function database(array $dataset): PDO
    {
        if (now()->greaterThanOrEqualTo($dataset['expires_at']) || ! Storage::disk('local')->exists($dataset['storage_path'])) {
            throw new InvalidArgumentException('This dataset has expired. Extract it again.');
        }

        return new PDO('sqlite:'.Storage::disk('local')->path($dataset['storage_path']), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    }
}
