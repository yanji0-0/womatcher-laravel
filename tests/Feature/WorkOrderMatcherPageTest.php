<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WorkOrderMatcherPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_root_route_renders_work_order_matcher_with_api_contract_and_controls(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $response = $this->get('/');

        $response
            ->assertOk()
            ->assertViewIs('work-order-matcher')
            ->assertSee('name="csrf-token"', false)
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
            ->assertSee($user->name)
            ->assertSee(route('logout'), false)
            ->assertDontSee('WOM-2026-042')
            ->assertDontSee(route('admin.dashboard'), false)
            ->assertDontSee('api.php?action=', false);
    }

    public function test_admin_sees_admin_dashboard_link_in_matcher(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get('/')
            ->assertOk()
            ->assertSee(route('admin.dashboard'), false);
    }
}
