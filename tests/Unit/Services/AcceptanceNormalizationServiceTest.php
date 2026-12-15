<?php

namespace Tests\Unit\Services;

use App\Services\AcceptanceNormalizationService;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PHPUnit\Framework\TestCase;

class AcceptanceNormalizationServiceTest extends TestCase
{
    public function test_normalizes_identifiers_conservatively(): void
    {
        $service = new AcceptanceNormalizationService;
        $this->assertSame('5J0123-A', $service->normalizeIdentifier(' 5j0123-a '));
        $this->assertSame('RP-C0123', $service->normalizeIdentifier('rp-c0123'));
    }

    public function test_normalizes_unambiguous_dates_without_guessing_ambiguous_dates(): void
    {
        $service = new AcceptanceNormalizationService;
        $this->assertSame(['value' => '2026-12-10', 'issue' => null], $service->normalizeDate('2026-12-10', 's', 'General', Date::CALENDAR_WINDOWS_1900));
        $this->assertSame(['value' => null, 'issue' => 'ambiguous_date'], $service->normalizeDate('01/02/2026', 's', 'General', Date::CALENDAR_WINDOWS_1900));
        $this->assertSame(['value' => null, 'issue' => 'invalid_date'], $service->normalizeDate('2026-02-30', 's', 'General', Date::CALENDAR_WINDOWS_1900));
    }
}
