<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class Phase0PublicEndpointRateLimitTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Public account endpoints must have explicit route-level limits.
     *
     * The runtime route-list audit independently verifies Laravel's resolved
     * middleware. This test protects the route declarations and HTTP behavior.
     */
    #[Test]
    public function all_four_public_account_endpoints_declare_explicit_throttles(): void
    {
        $expected = [
            'api/register' => 'throttle:5,1',
            'api/password/email' => 'throttle:3,1',
            'api/password/reset' => 'throttle:5,1',
            'api/verify-email/resend' => 'throttle:3,1',
        ];

        foreach ($expected as $uri => $throttle) {
            $route = collect(Route::getRoutes())->first(
                static fn (RoutingRoute $candidate): bool =>
                    trim($candidate->uri(), '/') === $uri
                    && in_array('POST', $candidate->methods(), true)
            );

            $this->assertNotNull($route, "Expected POST route {$uri} to be registered.");
            $this->assertContains(
                $throttle,
                $route->gatherMiddleware(),
                "POST {$uri} must declare {$throttle}."
            );
        }
    }

    /**
     * The recovery endpoint intentionally returns a neutral success response
     * for an unknown identifier; route middleware must still return 429 once
     * the endpoint-specific limit is exhausted.
     */
    #[Test]
    public function repeated_http_requests_are_rejected_with_429_after_each_limit(): void
    {
        $cases = [
            ['/api/register', [], 5],
            ['/api/password/email', ['identifier' => 'unknown-recovery-identifier'], 3],
            ['/api/password/reset', [], 5],
            ['/api/verify-email/resend', [], 3],
        ];

        foreach ($cases as $index => [$uri, $payload, $limit]) {
            $ip = '198.51.100.' . ($index + 10);

            for ($attempt = 1; $attempt <= $limit; $attempt++) {
                $this->withServerVariables(['REMOTE_ADDR' => $ip])
                    ->postJson($uri, $payload);
            }

            $response = $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->postJson($uri, $payload);

            $response->assertStatus(429);
        }
    }
    /**
     * Password-recovery throttling must preserve the canonical 429 headers.
     */
    #[Test]
    public function password_reset_request_429_exposes_retry_and_limit_headers(): void
    {
        $ip = '198.51.100.53';

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->postJson('/api/password/email', ['identifier' => 'unknown-recovery-identifier'])
                ->assertOk();
        }

        $response = $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/password/email', ['identifier' => 'unknown-recovery-identifier']);

        $response->assertStatus(429);
        $response->assertJsonPath('success', false);
        $response->assertJsonPath('error.code', 'TOO_MANY_REQUESTS');
        $this->assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
        $this->assertSame('3', $response->headers->get('X-RateLimit-Limit'));
        $this->assertSame('0', $response->headers->get('X-RateLimit-Remaining'));
    }

}
