<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class ApplicationAccessMatrixTest extends TestCase
{
    #[Test]
    public function registered_application_apis_enforce_their_application_boundary(): void
    {
        $cases = [
            ['GET', '/api/launcher', 'auth.application:launcher'],
            ['GET', '/api/calendar/calendars', 'auth.application:calendar'],
            ['GET', '/api/governance/bodies', 'auth.application:governance'],
            ['GET', '/api/finance/entities', 'auth.application:finance'],
            ['GET', '/api/shareholders/me', 'auth.application:portal'],
            ['GET', '/api/wallets/me', 'auth.application:portal'],
            ['GET', '/api/loans/me', 'auth.application:portal'],
        ];

        foreach ($cases as [$method, $uri, $requiredMiddleware]) {
            $route = Route::getRoutes()->match(Request::create($uri, $method));
            self::assertContains(
                $requiredMiddleware,
                $route->gatherMiddleware(),
                sprintf('%s %s must enforce %s', $method, $uri, $requiredMiddleware),
            );
        }
    }

    #[Test]
    public function application_group_routes_keep_feature_permissions_explicit(): void
    {
        $cases = [
            ['GET', '/api/governance/bodies', 'auth.permission:permission,governance.body.view'],
            ['GET', '/api/finance/documents', 'auth.permission:permission,finance.document.view'],
        ];

        foreach ($cases as [$method, $uri, $requiredMiddleware]) {
            $route = Route::getRoutes()->match(Request::create($uri, $method));
            self::assertContains(
                $requiredMiddleware,
                $route->gatherMiddleware(),
                sprintf('%s %s must distinguish its feature permission from the application gate', $method, $uri),
            );
        }
    }

    #[Test]
    public function an_admin_module_is_authorized_by_its_page_permission_without_full_admin_application_access(): void
    {
        $cases = [
            ['/api/admin/audit-logs', 'audit.view'],
            ['/api/admin/platform/applications', 'platform.applications.read'],
            ['/api/admin/monitoring', 'monitoring.view'],
            ['/api/tenant/integrations/connections', 'integration.connection.view'],
        ];

        foreach ($cases as [$uri, $permission]) {
            $route = Route::getRoutes()->match(Request::create($uri, 'GET'));
            $middleware = $route->gatherMiddleware();

            self::assertNotContains('auth.permission:app.admin.access', $middleware, $uri);
            self::assertContains('auth.permission:' . $permission, $middleware, $uri);
        }
    }
}
