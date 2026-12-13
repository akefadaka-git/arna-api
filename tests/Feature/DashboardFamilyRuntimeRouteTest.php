<?php
declare(strict_types=1);
namespace Tests\Feature;
use MaaleArna\Arna\Core\Dashboard\Http\Middleware\DashboardPrivateNoStoreMiddleware;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
final class DashboardFamilyRuntimeRouteTest extends TestCase {
    #[Test] public function runtime_routes_require_authentication_and_private_no_store(): void {
        $routes = app('router')->getRoutes();
        $index = $routes->getByName('api.dashboard.runtime.families.index');
        $composition = $routes->getByName('api.dashboard.runtime.families.composition');
        self::assertNotNull($index);
        self::assertNotNull($composition);
        foreach ([$index, $composition] as $route) {
            $middleware = $route->gatherMiddleware();
            self::assertContains('auth:sanctum', $middleware);
            self::assertContains('throttle:60,1', $middleware);
            self::assertContains(DashboardPrivateNoStoreMiddleware::class, $middleware);
        }
    }
}