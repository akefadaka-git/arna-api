<?php

declare(strict_types=1);

namespace Tests\Unit;

use Database\Seeders\Data\PermissionCatalogue;
use Database\Seeders\Data\RolePermissionGrants;
use Database\Seeders\RolePermissionSeeder;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class PolicyV2RoleGrantContractTest extends TestCase
{
    #[Test]
    public function the_current_eighteen_role_matrix_is_preserved_and_all_non_root_roles_have_revocation_rules(): void
    {
        self::assertCount(18, RolePermissionGrants::MAP);
        self::assertArrayHasKey('coo', RolePermissionGrants::MAP);
        self::assertArrayHasKey('auditor', RolePermissionGrants::MAP);
        self::assertArrayHasKey('committee', RolePermissionGrants::MAP);
        self::assertArrayHasKey('cfo', RolePermissionGrants::MAP);
        self::assertArrayHasKey('department_head', RolePermissionGrants::MAP);
        self::assertArrayHasKey('committee_chair', RolePermissionGrants::MAP);

        $expectedRevocableRoles = array_values(array_diff(
            array_keys(RolePermissionGrants::MAP),
            ['super_admin'],
        ));
        self::assertEqualsCanonicalizing(
            $expectedRevocableRoles,
            array_keys(RolePermissionSeeder::POLICY_V2_REVOKED_GRANTS),
        );
    }

    #[Test]
    public function the_six_approved_additional_roles_remain_least_privilege(): void
    {
        foreach (['coo', 'auditor', 'committee', 'cfo', 'department_head', 'committee_chair'] as $role) {
            self::assertNotContains('app.admin.access', RolePermissionGrants::MAP[$role]);
        }

        foreach (['coo', 'auditor', 'committee', 'cfo', 'department_head', 'committee_chair'] as $role) {
            self::assertContains('app.admin.access', RolePermissionSeeder::POLICY_V2_REVOKED_GRANTS[$role]);
        }

        self::assertNotContains('finance.journal.post', RolePermissionGrants::MAP['cfo']);
        self::assertNotContains('finance.account.manage', RolePermissionGrants::MAP['cfo']);
        self::assertNotContains('task.view_all', RolePermissionGrants::MAP['department_head']);
        self::assertNotContains('user.list', RolePermissionGrants::MAP['department_head']);
    }

    #[Test]
    public function platform_access_catalogue_rows_are_present_and_stably_scoped(): void
    {
        $rows = [];
        foreach (PermissionCatalogue::ROWS as $row) {
            $rows[$row['slug']] = $row;
        }

        foreach ([
            'platform.access.read',
            'platform.access.applications.manage',
            'platform.access.permissions.read',
            'platform.access.permissions.manage',
            'platform.access.roles.read',
            'platform.access.roles.manage',
            'platform.access.assignments.read',
            'platform.access.assignments.manage',
            'platform.access.overrides.manage',
            'platform.access.audit.read',
        ] as $slug) {
            self::assertArrayHasKey($slug, $rows);
        }

        self::assertSame('global', $rows['platform.access.read']['scope']);
        self::assertSame('tenant', $rows['platform.access.assignments.manage']['scope']);
    }

    #[Test]
    public function role_grant_additions_and_revocations_dispatch_cache_invalidation(): void
    {
        $source = file_get_contents(base_path('database/seeders/RolePermissionSeeder.php'));

        self::assertIsString($source);
        self::assertStringContainsString('syncWithoutDetaching($permissionIds)', $source);
        self::assertStringContainsString('permissions()->detach(', $source);
        self::assertStringContainsString('RolePermissionsChanged::dispatch(', $source);
    }

    #[Test]
    public function wildcard_exclusions_keep_personal_and_governance_authorities_explicit(): void
    {
        foreach ([
            'shareholder.view_own',
            'share_holding.view_own',
            'certificate.view_own',
            'governance.proxy.view_own',
            'governance.proxy.approve',
            'governance.election.committee.administer',
            'governance.election.committee.appoint',
            'governance.election.committee.decide',
        ] as $slug) {
            self::assertContains($slug, RolePermissionGrants::WILDCARD_EXCLUSIONS);
        }
    }
}
