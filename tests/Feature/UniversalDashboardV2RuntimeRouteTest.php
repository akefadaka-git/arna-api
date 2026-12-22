<?php

declare(strict_types=1);

namespace Tests\Feature;

use MaaleArna\Arna\Core\Dashboard\Http\Middleware\DashboardPrivateNoStoreMiddleware;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class UniversalDashboardV2RuntimeRouteTest extends TestCase
{
    #[Test]
    public function authenticated_v2_routes_are_private_and_public_routes_are_separate(): void
    {
        $routes = app('router')->getRoutes();
        $privateIndex = $routes->getByName('api.dashboard.runtime.v2.nodes.index');
        $privateComposition = $routes->getByName('api.dashboard.runtime.v2.nodes.composition');
        $publicIndex = $routes->getByName('api.public.dashboard.runtime.v2.nodes.index');
        $publicComposition = $routes->getByName('api.public.dashboard.runtime.v2.nodes.composition');

        self::assertNotNull($privateIndex);
        self::assertNotNull($privateComposition);
        self::assertNotNull($publicIndex);
        self::assertNotNull($publicComposition);

        foreach ([$privateIndex, $privateComposition] as $route) {
            $middleware = $route->gatherMiddleware();
            self::assertContains('auth:sanctum', $middleware);
            self::assertContains('throttle:60,1', $middleware);
            self::assertContains(DashboardPrivateNoStoreMiddleware::class, $middleware);
        }

        foreach ([$publicIndex, $publicComposition] as $route) {
            $middleware = $route->gatherMiddleware();
            self::assertNotContains('auth:sanctum', $middleware);
            self::assertContains('throttle:60,1', $middleware);
            self::assertNotContains(DashboardPrivateNoStoreMiddleware::class, $middleware);
        }
    }
}
