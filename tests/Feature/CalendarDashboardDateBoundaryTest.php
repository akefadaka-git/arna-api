<?php

declare(strict_types=1);

namespace Tests\\Feature;

use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Support\\Carbon;
use Illuminate\\Support\\Facades\\Config;
use Laravel\\Sanctum\\Sanctum;
use MaaleArna\\Arna\\Core\\Auth\\Models\\User;
use MaaleArna\\Arna\\Core\\Authorization\\Models\\Permission;
use MaaleArna\\Arna\\Core\\Authorization\\Services\\AuthorizationService;
use MaaleArna\\Arna\\Core\\Calendar\\Services\\CalendarTaskDeadlineAdapter;
use MaaleArna\\Arna\\Core\\Tenancy\\Models\\Tenant;
use MaaleArna\\Arna\\Core\\Tenancy\\Models\\TenantMembership;
use MaaleArna\\Arna\\Core\\Tenancy\\Services\\RequestTenantResolver;
use MaaleArna\\Arna\\Core\\Tenancy\\Services\\TenantContextService;
use MaaleArna\\Arna\\Core\\Domains\\Task\\Services\\TaskService;
use Mockery;
use Tests\\TestCase;

final class CalendarDashboardDateBoundaryTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_task_projection_uses_addis_civil_dates_not_utc_date_prefixes(): void
    {
        Carbon::setTestNow('2026-12-14 10:00:00');
        Config::set('arna.tenant.isolation_enabled', true);
        Config::set('arna.tenant.context_resolver', RequestTenantResolver::class);

        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create(['is_active' => true]);
        $actor->tenants()->attach($tenant->id, ['status' => TenantMembership::STATUS_ACTIVE]);

        foreach (['calendar.view', 'task.view'] as $slug) {
            $permission = Permission::query()->create([
                'name_en' => $slug,
                'slug' => $slug,
                'category' => 'calendar',
                'scope' => 'tenant',
                'tenant_id' => $tenant->id,
                'is_active' => true,
                'is_system' => false,
            ]);
            $actor->permissions()->attach($permission->id);
        }

        $context = app(TenantContextService::class);
        $context->setTenantById($tenant->id);
        $tasks = Mockery::mock(TaskService::class);
        $tasks->shouldReceive('calendarDashboardProjection')
            ->once()
            ->with($actor, '2026-12-15', '2026-12-16', '2026-12-14')
            ->andReturn(['deadlines' => collect(), 'overdue' => collect()]);

        $this->app->instance(
            CalendarTaskDeadlineAdapter::class,
            new CalendarTaskDeadlineAdapter($tasks, app(AuthorizationService::class), $context),
        );
        Sanctum::actingAs($actor);

        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson('/api/calendar/dashboard?timezone=Africa%2FAddis_Ababa&from='.urlencode('2026-12-15T00:00:00+03:00').'&to='.urlencode('2026-12-16T23:59:59+03:00'))
            ->assertOk()
            ->assertJsonPath('data.window.from', '2026-12-15T00:00:00+03:00');
    }
}
