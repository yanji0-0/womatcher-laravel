<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminUserManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_from_admin_dashboard(): void
    {
        $this->get(route('admin.dashboard'))
            ->assertRedirect(route('login'));
    }

    public function test_regular_users_are_forbidden_from_user_management_and_cannot_create_accounts(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->get(route('admin.users.index'))->assertForbidden();

        $this->post(route('admin.users.store'), $this->validAccountAttributes())
            ->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'new-user@womatcher.tpj']);
    }

    public function test_admin_can_view_dashboard_and_registered_users(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->create(['email' => 'person@example.test']);

        $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertViewIs('admin.dashboard')
            ->assertSee('Active administrators');

        $this->get(route('admin.users.index'))
            ->assertOk()
            ->assertViewIs('admin.users.index')
            ->assertSee('person@example.test');
    }

    public function test_admin_can_open_account_creation_and_edit_forms(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create();
        $this->actingAs($admin);

        $this->get(route('admin.users.create'))
            ->assertOk()
            ->assertSee('Create account')
            ->assertSee('password_confirmation');

        $this->get(route('admin.users.edit', $user))
            ->assertOk()
            ->assertSee('Edit account')
            ->assertSee($user->email);
    }

    public function test_admin_can_create_an_account_with_a_hashed_password(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $response = $this->post(route('admin.users.store'), $this->validAccountAttributes());

        $response->assertRedirect(route('admin.users.index'));
        $this->assertDatabaseHas('users', [
            'name' => 'New User',
            'email' => 'new-user@womatcher.tpj',
            'role' => User::ROLE_USER,
            'is_active' => true,
        ]);
        $user = User::query()->where('email', 'new-user@womatcher.tpj')->firstOrFail();
        $this->assertTrue(Hash::check('Valid-Account-Password-123!', $user->getRawOriginal('password')));
    }

    public function test_admin_can_update_user_role_and_status_without_changing_blank_password(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create([
            'email' => 'person@womatcher.tpj',
            'password' => 'Existing-Password-123!',
        ]);
        $originalPassword = $user->getRawOriginal('password');
        $this->actingAs($admin);

        $response = $this->put(route('admin.users.update', $user), [
            'name' => $user->name,
            'email' => $user->email,
            'password' => '',
            'password_confirmation' => '',
            'role' => User::ROLE_ADMIN,
            'is_active' => '0',
        ]);

        $response->assertRedirect(route('admin.users.edit', $user));
        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => false,
        ]);
        $this->assertSame($originalPassword, $user->fresh()->getRawOriginal('password'));
    }

    public function test_duplicate_email_and_weak_password_are_rejected(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->create(['email' => 'taken@womatcher.tpj']);
        $this->actingAs($admin);

        $this->post(route('admin.users.store'), array_merge(
            $this->validAccountAttributes(),
            ['email' => 'TAKEN@womatcher.tpj'],
        ))
            ->assertSessionHasErrors('email');

        $this->post(route('admin.users.store'), array_merge(
            $this->validAccountAttributes(),
            ['password' => 'weakpassword', 'password_confirmation' => 'weakpassword'],
        ))
            ->assertSessionHasErrors('password');
    }

    public function test_emails_must_end_with_womatcher_tpj_when_creating_or_updating_accounts(): void
    {
        $admin = User::factory()->admin()->create(['email' => 'admin@womatcher.tpj']);
        $user = User::factory()->create(['email' => 'person@womatcher.tpj']);
        $this->actingAs($admin);

        foreach (['user@example.test', 'user@womatcher.tpj.com', 'user@sub.womatcher.tpj'] as $invalidEmail) {
            $this->post(route('admin.users.store'), array_merge(
                $this->validAccountAttributes(),
                ['email' => $invalidEmail],
            ))
                ->assertSessionHasErrors('email');

            $this->assertDatabaseMissing('users', ['email' => $invalidEmail]);

            $this->put(route('admin.users.update', $user), [
                'name' => $user->name,
                'email' => $invalidEmail,
                'password' => '',
                'password_confirmation' => '',
                'role' => $user->role,
                'is_active' => '1',
            ])
                ->assertSessionHasErrors('email');
        }

        $this->post(route('admin.users.store'), array_merge(
            $this->validAccountAttributes(),
            ['email' => 'Upper.Case@Womatcher.TPJ'],
        ))
            ->assertRedirect(route('admin.users.index'));

        $this->assertDatabaseHas('users', ['email' => 'upper.case@womatcher.tpj']);
    }

    #[DataProvider('lastActiveAdminChanges')]
    public function test_last_active_admin_cannot_be_demoted_or_deactivated(string $role, string $isActive): void
    {
        $admin = User::factory()->admin()->create(['email' => 'admin@womatcher.tpj']);
        $this->actingAs($admin);

        $this->put(route('admin.users.update', $admin), [
            'name' => $admin->name,
            'email' => $admin->email,
            'password' => '',
            'password_confirmation' => '',
            'role' => $role,
            'is_active' => $isActive,
        ])
            ->assertSessionHasErrors('role');

        $this->assertDatabaseHas('users', [
            'id' => $admin->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);
    }

    public function test_active_admin_can_be_deactivated_if_another_active_admin_remains(): void
    {
        $firstAdmin = User::factory()->admin()->create(['email' => 'first-admin@womatcher.tpj']);
        User::factory()->admin()->create();
        $this->actingAs($firstAdmin);

        $this->put(route('admin.users.update', $firstAdmin), [
            'name' => $firstAdmin->name,
            'email' => $firstAdmin->email,
            'password' => '',
            'password_confirmation' => '',
            'role' => User::ROLE_ADMIN,
            'is_active' => '0',
        ])
            ->assertRedirect(route('login'));

        $this->assertDatabaseHas('users', [
            'id' => $firstAdmin->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => false,
        ]);
    }

    public function test_admin_is_logged_out_after_deactivating_their_own_account(): void
    {
        $admin = User::factory()->admin()->create(['email' => 'self-deactivate@womatcher.tpj']);
        User::factory()->admin()->create();
        $this->actingAs($admin);

        $this->put(route('admin.users.update', $admin), [
            'name' => $admin->name,
            'email' => $admin->email,
            'password' => '',
            'password_confirmation' => '',
            'role' => User::ROLE_ADMIN,
            'is_active' => '0',
        ])
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_admin_is_returned_to_matcher_after_demoting_their_own_active_account(): void
    {
        $admin = User::factory()->admin()->create(['email' => 'self-demote@womatcher.tpj']);
        User::factory()->admin()->create();
        $this->actingAs($admin);

        $this->put(route('admin.users.update', $admin), [
            'name' => $admin->name,
            'email' => $admin->email,
            'password' => '',
            'password_confirmation' => '',
            'role' => User::ROLE_USER,
            'is_active' => '1',
        ])
            ->assertRedirect(route('work-order-matcher'));

        $this->assertDatabaseHas('users', [
            'id' => $admin->id,
            'role' => User::ROLE_USER,
            'is_active' => true,
        ]);
    }

    public static function lastActiveAdminChanges(): array
    {
        return [
            'demotion' => [User::ROLE_USER, '1'],
            'deactivation' => [User::ROLE_ADMIN, '0'],
        ];
    }

    private function validAccountAttributes(): array
    {
        return [
            'name' => 'New User',
            'email' => 'new-user@womatcher.tpj',
            'password' => 'Valid-Account-Password-123!',
            'password_confirmation' => 'Valid-Account-Password-123!',
            'role' => User::ROLE_USER,
            'is_active' => '1',
        ];
    }
}
