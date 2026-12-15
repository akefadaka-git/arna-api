<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Laravel\Sanctum\Sanctum;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Domains\Task\Services\TaskService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Models\TenantMembership;
use MaaleArna\Arna\Core\Tenancy\Services\RequestTenantResolver;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use Tests\TestCase;

final class CalendarDashboardDateBoundaryTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_task_deadlines_exclude_dates_before_the_addis_civil_start_date(): void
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

        app(TenantContextService::class)->setTenantById($tenant->id);
        $beforeWindow = app(TaskService::class)->create($actor, [
            'title' => 'Deadline before local window',
            'due_on' => '2026-12-14',
        ]);
        $insideWindow = app(TaskService::class)->create($actor, [
            'title' => 'Deadline inside local window',
            'due_on' => '2026-12-15',
        ]);

        Sanctum::actingAs($actor);
        $response = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson('/api/calendar/dashboard?timezone=Africa%2FAddis_Ababa&from='.urlencode('2026-12-15T00:00:00+03:00').'&to='.urlencode('2026-12-16T23:59:59+03:00'))
            ->assertOk();

        $deadlineIds = collect($response->json('data.deadlines'))->pluck('id')->map('strval')->all();
        $this->assertContains((string) $insideWindow->id, $deadlineIds);
        $this->assertNotContains(
            (string) $beforeWindow->id,
            $deadlineIds,
            'The UTC timestamp for Addis midnight must not shift the Task start date back to the prior UTC calendar date.',
        );
    }
}
