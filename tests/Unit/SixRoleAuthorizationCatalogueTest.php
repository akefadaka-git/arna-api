<?php

declare(strict_types=1);

namespace Tests\Unit;

use Database\Seeders\Data\PermissionCatalogue;
use Database\Seeders\Data\RoleCatalogue;
use Database\Seeders\Data\RolePermissionGrants;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class SixRoleAuthorizationCatalogueTest extends TestCase
{
    private const NEW_ROLES = ['coo', 'auditor', 'committee', 'cfo', 'department_head', 'committee_chair'];

    #[Test]
    public function canonical_registry_contains_exactly_eighteen_unique_tenant_roles(): void
    {
        $rows = RoleCatalogue::ROWS;
        $slugs = array_column($rows, 'slug');
        self::assertCount(18, $rows);
        self::assertCount(18, array_unique($slugs));

        foreach (self::NEW_ROLES as $slug) {
            self::assertContains($slug, $slugs);
            $row = $rows[array_search($slug, $slugs, true)];
            self::assertSame('tenant', $row['scope']);
            self::assertTrue($row['tenant_bound']);
            self::assertNull($row['application_slug']);
            self::assertArrayHasKey($slug, RolePermissionGrants::MAP);
        }
    }

    #[Test]
    public function cfo_is_read_only_and_has_no_finance_transaction_authority(): void
    {
        $grants = RolePermissionGrants::MAP['cfo'];
        foreach (['app.finance.access', 'finance.entity.view', 'finance.account.view', 'finance.period.view', 'finance.journal.view', 'finance.report.view', 'finance.document.view', 'finance.dimension.view', 'finance.subledger.view', 'finance.integration.view'] as $permission) {
            self::assertContains($permission, $grants);
        }
        foreach (['finance.journal.create', 'finance.journal.post', 'finance.journal.reverse', 'finance.governance_settlement.approve', 'finance.governance_settlement.execute'] as $restricted) {
            self::assertNotContains($restricted, $grants);
        }
    }

    #[Test]
    public function auditor_and_committee_roles_are_read_only(): void
    {
        self::assertContains('audit.view', RolePermissionGrants::MAP['auditor']);
        self::assertNotContains('security-event.resolve', RolePermissionGrants::MAP['auditor']);
        self::assertNotContains('documents.approve', RolePermissionGrants::MAP['auditor']);

        foreach (['committee', 'committee_chair'] as $slug) {
            $grants = RolePermissionGrants::MAP[$slug];
            self::assertContains('governance.body.view', $grants);
            self::assertNotContains('governance.body.manage', $grants);
            self::assertNotContains('governance.election.committee.administer', $grants);
        }
    }

    #[Test]
    public function department_head_has_only_unit_scoped_read_permissions(): void
    {
        $grants = RolePermissionGrants::MAP['department_head'];
        self::assertContains('organization.unit.view', $grants);
        self::assertContains('organization.assignment.view', $grants);
        self::assertNotContains('organization.unit.manage', $grants);
        self::assertNotContains('organization.assignment.manage', $grants);
    }

    #[Test]
    public function organization_permissions_are_registered_once_as_tenant_scoped(): void
    {
        $expected = ['organization.unit.view', 'organization.unit.manage', 'organization.assignment.view', 'organization.assignment.manage'];
        $rows = array_values(array_filter(PermissionCatalogue::ROWS, static fn (array $row): bool => in_array($row['slug'], $expected, true)));
        self::assertCount(4, $rows);
        foreach ($rows as $row) {
            self::assertSame('tenant', $row['scope']);
            self::assertSame('organization', $row['category']);
            self::assertFalse($row['is_system']);
        }
    }
}
