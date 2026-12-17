<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MatchingToolsNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_user_can_open_the_matching_tools_overview(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertViewIs('dashboard')
            ->assertSee('Choose a matching workspace')
            ->assertSee(route('work-order-matcher.index'), false)
            ->assertSee(route('acceptance-matcher'), false)
            ->assertSee('aria-current="page"', false)
            ->assertSee($user->name)
            ->assertSee(route('logout'), false);
    }

    public function test_explicit_work_order_route_preserves_the_existing_workspace(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('work-order-matcher.index'))
            ->assertOk()
            ->assertViewIs('work-order-matcher')
            ->assertSee('id="sourceInput"', false)
            ->assertSee('Acceptance Matcher')
            ->assertSee('aria-current="page"', false);
    }

    public function test_acceptance_workspace_exposes_both_source_modes_and_phase_five_boundaries(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('acceptance-matcher'))
            ->assertOk()
            ->assertViewIs('acceptance-matcher')
            ->assertSee('Match AIM and ETL flight records')
            ->assertSee('name="acceptanceUploadMode"', false)
            ->assertSee('value="separate"', false)
            ->assertSee('value="workbook"', false)
            ->assertSee('data-workbook-input="aim"', false)
            ->assertSee('data-workbook-input="etl"', false)
            ->assertSee('data-workbook-input="combined"', false)
            ->assertSee('Flight Number and Aircraft are the primary matching fields. Date is informational only');
    }

    #[DataProvider('protectedFeatureRoutes')]
    public function test_guests_are_redirected_from_each_matching_tool_page(string $routeName): void
    {
        $this->get(route($routeName))
            ->assertRedirect(route('login'));
    }

    public function test_inactive_user_is_logged_out_from_acceptance_workspace(): void
    {
        $this->actingAs(User::factory()->inactive()->create())
            ->get(route('acceptance-matcher'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public static function protectedFeatureRoutes(): array
    {
        return [
            'overview' => ['dashboard'],
            'work order matcher' => ['work-order-matcher.index'],
            'acceptance matcher' => ['acceptance-matcher'],
        ];
    }
}
