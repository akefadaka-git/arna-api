<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\Data\RoleCatalogue;
use Database\Seeders\Data\RolePermissionGrants;
use Database\Seeders\Support\UserAttacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class UserAttacherScopeRecordTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function approved_role_catalogue_contains_eighteen_roles_including_the_six_additions(): void
    {
        self::assertCount(18, RoleCatalogue::ROWS);
        self::assertContains('shareholder.view_own', RolePermissionGrants::WILDCARD_EXCLUSIONS);
        self::assertContains('share_holding.view_own', RolePermissionGrants::WILDCARD_EXCLUSIONS);
        self::assertContains('certificate.view_own', RolePermissionGrants::WILDCARD_EXCLUSIONS);
        self::assertEqualsCanonicalizing(
            ['coo', 'auditor', 'committee', 'cfo', 'department_head', 'committee_chair'],
            array_values(array_intersect(
                ['coo', 'auditor', 'committee', 'cfo', 'department_head', 'committee_chair'],
                array_keys(RoleCatalogue::ROWS)
            ))
        );
    }

    #[Test]
    public function seeder_role_attachment_creates_a_canonical_scope_record_and_never_reactivates_history(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::query()->create([
            'name_en' => 'Tenant Administrator', 'slug' => 'tenant_admin',
            'scope' => 'tenant', 'tenant_id' => $tenant->id, 'is_active' => true,
        ]);
        $attacher = new UserAttacher();

        $attacher->attachRole($user, $role, null);
        $attacher->attachRole($user, $role, null);

        $this->assertDatabaseCount('user_has_roles', 1);
        $this->assertDatabaseHas('user_role_assignments', [
            'user_id' => $user->id, 'role_id' => $role->id, 'tenant_id' => $tenant->id,
            'scope_type' => 'tenant', 'scope_id' => $tenant->id, 'status' => 'active',
        ]);

        DB::table('user_role_assignments')->where('user_id', $user->id)->where('role_id', $role->id)
            ->update(['status' => 'revoked', 'revoked_at' => now(), 'revocation_reason' => 'Seeder history guard test.']);
        $attacher->attachRole($user, $role, null);

        $this->assertDatabaseHas('user_role_assignments', [
            'user_id' => $user->id, 'role_id' => $role->id, 'status' => 'revoked',
        ]);
        $this->assertDatabaseCount('user_role_assignments', 1);
    }

    #[Test]
    public function seeder_leaves_privileged_dimension_roles_suspended_until_scoped_approval(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::query()->create([
            'name_en' => 'Chief Financial Officer', 'slug' => 'cfo',
            'scope' => 'tenant', 'tenant_id' => $tenant->id, 'is_active' => true,
        ]);

        (new UserAttacher())->attachRole($user, $role, null);

        $this->assertDatabaseHas('user_role_assignments', [
            'user_id' => $user->id, 'role_id' => $role->id,
            'scope_type' => 'financial_entity', 'status' => 'suspended',
        ]);
    }

    #[Test]
    public function platform_admin_uses_platform_scope_from_the_approved_catalogue(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::query()->create([
            'name_en' => 'Platform Administrator', 'slug' => 'platform_admin',
            'scope' => 'platform', 'tenant_id' => null, 'is_active' => true,
        ]);

        (new UserAttacher())->attachRole($user, $role, null);

        $this->assertDatabaseHas('user_role_assignments', [
            'user_id' => $user->id, 'role_id' => $role->id,
            'scope_type' => 'platform', 'status' => 'active',
        ]);
    }
}
