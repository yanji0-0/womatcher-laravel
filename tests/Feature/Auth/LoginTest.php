<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_page_renders_a_password_toggle_without_public_registration(): void
    {
        $response = $this->get('/login');

        $response
            ->assertOk()
            ->assertViewIs('auth.login')
            ->assertSee('name="email"', false)
            ->assertSee('name="password"', false)
            ->assertSee('data-password-toggle', false)
            ->assertSee(asset('images/project-logo-tpj.png'), false)
            ->assertSee(asset('images/womatcher-bg.png'), false)
            ->assertDontSee('Register');
    }

    public function test_valid_credentials_authenticate_and_regenerate_the_session(): void
    {
        $password = 'correct-test-password-123';
        $user = User::factory()->create([
            'email' => 'user@example.test',
            'password' => $password,
        ]);
        $this->get('/login')->assertOk();
        $oldSessionId = session()->getId();

        $response = $this->post('/login', [
            'email' => 'USER@example.test',
            'password' => $password,
        ]);

        $response->assertRedirect(route('work-order-matcher'));
        $this->assertAuthenticatedAs($user);
        $this->assertNotSame($oldSessionId, session()->getId());
    }

    public function test_invalid_credentials_are_rejected_without_authenticating(): void
    {
        User::factory()->create([
            'email' => 'user@example.test',
            'password' => 'correct-test-password-123',
        ]);

        $response = $this->from('/login')->post('/login', [
            'email' => 'user@example.test',
            'password' => 'incorrect-test-password',
        ]);

        $response->assertRedirect('/login')->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_inactive_accounts_cannot_authenticate(): void
    {
        User::factory()->inactive()->create([
            'email' => 'inactive@example.test',
            'password' => 'correct-test-password-123',
        ]);

        $response = $this->from('/login')->post('/login', [
            'email' => 'inactive@example.test',
            'password' => 'correct-test-password-123',
        ]);

        $response->assertRedirect('/login')->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_logout_invalidates_the_authenticated_session_and_regenerates_its_token(): void
    {
        $password = 'correct-test-password-123';
        User::factory()->create([
            'email' => 'user@example.test',
            'password' => $password,
        ]);
        $this->post('/login', [
            'email' => 'user@example.test',
            'password' => $password,
        ])->assertRedirect(route('work-order-matcher'));
        $oldToken = session()->token();

        $response = $this->post('/logout');

        $response->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertNotSame($oldToken, session()->token());
    }

    public function test_login_attempts_are_rate_limited_by_email_and_ip(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post('/login', [
                'email' => 'unknown@example.test',
                'password' => 'incorrect-test-password',
            ]);
        }

        $response = $this->post('/login', [
            'email' => 'unknown@example.test',
            'password' => 'incorrect-test-password',
        ]);

        $response->assertTooManyRequests();
    }
}
