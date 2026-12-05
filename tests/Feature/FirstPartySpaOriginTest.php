<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\FirstPartySpaOrigin;
use Illuminate\Http\Request;
use Tests\TestCase;

final class FirstPartySpaOriginTest extends TestCase
{
    public function test_admin_console_is_in_the_cors_and_sanctum_allow_lists(): void
    {
        $this->assertContains(
            'https://admin.maalearna.com.et',
            config('cors.allowed_origins', [])
        );
        $this->assertContains(
            'admin.maalearna.com.et',
            config('sanctum.stateful', [])
        );
    }

    public function test_admin_console_uses_credentialed_cors_without_a_wildcard(): void
    {
        $this->assertTrue(config('cors.supports_credentials'));
        $this->assertNotContains('*', config('cors.allowed_origins', []));
    }

    public function test_admin_console_origin_is_trusted_when_both_allow_lists_match(): void
    {
        config()->set('cors.allowed_origins', ['https://admin.maalearna.com.et']);
        config()->set('sanctum.stateful', ['admin.maalearna.com.et']);

        $request = Request::create('/', 'GET', [], [], [], [
            'HTTP_ORIGIN' => 'https://admin.maalearna.com.et',
        ]);

        $this->assertTrue(FirstPartySpaOrigin::isTrusted($request));
    }

    public function test_origin_not_in_both_allow_lists_is_not_trusted(): void
    {
        config()->set('cors.allowed_origins', ['https://admin.maalearna.com.et']);
        config()->set('sanctum.stateful', []);

        $request = Request::create('/', 'GET', [], [], [], [
            'HTTP_ORIGIN' => 'https://admin.maalearna.com.et',
        ]);

        $this->assertFalse(FirstPartySpaOrigin::isTrusted($request));
    }

    public function test_unlisted_origin_cannot_use_the_shared_sso_cookie(): void
    {
        config()->set('cors.allowed_origins', ['https://admin.maalearna.com.et']);
        config()->set('sanctum.stateful', ['admin.maalearna.com.et']);

        $request = Request::create('/', 'GET', [], [], [], [
            'HTTP_ORIGIN' => 'https://untrusted.example',
        ]);

        $this->assertFalse(FirstPartySpaOrigin::isTrusted($request));
    }
}
