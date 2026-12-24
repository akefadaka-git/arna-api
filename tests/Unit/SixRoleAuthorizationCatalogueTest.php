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
    private const NEW_ROLES = [
        'coo',
        'auditor',
        'committee',
        'cfo',
        'department_head',
        'committee_chair',
    ];

    #[Test]
    public function canonical_registry_contains_exactly_eighteen_unique_roles(): void
    {
        $this->assertCount(18, RoleCatalogue::ROWS);
        $this->assertCount(18, array_unique(array_column(RoleCatalogue::ROWS, 'slug')));

        foreach (self::NEW_ROLES as $slug) {
            $this->assertArrayHasKey($slug, RoleCatalogue::ROWS);
            $this->assertSame('tenant', RoleCatalogue::ROWS[$slug]['scope']);
            $this->assertTrue(RoleCatalogue::ROWS[$slug]['tenant_bound']);
            $this->assertNull(RoleCatalogue::ROWS[$slug]['application_slug']);
            $this->assertArrayHasKey($slug, RolePermissionGrants::MAP);
        }
    }

    #[Test]
    public function auditor_is_read_only_and_does_not_receive_security_event_resolution(): void
    {
        $grants = RolePermissionGrants::MAP['auditor'];

        $this->assertContains('audit.view', $grants);
        $this->assertNotContains('security-event.resolve', $grants);
        $this->assertNotContains('user.assign_roles', $grants);
        $this->assertNotContains('documents.approve', $grants);
    }

    #[Test]
    public function cfo_receives_finance_read_capabilities_without_transaction_authority(): void
    {
        $grants = RolePermissionGrants::MAP['cfo'];

        foreach ([
            'app.finance.access',
            'finance.entity.view',
            'finance.account.view',
            'finance.period.view',
            'finance.journal.view',
            'finance.report.view',
            'finance.document.view',
            'finance.dimension.view',
            'finance.subledger.view',
            'finance.integration.view',
        ] as $permission) {
            $this->assertContains($permission, $grants);
        }

        foreach ([
            'finance.entity.manage',
            'finance.account.manage',
            'finance.period.manage',
            'finance.journal.create',
            'finance.journal.cancel',
            'finance.journal.post',
            'finance.journal.reverse',
            'finance.dimension.manage',
            'finance.subledger.ingest',
            'finance.governance_settlement.configure',
            'finance.governance_settlement.approve',
            'finance.governance_settlement.execute',
        ] as $permission) {
            $this->assertNotContains($permission, $grants);
        }

        $this->assertNotContains('dashboard.executive.view', $grants);
    }

    #[Test]
    public function department_and_committee_roles_do_not_receive_unscoped_management_authority(): void
    {
        foreach (['department_head', 'committee', 'committee_chair'] as $slug) {
            $grants = RolePermissionGrants::MAP[$slug];

            $this->assertNotContains('organization.unit.manage', $grants);
            $this->assertNotContains('organization.assignment.manage', $grants);
            $this->assertNotContains('governance.election.committee.administer', $grants);
            $this->assertNotContains('governance.election.committee.appoint', $grants);
            $this->assertNotContains('governance.election.committee.decide', $grants);
            $this->assertNotContains('documents.approve', $grants);
        }
    }

    #[Test]
    public function department_and_committee_roles_receive_only_their_policy_scoped_read_permissions(): void
    {
        $department = RolePermissionGrants::MAP['department_head'];
        $this->assertContains('organization.unit.view', $department);
        $this->assertContains('organization.assignment.view', $department);
        $this->assertNotContains('organization.unit.manage', $department);
        $this->assertNotContains('organization.assignment.manage', $department);

        foreach (['committee', 'committee_chair'] as $role) {
            $grants = RolePermissionGrants::MAP[$role];
            $this->assertContains('governance.body.view', $grants);
            $this->assertNotContains('governance.body.manage', $grants);
            $this->assertNotContains('governance.election.committee.administer', $grants);
        }
    }

    #[Test]
    public function organization_policy_permissions_are_registered_once_as_tenant_scoped(): void
    {
        $expected = [
            'organization.unit.view',
            'organization.unit.manage',
            'organization.assignment.view',
            'organization.assignment.manage',
        ];
        $rows = array_values(array_filter(
            PermissionCatalogue::ROWS,
            static fn (array $row): bool => in_array($row['slug'], $expected, true),
        ));

        $this->assertCount(4, $rows);
        foreach ($rows as $row) {
            $this->assertSame('tenant', $row['scope']);
            $this->assertSame('organization', $row['category']);
            $this->assertFalse($row['is_system']);
        }
    }
}
