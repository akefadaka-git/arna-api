<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Calendar\Services\CalendarOrganizationActivityAdapter;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use Tests\TestCase;

final class CalendarOrganizationActivityAdapterTest extends TestCase
{
    use RefreshDatabase;

    public function test_organization_activity_is_tenant_and_permission_scoped_and_split_by_unit_type(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create(['is_active' => true]);
        $actor->tenants()->attach($tenant->id, ['status' => 'active']);

        $role = Role::query()->firstOrCreate(
            ['slug' => 'calendar-organization-activity-reader'],
            ['name_en' => 'Calendar Organization Activity Reader', 'scope' => 'tenant', 'tenant_id' => $tenant->id],
        );
        $permission = Permission::query()->firstOrCreate(
            ['slug' => 'organization.unit.view'],
            ['name_en' => 'View Organization Units', 'scope' => 'tenant', 'tenant_id' => $tenant->id, 'category' => 'organization'],
        );
        \Illuminate\Support\Facades\DB::table('role_has_permissions')->updateOrInsert([
            'role_id' => $role->id,
            'permission_id' => $permission->id,
        ], []);
        \Illuminate\Support\Facades\DB::table('tenant_user_role_assignments')->insert([
            'tenant_id' => $tenant->id, 'user_id' => $actor->id, 'role_id' => $role->id,
            'status' => 'active', 'assigned_at' => now(), 'assigned_by' => $actor->id,
            'reason' => 'Calendar organization activity fixture: tenant role grant.',
            'valid_from' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $teamId = \Illuminate\Support\Facades\DB::table('organization_units')->insertGetId([
            'tenant_id' => $tenant->id,
            'code' => 'TEAM-OPS',
            'unit_type' => 'team',
            'name_am' => 'የሥራ ቡድን',
            'name_en' => 'Operations Team',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $departmentId = \Illuminate\Support\Facades\DB::table('organization_units')->insertGetId([
            'tenant_id' => $tenant->id,
            'code' => 'DEPT-OPS',
            'unit_type' => 'department',
            'name_am' => 'የሥራ መምሪያ',
            'name_en' => 'Operations Department',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ([[$teamId, 'created'], [$departmentId, 'updated']] as [$unitId, $action]) {
            \Illuminate\Support\Facades\DB::table('organization_audit_events')->insert([
                'tenant_id' => $tenant->id,
                'actor_user_id' => $actor->id,
                'subject_type' => 'unit',
                'subject_id' => $unitId,
                'action' => $action,
                'reason' => 'Calendar dashboard projection test',
                'created_at' => now(),
            ]);
        }

        app(TenantContextService::class)->setTenantById($tenant->id);
        $projection = app(CalendarOrganizationActivityAdapter::class)
            ->project($actor, now()->subDay()->toIso8601String(), now()->addDay()->toIso8601String());

        self::assertTrue($projection['available']);
        self::assertCount(1, $projection['team_activity']);
        self::assertSame('TEAM-OPS', $projection['team_activity'][0]['unit_code']);
        self::assertCount(1, $projection['department_activity']);
        self::assertSame('DEPT-OPS', $projection['department_activity'][0]['unit_code']);
    }

    public function test_organization_activity_fails_closed_without_view_permission(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create(['is_active' => true]);
        $actor->tenants()->attach($tenant->id, ['status' => 'active']);
        app(TenantContextService::class)->setTenantById($tenant->id);

        $projection = app(CalendarOrganizationActivityAdapter::class)
            ->project($actor, now()->subDay()->toIso8601String(), now()->addDay()->toIso8601String());

        self::assertFalse($projection['available']);
        self::assertSame('organization_unit_view_permission_required', $projection['reason']);
        self::assertCount(0, $projection['team_activity']);
        self::assertCount(0, $projection['department_activity']);
    }
}
