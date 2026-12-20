<?php

declare(strict_types=1);

namespace Tests\\Feature;

use Tests\\TestCase;

final class LegalContentCorsTest extends TestCase
{
    public function test_public_site_origin_receives_an_explicit_get_preflight_without_wildcards(): void
    {
        $response = $this->withHeaders([
            'Origin' => 'https://www.maalearna.com.et',
            'Access-Control-Request-Method' => 'GET',
            'Access-Control-Request-Headers' => 'accept,content-type',
            'Host' => 'api.maalearna.test',
        ])->options('/api/public/legal-content');

        $response->assertSuccessful();
        $response->assertHeader('Access-Control-Allow-Origin', 'https://www.maalearna.com.et');
        $response->assertHeader('Access-Control-Allow-Credentials', 'true');

        $allowedMethods = strtoupper((string) $response->headers->get('Access-Control-Allow-Methods'));
        self::assertStringContainsString('GET', $allowedMethods);
        self::assertStringNotContainsString('*', (string) $response->headers->get('Access-Control-Allow-Origin'));
        self::assertSame([], config('cors.allowed_origins_patterns'));
    }

    public function test_unlisted_public_origin_is_not_reflected_by_cors(): void
    {
        $response = $this->withHeaders([
            'Origin' => 'https://attacker.example.test',
            'Access-Control-Request-Method' => 'GET',
            'Host' => 'api.maalearna.test',
        ])->options('/api/public/legal-content');

        self::assertNotSame(
            'https://attacker.example.test',
            $response->headers->get('Access-Control-Allow-Origin')
        );
    }

    public function test_public_website_is_allowlisted_but_does_not_become_a_sanctum_stateful_origin(): void
    {
        self::assertContains('https://www.maalearna.com.et', config('cors.allowed_origins'));
        self::assertNotContains('www.maalearna.com.et', config('sanctum.stateful', []));
    }
}
