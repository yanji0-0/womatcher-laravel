<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AccessControlTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_visitors_are_redirected_from_the_matcher(): void
    {
        $this->get('/')
            ->assertRedirect(route('login'));
    }

    public function test_unauthenticated_visitors_receive_401_from_processing_api(): void
    {
        $this->postJson('/api/match', ['records' => []])
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthenticated.');
    }

    public function test_inactive_authenticated_accounts_are_logged_out_and_redirected(): void
    {
        $user = User::factory()->inactive()->create();
        $this->actingAs($user);

        $this->get('/')
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_inactive_authenticated_accounts_cannot_use_processing_api(): void
    {
        $user = User::factory()->inactive()->create();

        $this->actingAs($user)->postJson('/api/match', ['records' => []])
            ->assertUnauthorized()
            ->assertJsonPath('error', 'Unauthenticated.');

        $this->assertGuest();
    }

    #[DataProvider('activeRoles')]
    public function test_active_admins_and_users_can_use_matching(string $role): void
    {
        $user = $role === User::ROLE_ADMIN
            ? User::factory()->admin()->create()
            : User::factory()->create();

        $response = $this->actingAs($user)->postJson('/api/match', ['records' => []]);

        $response
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonCount(0, 'matches');
    }

    public static function activeRoles(): array
    {
        return [
            'regular user' => [User::ROLE_USER],
            'administrator' => [User::ROLE_ADMIN],
        ];
    }
}
