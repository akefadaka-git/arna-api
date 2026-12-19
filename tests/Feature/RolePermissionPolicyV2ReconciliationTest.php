<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use Tests\TestCase;

final class RolePermissionPolicyV2ReconciliationTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_application_grants_are_reconciled_to_the_canonical_role_matrix(): void
    {
        $roles = [];
        foreach (['manager', 'board', 'president', 'cashier', 'tenant_admin'] as $slug) {
            $roles[$slug] = Role::create([
                'slug' => $slug,
                'name' => ucfirst(str_replace('_', ' ', $slug)),
                'scope' => 'tenant',
                'is_active' => true,
            ]);
        }

        $permissions = [];
        foreach ([
            'file.view',
            'app.admin.access',
            'app.hr.access',
            'app.arna.access',
            'app.portal.access',
            'app.finance.access',
            'app.calendar.access',
            'finance.journal.post',
        ] as $slug) {
            $permissions[$slug] = Permission::factory()->create([
                'slug' => $slug,
                'scope' => str_starts_with($slug, 'app.') ? 'application' : 'tenant',
                'tenant_id' => null,
                'is_active' => true,
            ]);
        }

        // Seed deliberately stale grants so the reconciliation proves both
        // removal of prohibited entry and preservation of approved entry.
        foreach (['manager', 'board', 'president'] as $role) {
            $roles[$role]->permissions()->attach($permissions['file.view']->id);
        }
        foreach (['manager', 'board', 'cashier'] as $role) {
            $roles[$role]->permissions()->attach($permissions['app.admin.access']->id);
            $roles[$role]->permissions()->attach($permissions['app.hr.access']->id);
            $roles[$role]->permissions()->attach($permissions['app.arna.access']->id);
        }
        foreach (['board', 'president', 'tenant_admin'] as $role) {
            $roles[$role]->permissions()->attach($permissions['app.portal.access']->id);
        }
        foreach (['manager', 'board', 'president', 'cashier', 'tenant_admin'] as $role) {
            $roles[$role]->permissions()->attach($permissions['app.finance.access']->id);
        }
        foreach (['manager', 'board', 'president', 'tenant_admin'] as $role) {
            $roles[$role]->permissions()->attach($permissions['app.calendar.access']->id);
        }
        $roles['cashier']->permissions()->attach($permissions['finance.journal.post']->id);

        app(RolePermissionSeeder::class)->seed($roles, $permissions);

        $this->assertDatabaseMissing('role_has_permissions', [
            'role_id' => $roles['manager']->id,
            'permission_id' => $permissions['file.view']->id,
        ]);
        $this->assertDatabaseMissing('role_has_permissions', [
            'role_id' => $roles['board']->id,
            'permission_id' => $permissions['file.view']->id,
        ]);
        $this->assertDatabaseMissing('role_has_permissions', [
            'role_id' => $roles['manager']->id,
            'permission_id' => $permissions['app.admin.access']->id,
        ]);
        $this->assertDatabaseMissing('role_has_permissions', [
            'role_id' => $roles['manager']->id,
            'permission_id' => $permissions['app.arna.access']->id,
        ]);
        $this->assertDatabaseMissing('role_has_permissions', [
            'role_id' => $roles['board']->id,
            'permission_id' => $permissions['app.hr.access']->id,
        ]);
        $this->assertDatabaseMissing('role_has_permissions', [
            'role_id' => $roles['board']->id,
            'permission_id' => $permissions['app.arna.access']->id,
        ]);
        $this->assertDatabaseMissing('role_has_permissions', [
            'role_id' => $roles['cashier']->id,
            'permission_id' => $permissions['app.portal.access']->id,
        ]);
        $this->assertDatabaseMissing('role_has_permissions', [
            'role_id' => $roles['cashier']->id,
            'permission_id' => $permissions['app.calendar.access']->id,
        ]);
        $this->assertDatabaseMissing('role_has_permissions', [
            'role_id' => $roles['cashier']->id,
            'permission_id' => $permissions['finance.journal.post']->id,
        ]);

        // Matrix-approved entries remain granted.
        foreach (['manager', 'president'] as $role) {
            $this->assertDatabaseHas('role_has_permissions', [
                'role_id' => $roles[$role]->id,
                'permission_id' => $permissions['app.hr.access']->id,
            ]);
        }
        foreach (['president', 'tenant_admin'] as $role) {
            $this->assertDatabaseHas('role_has_permissions', [
                'role_id' => $roles[$role]->id,
                'permission_id' => $permissions['app.admin.access']->id,
            ]);
        }
        foreach (['president', 'tenant_admin', 'cashier'] as $role) {
            $this->assertDatabaseHas('role_has_permissions', [
                'role_id' => $roles[$role]->id,
                'permission_id' => $permissions['app.finance.access']->id,
            ]);
        }
    }
}
