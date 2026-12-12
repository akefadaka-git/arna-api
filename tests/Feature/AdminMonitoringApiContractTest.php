<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use App\Services\AdminMonitoringService;
use Tests\TestCase;

final class AdminMonitoringApiContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_monitoring_routes_are_tenant_scoped_and_have_separate_permissions(): void
    {
        $routes = [
            'api.admin.monitoring.overview' => 'monitoring.view',
            'api.admin.monitoring.configurations.index' => 'monitoring.view',
            'api.admin.monitoring.configurations.update' => 'monitoring.manage',
            'api.admin.monitoring.checks.index' => 'monitoring.view',
            'api.admin.monitoring.alerts.index' => 'monitoring-alert.view',
            'api.admin.monitoring.alerts.show' => 'monitoring-alert.view',
            'api.admin.monitoring.alerts.events' => 'monitoring-alert.view',
            'api.admin.monitoring.alerts.acknowledge' => 'monitoring-alert.manage',
            'api.admin.monitoring.alerts.resolve' => 'monitoring-alert.manage',
            'api.admin.monitoring.notification-deliveries.index' => 'notification.delivery.view',
        ];

        foreach ($routes as $name => $permission) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $middleware = $route->gatherMiddleware();
            $this->assertContains('auth:sanctum', $middleware);
            $this->assertContains('tenant.membership', $middleware);
            $this->assertContains('auth.permission:app.admin.access', $middleware);
            $this->assertContains('auth.permission:' . $permission, $middleware);
        }
    }

    public function test_monitoring_configuration_isolated_by_server_tenant_context(): void
    {
        $tenantA = Tenant::factory()->create(['is_active' => true]);
        $tenantB = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create(['is_active' => true]);

        app(TenantContextService::class)->setTenantById($tenantA->id);
        $service = app(AdminMonitoringService::class);
        $service->updateConfiguration('database_connectivity', [
            'enabled' => true, 'interval_seconds' => 300,
            'timeout_seconds' => 5, 'stale_after_seconds' => 900,
        ], (int) $actor->id);

        $this->assertCount(1, $service->configurations());
        app(TenantContextService::class)->setTenantById($tenantB->id);
        $this->assertCount(0, $service->configurations());
    }

    public function test_cross_tenant_alert_identifiers_are_not_disclosed(): void
    {
        $tenantA = Tenant::factory()->create(['is_active' => true]);
        $tenantB = Tenant::factory()->create(['is_active' => true]);
        $alertId = (string) \Illuminate\Support\Str::uuid();
        \Illuminate\Support\Facades\DB::table('monitoring_alerts')->insert([
            'id' => $alertId, 'tenant_id' => $tenantA->id, 'fingerprint' => 'database_connectivity',
            'monitor_key' => 'database_connectivity', 'status' => 'open', 'severity' => 'critical',
            'title_code' => 'monitor.database.unavailable', 'opened_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        app(TenantContextService::class)->setTenantById($tenantB->id);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        app(AdminMonitoringService::class)->alert($alertId);
    }
    public function test_alert_acknowledgement_and_resolution_append_immutable_events(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create(['is_active' => true]);
        $alertId = (string) \\Illuminate\\Support\\Str::uuid();
        \\Illuminate\\Support\\Facades\\DB::table('monitoring_alerts')->insert([
            'id' => $alertId, 'tenant_id' => $tenant->id, 'fingerprint' => 'database_connectivity',
            'monitor_key' => 'database_connectivity', 'status' => 'open', 'severity' => 'critical',
            'title_code' => 'monitor.database.unavailable', 'opened_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        app(TenantContextService::class)->setTenantById($tenant->id);
        $service = app(AdminMonitoringService::class);
        $service->transition($alertId, 'acknowledged', (int) $actor->id, 'Investigating');
        $service->transition($alertId, 'resolved', (int) $actor->id, 'Recovered');

        $this->assertSame(['acknowledged', 'resolved'], \\Illuminate\\Support\\Facades\\DB::table('monitoring_alert_events')
            ->where('alert_id', $alertId)->orderBy('occurred_at')->pluck('to_status')->all());
        $this->assertSame('resolved', $service->alert($alertId)->status);
    }

}
