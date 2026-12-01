<?php

namespace Tests\Feature;

use Tests\TestCase;

class WorkOrderMatcherPageTest extends TestCase
{
    public function test_root_route_renders_work_order_matcher_with_api_contract_and_controls(): void
    {
        $response = $this->get('/');

        $response
            ->assertOk()
            ->assertViewIs('work-order-matcher')
            ->assertSee('data-extract-url="'.route('extractions.store').'"', false)
            ->assertSee('data-match-url="'.route('matches.store').'"', false)
            ->assertSee('id="sourceInput"', false)
            ->assertSee('id="rerunBtn"', false)
            ->assertSee('id="matchedPanel"', false)
            ->assertSee('id="reviewPanel"', false)
            ->assertSee('id="reviewDrawer"', false)
            ->assertSee('id="exportModal"', false)
            ->assertSee('id="newSessionBtn"', false)
            ->assertSee(asset('images/aviation-maintenance-logo.png'), false)
            ->assertDontSee('api.php?action=', false);
    }
}
