<?php

namespace App\Services;

use JsonException;

class WorkOrderReferenceService
{
    private bool $loaded = false;

    private float $loadMilliseconds = 0.0;

    /** @var array<string, string> */
    private array $stationStatuses = [];

    /** @var array<string, string> */
    private array $userSignStatuses = [];

    /** @var array<string, mixed> */
    private array $diagnostics = [];

    private string $referenceDataPath;

    private ?string $userSignsPath;

    public function __construct(?string $referenceDataPath = null, ?string $userSignsPath = null)
    {
        $this->referenceDataPath = $referenceDataPath
            ?: $this->configuredPath('womatcher.reference_data_path', 'WOM_REFERENCE_DATA_PATH')
            ?: dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'private'.DIRECTORY_SEPARATOR.'reference'.DIRECTORY_SEPARATOR.'womatcher_reference_data.json';
        $this->userSignsPath = $userSignsPath
            ?: $this->configuredPath('womatcher.user_signs_path', 'WOM_USER_SIGNS_PATH');
    }

    public function closingStationStatus(?string $value, bool $ambiguous = false): string
    {
        if ($ambiguous) {
            return 'AMBIGUOUS';
        }
        if ($value === null || trim($value) === '') {
            return 'MISSING';
        }

        $this->load();
        if (($this->diagnostics['closingStations']['status'] ?? 'UNAVAILABLE') !== 'AVAILABLE') {
            return 'UNAVAILABLE';
        }

        $normalized = $this->normalizeClosingStation($value);

        return $normalized === '' ? 'MISSING' : ($this->stationStatuses[$normalized] ?? 'UNKNOWN');
    }

    public function userSignStatus(?string $value, bool $ambiguous = false): string
    {
        if ($ambiguous) {
            return 'AMBIGUOUS';
        }
        if ($value === null || trim($value) === '') {
            return 'MISSING';
        }

        $this->load();
        if (($this->diagnostics['userSigns']['status'] ?? 'UNAVAILABLE') !== 'AVAILABLE') {
            return 'UNAVAILABLE';
        }

        $normalized = $this->normalizeUserSign($value);

        return $normalized === '' ? 'MISSING' : ($this->userSignStatuses[$normalized] ?? 'UNKNOWN');
    }

    public function normalizeClosingStation(string $value): string
    {
        $value = $this->unicodeNormalize($value);
        $value = preg_replace('/\p{Cf}/u', '', $value) ?? $value;
        $value = preg_replace('/[\s\p{Z}]+/u', '', $value) ?? $value;

        return mb_strtoupper($value, 'UTF-8');
    }

    public function normalizeUserSign(string $value): string
    {
        $value = $this->unicodeNormalize(str_replace("\xC2\xA0", ' ', $value));
        $value = preg_replace('/\p{Cf}/u', '', $value) ?? $value;

        return mb_strtoupper(trim($value), 'UTF-8');
    }

    public function closingStationsMatch(?string $left, ?string $right): bool
    {
        $left = $left === null ? '' : $this->normalizeClosingStation($left);
        $right = $right === null ? '' : $this->normalizeClosingStation($right);

        return $left !== '' && $right !== '' && $left === $right;
    }

    public function userSignsMatch(?string $left, ?string $right): bool
    {
        $left = $left === null ? '' : $this->normalizeUserSign($left);
        $right = $right === null ? '' : $this->normalizeUserSign($right);

        return $left !== '' && $right !== '' && $left === $right;
    }

    /** @return array<string, mixed> */
    public function diagnostics(): array
    {
        $this->load();

        return $this->diagnostics + [
            'loadMilliseconds' => round($this->loadMilliseconds, 3),
        ];
    }

    public function loadMilliseconds(): float
    {
        $this->load();

        return round($this->loadMilliseconds, 3);
    }

    private function load(): void
    {
        if ($this->loaded) {
            return;
        }

        $started = hrtime(true);
        $mainFile = $this->readJsonFile($this->referenceDataPath);
        $mainData = $mainFile['data'];
        $mainIsObject = is_array($mainData) && ! array_is_list($mainData);
        $stationEntries = $mainIsObject ? ($mainData['closing_stations'] ?? null) : null;
        $stationSourceReason = $mainFile['reason'];
        if ($stationSourceReason === null && (! $mainIsObject || ! array_key_exists('closing_stations', $mainData))) {
            $stationSourceReason = $mainIsObject ? 'missing_closing_stations' : 'invalid_structure';
        }
        $stationResult = $this->indexReferences($stationEntries, 'station', $stationSourceReason);
        $this->stationStatuses = $stationResult['lookup'];

        if ($this->userSignsPath !== null) {
            $userSignsFile = $this->readJsonFile($this->userSignsPath);
            $userSignData = $userSignsFile['data'];
            $userSignsReason = $userSignsFile['reason'];
            if (is_array($userSignData) && ! array_is_list($userSignData)) {
                $hasUserSigns = array_key_exists('user_signs', $userSignData);
                $userSignData = $userSignData['user_signs'] ?? null;
                if ($userSignsReason === null && ! $hasUserSigns) {
                    $userSignsReason = 'missing_user_signs';
                }
            }
        } else {
            $userSignData = $mainIsObject ? ($mainData['user_signs'] ?? null) : null;
            $userSignsReason = $mainFile['reason'];
            if ($userSignsReason === null && (! $mainIsObject || ! array_key_exists('user_signs', $mainData))) {
                $userSignsReason = $mainIsObject ? 'missing_user_signs' : 'invalid_structure';
            }
        }
        $userSignResult = $this->indexReferences($userSignData, 'user sign', $userSignsReason);
        $this->userSignStatuses = $userSignResult['lookup'];

        $stationsAvailable = $stationResult['diagnostics']['status'] === 'AVAILABLE';
        $signsAvailable = $userSignResult['diagnostics']['status'] === 'AVAILABLE';
        $this->diagnostics = [
            'status' => $stationsAvailable && $signsAvailable
                ? 'AVAILABLE'
                : ($stationsAvailable || $signsAvailable ? 'PARTIAL' : 'UNAVAILABLE'),
            'closingStations' => $stationResult['diagnostics'],
            'userSigns' => $userSignResult['diagnostics'],
        ];
        $this->loadMilliseconds = (hrtime(true) - $started) / 1e6;
        $this->loaded = true;
    }

    /**
     * @return array{lookup: array<string, string>, diagnostics: array<string, mixed>}
     */
    private function indexReferences(mixed $entries, string $kind, ?string $sourceReason): array
    {
        if ($sourceReason !== null) {
            return $this->unavailableIndex($sourceReason);
        }
        if (! is_array($entries) || ! array_is_list($entries)) {
            return $this->unavailableIndex('invalid_structure');
        }
        if ($entries === []) {
            return $this->unavailableIndex('empty_dataset');
        }

        $validEntries = [];
        foreach ($entries as $entry) {
            if (! is_string($entry) || trim($entry) === '') {
                return $this->unavailableIndex('invalid_entries', count($entries));
            }
            $validEntries[] = $entry;
        }

        $exactCounts = array_count_values($validEntries);
        $normalizedGroups = [];
        foreach (array_keys($exactCounts) as $entry) {
            $normalized = $kind === 'station'
                ? $this->normalizeClosingStation($entry)
                : $this->normalizeUserSign($entry);
            if ($normalized === '') {
                return $this->unavailableIndex('invalid_entries', count($entries));
            }
            $normalizedGroups[$normalized][$entry] = true;
        }

        $lookup = [];
        foreach ($normalizedGroups as $normalized => $distinctEntries) {
            $lookup[$normalized] = count($distinctEntries) > 1 ? 'AMBIGUOUS' : 'RECOGNIZED';
        }
        $collisionCount = count(array_filter(
            $normalizedGroups,
            static fn (array $group): bool => count($group) > 1
        ));

        return [
            'lookup' => $lookup,
            'diagnostics' => [
                'status' => 'AVAILABLE',
                'count' => count($entries),
                'uniqueCount' => count($exactCounts),
                'duplicateCount' => array_sum(array_map(static fn (int $count): int => $count - 1, $exactCounts)),
                'normalizationCollisionCount' => $collisionCount,
                'reason' => null,
            ],
        ];
    }

    /** @return array{lookup: array<string, string>, diagnostics: array<string, mixed>} */
    private function unavailableIndex(string $reason, ?int $count = null): array
    {
        return [
            'lookup' => [],
            'diagnostics' => [
                'status' => 'UNAVAILABLE',
                'count' => $count,
                'uniqueCount' => null,
                'duplicateCount' => null,
                'normalizationCollisionCount' => null,
                'reason' => $reason,
            ],
        ];
    }

    /** @return array{data: array<mixed>|null, reason: string|null} */
    private function readJsonFile(string $path): array
    {
        if ($this->isPublicPath($path)) {
            return ['data' => null, 'reason' => 'public_path_not_allowed'];
        }
        if (! is_file($path)) {
            return ['data' => null, 'reason' => 'file_missing'];
        }
        if (! is_readable($path)) {
            return ['data' => null, 'reason' => 'file_unreadable'];
        }
        $size = @filesize($path);
        if ($size === false) {
            return ['data' => null, 'reason' => 'file_unreadable'];
        }
        if ($size > 5 * 1024 * 1024) {
            return ['data' => null, 'reason' => 'file_too_large'];
        }

        $contents = @file_get_contents($path);
        if ($contents === false) {
            return ['data' => null, 'reason' => 'file_unreadable'];
        }
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents) ?? $contents;

        try {
            $decoded = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return ['data' => null, 'reason' => 'malformed_json'];
        }

        return is_array($decoded)
            ? ['data' => $decoded, 'reason' => null]
            : ['data' => null, 'reason' => 'invalid_structure'];
    }

    private function isPublicPath(string $path): bool
    {
        $publicRoot = realpath(dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'public');
        if ($publicRoot === false) {
            return false;
        }

        $resolvedPath = realpath($path);
        if ($resolvedPath === false) {
            $parentPath = realpath(dirname($path));
            $resolvedPath = $parentPath === false
                ? $path
                : $parentPath.DIRECTORY_SEPARATOR.basename($path);
        }
        $publicRoot = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $publicRoot), DIRECTORY_SEPARATOR);
        $resolvedPath = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $resolvedPath);
        if (DIRECTORY_SEPARATOR === '\\') {
            $publicRoot = mb_strtolower($publicRoot, 'UTF-8');
            $resolvedPath = mb_strtolower($resolvedPath, 'UTF-8');
        }

        return $resolvedPath === $publicRoot
            || str_starts_with($resolvedPath, $publicRoot.DIRECTORY_SEPARATOR);
    }

    private function unicodeNormalize(string $value): string
    {
        if (! class_exists(\Normalizer::class)) {
            return $value;
        }

        $normalized = \Normalizer::normalize($value, \Normalizer::FORM_KC);

        return is_string($normalized) ? $normalized : $value;
    }

    private function configuredPath(string $configKey, string $environmentKey): ?string
    {
        if (function_exists('app') && app()->bound('config')) {
            $configured = config($configKey);
            if (is_string($configured) && trim($configured) !== '') {
                return $configured;
            }
        }
        $environmentPath = getenv($environmentKey);

        return $environmentPath !== false && trim($environmentPath) !== ''
            ? $environmentPath
            : null;
    }
}
