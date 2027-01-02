<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Focused regression coverage for the public login rate limit.
 *
 * D-01: five attempts per minute are allowed per client IP; subsequent
 * attempts receive a canonical 429 with retry and remaining-limit headers.
 * The submitted identifier must not provide a way to rotate the key.
 */
final class LoginThrottlingTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function login_rejects_attempts_above_the_route_limit_with_canonical_retry_headers(): void
    {
        $ip = '198.51.100.31';
        $payload = [
            'email' => 'missing-account@example.test',
            'password' => 'NotThePassword123!',
        ];

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->postJson('/api/login', $payload)
                ->assertStatus(401);
        }

        $response = $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/login', $payload);

        $response->assertStatus(429);
        $response->assertJsonPath('success', false);
        $response->assertJsonPath('error.code', 'TOO_MANY_REQUESTS');
        $this->assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
        $this->assertSame('5', $response->headers->get('X-RateLimit-Limit'));
        $this->assertSame('0', $response->headers->get('X-RateLimit-Remaining'));
    }

    #[Test]
    public function login_throttle_key_uses_client_ip_not_the_submitted_identifier(): void
    {
        $limitedIp = '198.51.100.41';

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => $limitedIp])
                ->postJson('/api/login', [
                    'email' => "missing-{$attempt}@example.test",
                    'password' => 'NotThePassword123!',
                ])
                ->assertStatus(401);
        }

        $sameIpDifferentIdentifier = $this->withServerVariables(['REMOTE_ADDR' => $limitedIp])
            ->postJson('/api/login', [
                'email' => 'another-identifier@example.test',
                'password' => 'NotThePassword123!',
            ]);
        $sameIpDifferentIdentifier->assertStatus(429);

        $independentIp = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.42'])
            ->postJson('/api/login', [
                'email' => 'another-identifier@example.test',
                'password' => 'NotThePassword123!',
            ]);
        $independentIp->assertStatus(401);
    }
}
