<?php

namespace App\Services;

class AcceptanceMappingService
{
    /** @return array<string, array{label: string, required: bool}> */
    public function fields(string $role): array
    {
        return $role === 'aim'
            ? [
                'departure_date' => ['label' => 'Dep. Date', 'required' => false],
                'aircraft' => ['label' => 'A/C', 'required' => true],
                'flight_number' => ['label' => 'Flight', 'required' => true],
            ]
            : [
                'acceptance_date' => ['label' => 'Acceptance Date', 'required' => false],
                'aircraft' => ['label' => 'Aircraft', 'required' => true],
                'flight_number' => ['label' => 'Flight Number', 'required' => true],
                'user_sign' => ['label' => 'User Sign', 'required' => true],
                'flight_log_number' => ['label' => 'FlightLogNo', 'required' => true],
            ];
    }

    public function normalizeHeader(string $header): string
    {
        $normalized = mb_strtolower(trim($header));
        $normalized = preg_replace('/[._\-\/]+/u', ' ', $normalized) ?? $normalized;

        return preg_replace('/\s+/u', ' ', $normalized) ?? $normalized;
    }

    /**
     * @param  array<int, array{reference: string, header: string}>  $columns
     * @return array{mappings: array<string, string|null>, ambiguous: array<string, array<int, string>>}
     */
    public function suggest(string $role, array $columns): array
    {
        $mappings = [];
        $ambiguous = [];

        foreach ($this->fields($role) as $field => $definition) {
            $aliases = array_map($this->normalizeHeader(...), config("acceptance.aliases.{$role}.{$field}", []));
            $matches = array_values(array_map(
                fn (array $column): string => $column['reference'],
                array_filter($columns, fn (array $column): bool => in_array($this->normalizeHeader($column['header']), $aliases, true)),
            ));
            $mappings[$field] = count($matches) === 1 ? $matches[0] : null;
            if (count($matches) > 1) {
                $ambiguous[$field] = $matches;
            }
        }

        return ['mappings' => $mappings, 'ambiguous' => $ambiguous];
    }

    /** @param array<string, string> $mappings @param array<int, string> $availableColumns @return array<string, array<int, string>> */
    public function validate(string $role, array $mappings, array $availableColumns): array
    {
        $errors = [];
        foreach ($this->fields($role) as $field => $definition) {
            if (! isset($mappings[$field]) || $mappings[$field] === '') {
                if ($definition['required']) {
                    $errors["{$role}.columns.{$field}"][] = 'Select a source column for this required field.';
                }
            } elseif (! in_array($mappings[$field], $availableColumns, true)) {
                $errors["{$role}.columns.{$field}"][] = 'The selected source column is not available for the current worksheet and header row.';
            }
        }

        $assigned = array_filter(array_values($mappings));
        if (count($assigned) !== count(array_unique($assigned))) {
            $errors["{$role}.columns"][] = 'A source column cannot be assigned to more than one required field.';
        }

        return $errors;
    }
}
