<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\Auth\AuthController;
use App\Support\FirstPartySpaOrigin;
use Illuminate\Http\Request;
use Tests\TestCase;

final class FirstPartySpaOriginTest extends TestCase
{
    private const SPA_HOSTS = [
        'app.maalearna.com.et',
        'portal.maalearna.com.et',
        'admin.maalearna.com.et',
        'finance.maalearna.com.et',
    ];

    public function test_all_four_first_party_spa_hosts_are_in_both_allow_lists(): void
    {
        foreach (self::SPA_HOSTS as $host) {
            $this->assertContains('https://'.$host, config('cors.allowed_origins', []), $host.' CORS origin missing');
            $this->assertContains($host, config('sanctum.stateful', []), $host.' Sanctum stateful host missing');
        }
    }

    public function test_all_four_first_party_spa_hosts_are_trusted_when_both_lists_match(): void
    {
        config()->set('cors.allowed_origins', array_map(
            static fn (string $host): string => 'https://'.$host,
            self::SPA_HOSTS,
        ));
        config()->set('sanctum.stateful', self::SPA_HOSTS);

        foreach (self::SPA_HOSTS as $host) {
            $this->assertTrue($this->requestFrom('https://'.$host), $host.' should be trusted');
        }
    }

    public function test_an_origin_missing_from_cors_is_not_trusted(): void
    {
        config()->set('cors.allowed_origins', []);
        config()->set('sanctum.stateful', self::SPA_HOSTS);

        $this->assertFalse($this->requestFrom('https://app.maalearna.com.et'));
    }

    public function test_an_origin_missing_from_sanctum_is_not_trusted(): void
    {
        config()->set('cors.allowed_origins', ['https://finance.maalearna.com.et']);
        config()->set('sanctum.stateful', []);

        $this->assertFalse($this->requestFrom('https://finance.maalearna.com.et'));
    }

    public function test_public_site_can_call_public_api_but_is_excluded_from_sanctum_stateful_auth(): void
    {
        // CORS permits the public website to read public API content.
        // Sanctum stateful authentication remains restricted to the four
        // authenticated SPA hosts; this does not grant public SSO.
        $this->assertContains('https://www.maalearna.com.et', config('cors.allowed_origins', []));
        $this->assertNotContains('www.maalearna.com.et', config('sanctum.stateful', []));
    }

    public function test_public_site_is_never_trusted_even_if_misconfigured_in_both_lists(): void
    {
        config()->set('cors.allowed_origins', ['https://www.maalearna.com.et']);
        config()->set('sanctum.stateful', ['www.maalearna.com.et']);

        $this->assertFalse($this->requestFrom('https://www.maalearna.com.et'));
    }

    public function test_http_and_unlisted_origins_are_not_trusted(): void
    {
        config()->set('cors.allowed_origins', [
            'http://app.maalearna.com.et',
            'https://untrusted.example',
        ]);
        config()->set('sanctum.stateful', [
            'app.maalearna.com.et',
            'untrusted.example',
        ]);

        $this->assertFalse($this->requestFrom('http://app.maalearna.com.et'));
        $this->assertFalse($this->requestFrom('https://untrusted.example'));
    }

    public function test_credentialed_cors_uses_explicit_origins_without_wildcards(): void
    {
        $this->assertTrue(config('cors.supports_credentials'));
        $this->assertNotContains('*', config('cors.allowed_origins', []));
        $this->assertSame([], config('cors.allowed_origins_patterns', []));
    }

    public function test_trusted_spa_receives_secure_http_only_parent_domain_sso_cookie(): void
    {
        config()->set('cors.allowed_origins', ['https://app.maalearna.com.et']);
        config()->set('sanctum.stateful', ['app.maalearna.com.et']);
        config()->set('session.domain', '.maalearna.com.et');

        $controller = (new \ReflectionClass(AuthController::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(AuthController::class, 'withSsoTokenCookie');
        $response = $method->invoke(
            $controller,
            response()->json(['success' => true]),
            \Illuminate\Http\Request::create('/', 'POST', [], [], [], [
                'HTTP_ORIGIN' => 'https://app.maalearna.com.et',
            ]),
            'test-sso-credential',
        );

        $cookie = collect($response->headers->getCookies())
            ->first(static fn ($candidate): bool => $candidate->getName() === 'arna_sso_token');

        $this->assertNotNull($cookie);
        $this->assertSame('test-sso-credential', $cookie->getValue());
        $this->assertSame('.maalearna.com.et', $cookie->getDomain());
        $this->assertTrue($cookie->isSecure());
        $this->assertTrue($cookie->isHttpOnly());
    }

    public function test_public_site_origin_does_not_receive_a_new_sso_cookie(): void
    {
        config()->set('cors.allowed_origins', ['https://www.maalearna.com.et']);
        config()->set('sanctum.stateful', ['www.maalearna.com.et']);
        config()->set('session.domain', '.maalearna.com.et');

        $controller = (new \ReflectionClass(AuthController::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(AuthController::class, 'withSsoTokenCookie');
        $response = $method->invoke(
            $controller,
            response()->json(['success' => true]),
            \Illuminate\Http\Request::create('/', 'POST', [], [], [], [
                'HTTP_ORIGIN' => 'https://www.maalearna.com.et',
            ]),
            'must-not-be-issued',
        );

        $this->assertSame([], $response->headers->getCookies());
    }

    private function requestFrom(string $origin): bool
    {
        return FirstPartySpaOrigin::isTrusted(Request::create('/', 'GET', [], [], [], [
            'HTTP_ORIGIN' => $origin,
        ]));
    }
}
