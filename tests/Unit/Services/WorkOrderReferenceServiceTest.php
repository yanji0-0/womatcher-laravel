<?php

namespace Tests\Unit\Services;

use App\Services\WorkOrderReferenceService;
use PHPUnit\Framework\TestCase;

class WorkOrderReferenceServiceTest extends TestCase
{
    public function test_indexes_synthetic_references_and_reports_duplicates_and_collisions_without_values(): void
    {
        $service = new WorkOrderReferenceService($this->fixturePath());

        $this->assertSame('AMBIGUOUS', $service->closingStationStatus('TST'));
        $this->assertSame('RECOGNIZED', $service->userSignStatus('TST'));
        $this->assertSame('RECOGNIZED', $service->closingStationStatus('z z z'));
        $this->assertSame('RECOGNIZED', $service->userSignStatus(' syn+00007 '));
        $this->assertSame('UNKNOWN', $service->userSignStatus('SYN+7'));
        $this->assertSame('MISSING', $service->userSignStatus(''));
        $this->assertTrue($service->userSignsMatch('QX CREW', ' qx crew '));
        $this->assertFalse($service->userSignsMatch('QX CREW', 'QXCREW'));
        $this->assertFalse($service->userSignsMatch('ADMIN2', 'ADMIN02'));

        $diagnostics = $service->diagnostics();
        $serializedDiagnostics = json_encode($diagnostics, JSON_THROW_ON_ERROR);

        $this->assertSame('AVAILABLE', $diagnostics['status']);
        $this->assertSame(1, $diagnostics['closingStations']['duplicateCount']);
        $this->assertSame(1, $diagnostics['closingStations']['normalizationCollisionCount']);
        $this->assertStringNotContainsString('SYN+00007', $serializedDiagnostics);
        $this->assertStringNotContainsString($this->fixturePath(), $serializedDiagnostics);
    }

    public function test_preserves_user_sign_punctuation_spaces_and_leading_zeroes(): void
    {
        $service = new WorkOrderReferenceService($this->fixturePath());

        $this->assertSame('SYN+00007', $service->normalizeUserSign(' syn+00007 '));
        $this->assertSame('UNIT_TEST', $service->normalizeUserSign('unit_test'));
        $this->assertSame('OPS.01', $service->normalizeUserSign('ops.01'));
        $this->assertSame('QX CREW', $service->normalizeUserSign("QX\u{200B} CREW"));
        $this->assertFalse($service->userSignsMatch('OPS.01', 'OPS01'));
    }

    public function test_unavailable_and_invalid_sources_degrade_safely(): void
    {
        $cases = [
            'missing' => [$this->temporaryFilePath(), 'file_missing'],
            'malformed' => [$this->temporaryJsonPath('{'), 'malformed_json'],
            'invalid structure' => [$this->temporaryJsonPath('[]'), 'invalid_structure'],
            'empty dataset' => [$this->temporaryJsonPath('{"closing_stations":[],"user_signs":[]}'), 'empty_dataset'],
            'invalid entries' => [$this->temporaryJsonPath('{"closing_stations":["TST",4],"user_signs":["SYN+00007"]}'), 'invalid_entries'],
        ];

        foreach ($cases as $name => [$path, $expectedReason]) {
            try {
                $service = new WorkOrderReferenceService($path);
                $diagnostics = $service->diagnostics();

                $this->assertSame('UNAVAILABLE', $diagnostics['closingStations']['status'], $name);
                $this->assertSame($expectedReason, $diagnostics['closingStations']['reason'], $name);
                $this->assertSame('UNAVAILABLE', $service->closingStationStatus('TST'), $name);
                $this->assertSame('MISSING', $service->closingStationStatus(''), $name);
            } finally {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }

    public function test_rejects_reference_files_inside_public_storage(): void
    {
        $path = dirname(__DIR__, 3).DIRECTORY_SEPARATOR.'public'.DIRECTORY_SEPARATOR.'womatcher-reference-test.json';
        $service = new WorkOrderReferenceService($path);

        $this->assertSame('public_path_not_allowed', $service->diagnostics()['closingStations']['reason']);
        $this->assertSame('UNAVAILABLE', $service->closingStationStatus('TST'));
    }

    public function test_loads_a_separate_user_sign_list_when_configured(): void
    {
        $stationsPath = $this->temporaryJsonPath('{"closing_stations":["ZZZ"]}');
        $signsPath = $this->temporaryJsonPath('["ALT+00009","QX CREW"]');

        try {
            $service = new WorkOrderReferenceService($stationsPath, $signsPath);
            $diagnostics = $service->diagnostics();

            $this->assertSame('AVAILABLE', $diagnostics['status']);
            $this->assertSame('RECOGNIZED', $service->closingStationStatus('ZZZ'));
            $this->assertSame('RECOGNIZED', $service->userSignStatus('ALT+00009'));
            $this->assertSame('AVAILABLE', $diagnostics['userSigns']['status']);
        } finally {
            unlink($stationsPath);
            unlink($signsPath);
        }
    }

    public function test_keeps_each_reference_list_independently_available(): void
    {
        $path = $this->temporaryJsonPath('{"closing_stations":["ZZZ"],"user_signs":[]}');

        try {
            $service = new WorkOrderReferenceService($path);
            $diagnostics = $service->diagnostics();

            $this->assertSame('PARTIAL', $diagnostics['status']);
            $this->assertSame('AVAILABLE', $diagnostics['closingStations']['status']);
            $this->assertSame('UNAVAILABLE', $diagnostics['userSigns']['status']);
            $this->assertSame('RECOGNIZED', $service->closingStationStatus('ZZZ'));
            $this->assertSame('UNAVAILABLE', $service->userSignStatus('SYN+00007'));
        } finally {
            unlink($path);
        }
    }

    private function fixturePath(): string
    {
        return dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'Fixtures'.DIRECTORY_SEPARATOR.'reference-data.json';
    }

    private function temporaryFilePath(): string
    {
        return sys_get_temp_dir().DIRECTORY_SEPARATOR.'wom-reference-missing-'.bin2hex(random_bytes(6)).'.json';
    }

    private function temporaryJsonPath(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'wom-reference-');
        if ($path === false) {
            throw new \RuntimeException('Unable to create a temporary reference fixture.');
        }

        file_put_contents($path, $contents);

        return $path;
    }
}
