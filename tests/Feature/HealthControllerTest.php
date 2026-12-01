<?php

namespace Tests\Feature;

use Tests\TestCase;

class HealthControllerTest extends TestCase
{
    public function test_health_returns_200_with_minimal_json_and_security_headers(): void
    {
        $response = $this->getJson('/health');

        $response
            ->assertOk()
            ->assertExactJson(['status' => 'ok'])
            ->assertHeader('Content-Security-Policy')
            ->assertHeader('Permissions-Policy', 'camera=(), geolocation=(), microphone=()')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_forwarded_https_request_receives_hsts_header(): void
    {
        $response = $this
            ->withHeader('X-Forwarded-Proto', 'https')
            ->getJson('/health');

        $response
            ->assertOk()
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    }
}
