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

    public function test_legacy_manager_board_president_and_cashier_grants_are_detached(): void
    {
        $manager = Role::create(['slug' => 'manager', 'name' => 'Manager', 'scope' => 'tenant', 'is_active' => true]);
        $board = Role::create(['slug' => 'board', 'name' => 'Board', 'scope' => 'tenant', 'is_active' => true]);
        $president = Role::create(['slug' => 'president', 'name' => 'President', 'scope' => 'tenant', 'is_active' => true]);
        $cashier = Role::create(['slug' => 'cashier', 'name' => 'Cashier', 'scope' => 'tenant', 'is_active' => true]);

        $fileView = Permission::factory()->create(['slug' => 'file.view', 'scope' => 'tenant', 'tenant_id' => null, 'is_active' => true]);
        $adminAccess = Permission::factory()->create(['slug' => 'app.admin.access', 'scope' => 'application', 'tenant_id' => null, 'is_active' => true]);
        $journalPost = Permission::factory()->create(['slug' => 'finance.journal.post', 'scope' => 'tenant', 'tenant_id' => null, 'is_active' => true]);

        $manager->permissions()->attach($fileView->id);
        $board->permissions()->attach($fileView->id);
        $president->permissions()->attach($adminAccess->id);
        $cashier->permissions()->attach($journalPost->id);

        app(RolePermissionSeeder::class)->seed(
            [
                'manager' => $manager,
                'board' => $board,
                'president' => $president,
                'cashier' => $cashier,
            ],
            [
                'file.view' => $fileView,
                'app.admin.access' => $adminAccess,
                'finance.journal.post' => $journalPost,
            ],
        );

        $this->assertDatabaseMissing('role_has_permissions', ['role_id' => $manager->id, 'permission_id' => $fileView->id]);
        $this->assertDatabaseMissing('role_has_permissions', ['role_id' => $board->id, 'permission_id' => $fileView->id]);
        $this->assertDatabaseMissing('role_has_permissions', ['role_id' => $president->id, 'permission_id' => $adminAccess->id]);
        $this->assertDatabaseMissing('role_has_permissions', ['role_id' => $cashier->id, 'permission_id' => $journalPost->id]);
    }
}
