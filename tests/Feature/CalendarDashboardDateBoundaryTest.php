<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Models\TenantMembership;
use MaaleArna\Arna\Core\Tenancy\Services\RequestTenantResolver;
use Tests\TestCase;

final class CalendarDashboardDateBoundaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_task_deadlines_exclude_dates_before_the_addis_civil_start_date(): void
    {
        Config::set('arna.tenant.isolation_enabled', true);
        Config::set('arna.tenant.context_resolver', RequestTenantResolver::class);

        $zone = new \DateTimeZone('Africa/Addis_Ababa');
        $today = (new \DateTimeImmutable('now', $zone))->format('Y-m-d');
        $from = (new \DateTimeImmutable('tomorrow 00:00:00', $zone));
        $to = $from->modify('+1 day')->setTime(23, 59, 59);
        $fromDate = $from->format('Y-m-d');

        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create(['is_active' => true]);
        $actor->tenants()->attach($tenant->id, ['status' => TenantMembership::STATUS_ACTIVE]);

        foreach (['calendar.view', 'task.view', 'task.create', 'organization.unit.view'] as $slug) {
            $permission = Permission::query()->create([
                'name_en' => $slug,
                'slug' => $slug,
                'category' => 'calendar',
                'scope' => 'tenant',
                'tenant_id' => $tenant->id,
                'is_active' => true,
                'is_system' => false,
            ]);
            $assignedAt = now();
            DB::table('scoped_permission_assignments')->insert([
                'tenant_id' => $tenant->id,
                'subject_type' => 'user',
                'subject_id' => $actor->id,
                'permission_id' => $permission->id,
                'scope_type' => 'tenant',
                'status' => 'active',
                'assigned_at' => $assignedAt,
                'assigned_by' => $actor->id,
                'reason' => 'Calendar dashboard tenant permission fixture.',
                'valid_from' => $assignedAt,
                'valid_until' => null,
                'revoked_at' => null,
                'revoked_by' => null,
                'revocation_reason' => null,
                'expired_at' => null,
                'created_at' => $assignedAt,
                'updated_at' => $assignedAt,
            ]);
        }
        // Permission cache keys are user/tenant scoped; RefreshDatabase can reuse IDs
        // across tests, so invalidate the actor after constructing this fixture.
        app(AuthorizationService::class)->clearUserCache($actor);
        // RefreshDatabase can reuse primary keys after another test cleared the
        // per-user registry; forget this fixture's exact permission cache keys too.
        foreach (['calendar.view', 'task.view', 'task.create', 'organization.unit.view'] as $slug) {
            Cache::store()->forget(sprintf(
                'auth:permission:%d:%s:%s:null',
                $actor->id,
                $slug,
                $tenant->id,
            ));
        }

        Sanctum::actingAs($actor);
        $beforeWindow = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/tasks', [
                'task_scope' => 'personal',
                'title' => 'Deadline before local window',
                'due_on' => $today,
            ])
            ->assertCreated()
            ->json('data.id');
        $insideWindow = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/tasks', [
                'task_scope' => 'personal',
                'title' => 'Deadline inside local window',
                'due_on' => $fromDate,
            ])
            ->assertCreated()
            ->json('data.id');

        $this->assertDatabaseHas('tasks', [
            'id' => $insideWindow,
            'tenant_id' => $tenant->id,
            'created_by' => $actor->id,
            'due_on' => $fromDate,
        ]);

        $response = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson('/api/calendar/dashboard?timezone=Africa%2FAddis_Ababa&from='.urlencode($from->format(\DateTimeInterface::ATOM)).'&to='.urlencode($to->format(\DateTimeInterface::ATOM)))
            ->assertOk();

        $this->assertTrue(
            (bool) $response->json('data.sources.deadlines.available'),
            'The Calendar task adapter must be available in the resolved tenant context: '.json_encode($response->json('data.sources.deadlines')),
        );
        $this->assertTrue(
            (bool) $response->json('data.sources.notifications.available'),
            'The Calendar notification adapter must be registered: '.json_encode($response->json('data.sources.notifications')),
        );
        $this->assertTrue(
            (bool) $response->json('data.sources.reminders.available'),
            'The Calendar reminder adapter must be registered: '.json_encode($response->json('data.sources.reminders')),
        );
        $this->assertTrue(
            (bool) $response->json('data.sources.team_activity.available'),
            'The Calendar organization adapter must be registered and authorized: '.json_encode($response->json('data.sources.team_activity')),
        );
        $deadlineIds = collect($response->json('data.deadlines'))->pluck('id')->map('strval')->all();
        $this->assertContains((string) $insideWindow, $deadlineIds);
        $this->assertNotContains(
            (string) $beforeWindow,
            $deadlineIds,
            'The UTC timestamp for Addis midnight must not shift the Task start date back to the prior UTC calendar date.',
        );
    }
}
