<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

final class DashboardCompositionRouteTest extends TestCase
{
    public function test_composition_endpoint_requires_authentication_and_tenant_membership(): void
    {
        $route = app('router')->getRoutes()->getByName('api.dashboard.composition');

        $this->assertNotNull($route);
        $this->assertContains('GET', $route->methods());
        $this->assertContains('auth:sanctum', $route->gatherMiddleware());
        $this->assertContains('tenant.membership', $route->gatherMiddleware());
        $this->assertContains('throttle:30,1', $route->gatherMiddleware());
    }

    public function test_composition_endpoint_is_family_scoped_and_has_no_client_permission_override(): void
    {
        $route = app('router')->getRoutes()->getByName('api.dashboard.composition');

        $this->assertNotNull($route);
        $this->assertSame('api/dashboard/v1/{family}/composition', ltrim($route->uri(), '/'));
        $this->assertNotContains('auth.permission:dashboard.executive.view', $route->gatherMiddleware());
    }
}
