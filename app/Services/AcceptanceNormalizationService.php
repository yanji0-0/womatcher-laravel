<?php

namespace App\Services;

use DateTimeImmutable;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

class AcceptanceNormalizationService
{
    public function normalizeIdentifier(string $value): string
    {
        return mb_strtoupper(trim($value));
    }

    /** @return array{value: string|null, issue: string|null} */
    public function normalizeDate(mixed $raw, string $dataType, string $numberFormat, int $calendar): array
    {
        if ($raw === null || trim((string) $raw) === '') {
            return ['value' => null, 'issue' => 'missing_date'];
        }
        if (is_numeric($raw) && $dataType === 'n' && preg_match('/[dmy]/i', $numberFormat)) {
            $serial = (float) $raw;
            if ($serial <= 0) {
                return ['value' => null, 'issue' => 'invalid_date'];
            }
            try {
                return ['value' => ExcelDate::excelToDateTimeObject($serial, 'UTC', $calendar)->format('Y-m-d'), 'issue' => null];
            } catch (\Throwable) {
                return ['value' => null, 'issue' => 'invalid_date'];
            }
        }

        $text = trim((string) $raw);
        if (preg_match('/^\d{1,2}[\/.-]\d{1,2}[\/.-]\d{4}$/', $text)) {
            return ['value' => null, 'issue' => 'ambiguous_date'];
        }
        foreach (['!Y-m-d', '!Y-m-d\TH:i:sP', '!Y-m-d H:i:s', '!d M Y', '!d-M-Y', '!M d, Y'] as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $text);
            $errors = DateTimeImmutable::getLastErrors();
            if ($date !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return ['value' => $date->format('Y-m-d'), 'issue' => null];
            }
        }

        return ['value' => null, 'issue' => 'invalid_date'];
    }
}
