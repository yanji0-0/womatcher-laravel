<?php

namespace Tests\Feature\Database\Seeders;

use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use Tests\TestCase;

class AdminSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_seeder_creates_admin_with_hashed_environment_password_and_no_demo_user(): void
    {
        config()->set('auth.initial_admin', [
            'name' => 'Initial Administrator',
            'email' => 'admin@example.test',
            'password' => 'secure-test-password-123',
        ]);

        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseHas('users', [
            'name' => 'Initial Administrator',
            'email' => 'admin@example.test',
            'role' => 'admin',
            'is_active' => true,
        ]);
        $this->assertDatabaseMissing('users', ['email' => 'test@example.com']);

        $admin = User::query()->where('email', 'admin@example.test')->firstOrFail();

        $this->assertTrue(Hash::check('secure-test-password-123', $admin->getRawOriginal('password')));
        $this->assertNotSame('secure-test-password-123', $admin->getRawOriginal('password'));
    }

    public function test_reseeding_updates_the_existing_admin_without_creating_a_duplicate(): void
    {
        config()->set('auth.initial_admin', [
            'name' => 'Initial Administrator',
            'email' => 'admin@example.test',
            'password' => 'secure-test-password-123',
        ]);

        $this->seed(AdminSeeder::class);

        config()->set('auth.initial_admin.password', 'another-secure-password-456');

        $this->seed(AdminSeeder::class);

        $this->assertDatabaseCount('users', 1);
        $admin = User::query()->where('email', 'admin@example.test')->firstOrFail();
        $this->assertTrue(Hash::check('another-secure-password-456', $admin->getRawOriginal('password')));
    }

    public function test_seeder_rejects_a_short_password_before_creating_an_account(): void
    {
        config()->set('auth.initial_admin', [
            'name' => 'Initial Administrator',
            'email' => 'admin@example.test',
            'password' => 'short',
        ]);

        try {
            $this->seed(AdminSeeder::class);
            $this->fail('The seeder should reject a password shorter than 16 characters.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('at least 16 characters', $exception->getMessage());
        }

        $this->assertDatabaseMissing('users', ['email' => 'admin@example.test']);
    }
}
