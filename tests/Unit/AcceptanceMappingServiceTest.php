<?php

namespace Tests\Unit;

use App\Services\AcceptanceMappingService;
use Tests\TestCase;

class AcceptanceMappingServiceTest extends TestCase
{
    public function test_suggests_aliases_and_rejects_ambiguity(): void
    {
        $service = new AcceptanceMappingService;
        $this->assertSame('flight number', $service->normalizeHeader(' FLIGHT_number '));
        $suggested = $service->suggest('aim', [['reference' => 'B', 'header' => 'Dep. Date'], ['reference' => 'C', 'header' => 'Aircraft'], ['reference' => 'D', 'header' => 'Flight No.']]);
        $this->assertSame(['departure_date' => 'B', 'aircraft' => 'C', 'flight_number' => 'D'], $suggested['mappings']);
        $ambiguous = $service->suggest('aim', [['reference' => 'B', 'header' => 'Flight'], ['reference' => 'F', 'header' => 'Flight']]);
        $this->assertNull($ambiguous['mappings']['flight_number']);
        $this->assertSame(['B', 'F'], $ambiguous['ambiguous']['flight_number']);
    }
}
