<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use MaaleArna\Arna\Core\Tenancy\Middleware\TenantContextMiddleware;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Runtime route/middleware truth table for the P1.1 security boundary.
 *
 * This deliberately checks the registered route collection, not comments in
 * routes/api.php. The table covers public authentication, the authenticated
 * diagnostic exception, tenant-scoped resources, and permission-gated routes.
 */
final class TenantRouteMiddlewareTruthTableTest extends TestCase
{
    #[Test]
    public function public_authentication_and_recovery_routes_have_explicit_limits_without_tenant_authority(): void
    {
        $publicRoutes = [
            ['POST', 'api/login', 'throttle:5,1'],
            ['POST', 'api/login/pin', 'throttle:5,1'],
            ['POST', 'api/login/otp/challenge', 'throttle:3,10'],
            ['POST', 'api/register', 'throttle:5,1'],
            ['POST', 'api/password/email', 'throttle:3,1'],
            ['POST', 'api/password/reset', 'throttle:5,1'],
            ['POST', 'api/verify-email/resend', 'throttle:3,1'],
        ];

        foreach ($publicRoutes as [$method, $uri, $limit]) {
            $middleware = $this->findRoute($method, $uri)->gatherMiddleware();

            $this->assertContains($limit, $middleware, "{$method} {$uri} must have {$limit}.");
            $this->assertNotContains('auth:sanctum', $middleware, "{$method} {$uri} is a public credential endpoint.");
            $this->assertNotContains('tenant.membership', $middleware, "{$method} {$uri} must not use caller membership as login authority.");
        }

        $diagnostic = $this->findRoute('GET', 'api/tenant-context');
        $diagnosticMiddleware = $diagnostic->gatherMiddleware();

        $this->assertContains('auth:sanctum', $diagnosticMiddleware);
        $this->assertNotContains('tenant.membership', $diagnosticMiddleware);
    }

    #[Test]
    public function tenant_scoped_resources_and_permission_gated_routes_require_the_full_boundary(): void
    {
        $files = $this->findRoute('GET', 'api/files');
        $filesMiddleware = $files->gatherMiddleware();

        $this->assertContains('auth:sanctum', $filesMiddleware);
        $this->assertContains('tenant.membership', $filesMiddleware);

        $overview = $this->findRoute('GET', 'api/dashboard/v1/overview');
        $overviewMiddleware = $overview->gatherMiddleware();

        $this->assertContains('auth:sanctum', $overviewMiddleware);
        $this->assertContains('tenant.membership', $overviewMiddleware);
        $this->assertContains('auth.permission:dashboard.executive.view', $overviewMiddleware);
        $this->assertContains('throttle:60,1', $overviewMiddleware);
    }

    #[Test]
    public function api_group_has_the_named_user_or_ip_rate_limiter(): void
    {
        $groups = app('router')->getMiddlewareGroups();
        $kernel = app(HttpKernel::class);

        $this->assertArrayHasKey('api', $groups);
        $this->assertContains('throttle:api', $groups['api']);
        $this->assertContains(TenantContextMiddleware::class, $kernel->getMiddleware());
    }

    private function findRoute(string $method, string $uri): RoutingRoute
    {
        $route = collect(Route::getRoutes())->first(
            static fn (RoutingRoute $candidate): bool =>
                trim($candidate->uri(), '/') === trim($uri, '/')
                && in_array(strtoupper($method), $candidate->methods(), true)
        );

        $this->assertInstanceOf(
            RoutingRoute::class,
            $route,
            sprintf('Expected %s %s in the runtime route collection.', strtoupper($method), $uri),
        );

        return $route;
    }
}
