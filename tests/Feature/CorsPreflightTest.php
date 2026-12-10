<?php

declare(strict_types=1);

namespace Tests\\Feature;

use Tests\\TestCase;

final class CorsPreflightTest extends TestCase
{
    public function test_approved_first_party_origin_can_preflight_tenant_context_header(): void
    {
        $response = $this->call('OPTIONS', '/api/user', [], [], [], [
            'HTTP_ORIGIN' => 'https://admin.maalearna.com.et',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'x-tenant-id,x-request-id',
        ]);

        $response->assertStatus(204);
        $response->assertHeader(
            'Access-Control-Allow-Origin',
            'https://admin.maalearna.com.et'
        );
        $response->assertHeader('Access-Control-Allow-Credentials', 'true');

        $allowedHeaders = strtolower(
            (string) $response->baseResponse->headers->get('Access-Control-Allow-Headers')
        );

        $this->assertStringContainsString('x-tenant-id', $allowedHeaders);
        $this->assertStringContainsString('x-request-id', $allowedHeaders);
        $this->assertNotSame('*', $response->baseResponse->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_unapproved_origin_is_not_reflected_in_preflight_response(): void
    {
        $response = $this->call('OPTIONS', '/api/user', [], [], [], [
            'HTTP_ORIGIN' => 'https://unapproved.example',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'x-tenant-id',
        ]);

        $response->assertStatus(204);
        $response->assertHeaderMissing('Access-Control-Allow-Origin');
    }
}
