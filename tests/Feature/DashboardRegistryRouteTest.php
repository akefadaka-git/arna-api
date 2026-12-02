<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class DashboardRegistryRouteTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_registry_is_tenant_authenticated_and_executive_permission_gated(): void
    {
        $route = app('router')->getRoutes()->getByName('api.dashboard.registry');

        $this->assertNotNull($route);
        $this->assertContains('GET', $route->methods());
        $this->assertContains('auth:sanctum', $route->gatherMiddleware());
        $this->assertContains('tenant.membership', $route->gatherMiddleware());
        $this->assertContains('auth.permission:dashboard.executive.view', $route->gatherMiddleware());
    }
}
