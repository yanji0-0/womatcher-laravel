<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use InvalidArgumentException;

class AdminSeeder extends Seeder
{
    public function run(): void
    {
        $admin = config('auth.initial_admin');
        $name = is_array($admin) && is_string($admin['name'] ?? null)
            ? trim($admin['name'])
            : '';
        $email = is_array($admin) && is_string($admin['email'] ?? null)
            ? Str::lower(trim($admin['email']))
            : '';
        $password = is_array($admin) && is_string($admin['password'] ?? null)
            ? $admin['password']
            : '';

        if (
            $name === ''
            || mb_strlen($name) > 255
            || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || mb_strlen($email) > 255
            || mb_strlen($password) < 16
        ) {
            throw new InvalidArgumentException(
                'Configure a valid initial administrator name and email, and a password of at least 16 characters, before seeding.',
            );
        }

        User::query()->updateOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'password' => Hash::make($password),
                'role' => User::ROLE_ADMIN,
                'is_active' => true,
            ],
        );
    }
}
