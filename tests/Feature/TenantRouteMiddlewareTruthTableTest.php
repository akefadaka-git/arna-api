<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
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
    public function public_login_and_authenticated_diagnostic_routes_keep_their_intended_boundaries(): void
    {
        $login = $this->findRoute('POST', 'api/login');
        $loginMiddleware = $login->gatherMiddleware();

        $this->assertContains('throttle:5,1', $loginMiddleware);
        $this->assertNotContains('auth:sanctum', $loginMiddleware);
        $this->assertNotContains('tenant.membership', $loginMiddleware);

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

        $this->assertArrayHasKey('api', $groups);
        $this->assertContains('throttle:api', $groups['api']);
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
