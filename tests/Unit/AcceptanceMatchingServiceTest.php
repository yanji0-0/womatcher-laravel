<?php

namespace Tests\Unit;

use App\Services\AcceptanceMatchingService;
use Illuminate\Support\Facades\Storage;
use PDO;
use Tests\TestCase;

class AcceptanceMatchingServiceTest extends TestCase
{
    public function test_uses_flight_number_and_aircraft_without_date_restrictions(): void
    {
        Storage::fake('local');
        $dataset = $this->dataset();

        $result = app(AcceptanceMatchingService::class)->match($dataset);

        $this->assertSame(6, $result['summary']['total_aim']);
        $this->assertSame(4, $result['summary']['matched']);
        $this->assertSame(0, $result['summary']['needs_review']);
        $this->assertSame(2, $result['summary']['unmatched']);
        $results = app(AcceptanceMatchingService::class)->results($dataset, 1, '', 'all')['data'];
        $byFlight = collect($results)->keyBy(fn (array $row): string => $row['aim']['normalized']['flight_number']);
        $this->assertSame('matched', $byFlight['5J101']['classification']);
        $this->assertSame('matched', $byFlight['5J102']['classification']);
        $this->assertSame(['invalid_aim_record', 'insufficient_matching_information'], $byFlight['5J103']['reasons']);
        $this->assertSame('matched', $byFlight['5J104']['classification']);
        $this->assertSame(['no_exact_composite_candidate'], $byFlight['5J105']['reasons']);
        $this->assertSame('matched', $byFlight['5J106']['classification']);
    }

    /** @return array<string, mixed> */
    private function dataset(): array
    {
        $path = 'acceptance-datasets/1/matrix.sqlite';
        Storage::disk('local')->makeDirectory('acceptance-datasets/1');
        $database = new PDO('sqlite:'.Storage::disk('local')->path($path));
        $database->exec('CREATE TABLE records (record_id TEXT PRIMARY KEY, role TEXT NOT NULL, row_number INTEGER NOT NULL, source_json TEXT NOT NULL, original_json TEXT NOT NULL, normalized_json TEXT NOT NULL, validation_json TEXT NOT NULL, cell_metadata_json TEXT NOT NULL, normalized_flight TEXT, normalized_aircraft TEXT, normalized_date TEXT, flight_log_number TEXT, status TEXT NOT NULL, is_duplicate INTEGER NOT NULL DEFAULT 0, duplicate_group TEXT); CREATE INDEX records_keys ON records(role,normalized_flight,normalized_date,normalized_aircraft);');
        $this->insert($database, 'a1', 'aim', 2, '2026-12-31', 'RP-C101', '5J101');
        $this->insert($database, 'e1', 'etl', 2, '2027-01-01', 'RP-C101', '5J101');
        $this->insert($database, 'a2', 'aim', 3, '2028-02-29', 'RP-C102', '5J102');
        $this->insert($database, 'e2', 'etl', 3, '2028-02-29', 'RP-C102', '5J102');
        $this->insert($database, 'a3', 'aim', 4, '2026-06-01', null, '5J103', 'warning');
        $this->insert($database, 'e3', 'etl', 4, '2026-06-01', 'RP-C103', '5J103');
        $this->insert($database, 'a4', 'aim', 5, '2026-06-01', 'RP-C104', '5J104');
        $this->insert($database, 'e4', 'etl', 5, '2026-06-03', 'RP-C104', '5J104');
        $this->insert($database, 'a5', 'aim', 6, '2026-06-01', 'RP-C105', '5J105');
        $this->insert($database, 'e5', 'etl', 6, '2026-06-01', 'RP-C105', '5J999');
        $this->insert($database, 'a6', 'aim', 7, 'not-a-date', 'RP-C106', '5J106', 'warning');
        $this->insert($database, 'e6', 'etl', 7, '2026-06-01', 'RP-C106', '5J106');
        $database = null;

        return ['id' => 'matrix', 'owner_id' => 1, 'storage_path' => $path, 'expires_at' => now()->addHour()->toIso8601String()];
    }

    private function insert(PDO $database, string $id, string $role, int $row, string $date, ?string $aircraft, string $flight, string $status = 'valid'): void
    {
        $dateField = $role === 'aim' ? 'departure_date' : 'acceptance_date';
        $values = [$dateField => $date, 'aircraft' => $aircraft, 'flight_number' => $flight];
        if ($role === 'etl') {
            $values += ['user_sign' => 'SYNTHETIC', 'flight_log_number' => $id];
        }
        $issues = match ($status) {
            'warning' => [['code' => $aircraft === null ? 'missing_aircraft' : 'invalid_date', 'field' => $aircraft === null ? 'aircraft' : $dateField, 'severity' => 'warning', 'message' => 'Synthetic warning.']],
            'invalid' => [['code' => 'invalid_date', 'field' => $dateField, 'severity' => 'error', 'message' => 'The date is invalid.']],
            default => [],
        };
        $source = ['role' => $role, 'workbook_name' => 'synthetic.xlsx', 'worksheet_name' => strtoupper($role), 'row_number' => $row];
        $statement = $database->prepare('INSERT INTO records VALUES(:id,:role,:row,:source,:original,:normalized,:validation,"{}",:flight,:aircraft,:date,:flight_log,:status,0,NULL)');
        $statement->execute([':id' => $id, ':role' => $role, ':row' => $row, ':source' => json_encode($source), ':original' => json_encode($values), ':normalized' => json_encode($values), ':validation' => json_encode(['status' => $status, 'issues' => $issues]), ':flight' => $flight, ':aircraft' => $aircraft, ':date' => $date, ':flight_log' => $role === 'etl' ? $id : null, ':status' => $status]);
    }
}
