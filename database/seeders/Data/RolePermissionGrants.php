<?php

declare(strict_types=1);

namespace Database\Seeders\Data;

use MaaleArna\Arna\Core\Domains\Finance\Database\Seeders\FinanceRolePermissionGrants;
use MaaleArna\Arna\Core\Domains\Documents\Database\Seeders\DocumentsRolePermissionGrants;

/**
 * RolePermissionGrants
 *
 * The mapping of which permissions each of the eighteen platform roles
 * holds. This is the join-table data the seeder writes into the
 * role-to-permission pivot; the pivot's name is discovered from the
 * Role model at runtime (typically `role_has_permissions` or
 * `permission_role`), not hardcoded here.
 *
 * =============================================================================
 * Historical changes are recorded in Git.
 * @package Database\Seeders\Data
 */
final class RolePermissionGrants
{
    /**
     * The role-to-permission grant map, keyed by role slug.
     *
     * @var array<string, array<int, string>>
     */
    /**
     * Permissions intentionally excluded from broad wildcard grants.
     * They may be granted only by an explicit literal grant in a role spec or a domain-specific permission seeder.
     *
     * @var array<int, string>
     */
    public const WILDCARD_EXCLUSIONS = [
        'people.workforce.view',
        // Own-record permissions are explicitly assigned by ShareholderRolesSeeder;
        // they must not be inherited from the super-admin wildcard expansion.
        'shareholder.view_own',
        'share_holding.view_own',
        'certificate.view_own',
        // Proxy identity, verification and approval are consequential
        // corporate authorities. They require explicit role grants and
        // must never be inherited from the platform super-admin wildcard.
        'governance.proxy.view',
        // Own-record visibility is scoped too; do not grant it platform-wide.
        'governance.proxy.view_own',
        'governance.proxy.create_own',
        'governance.proxy.update_own',
        'governance.proxy.submit',
        'governance.proxy.verify_identity',
        'governance.proxy.verify_document',
        'governance.proxy.review',
        'governance.proxy.approve',
        'governance.proxy.reject',
        'governance.proxy.suspend',
        'governance.proxy.revoke',
        'governance.proxy.audit.view',
        // Election committee authority is separately governed and must
        // never be inherited through wildcard or scope-based platform grants.
        'governance.election.committee.administer',
        'governance.election.committee.view',
        'governance.election.committee.appoint',
        'governance.election.committee.revoke',
        'governance.election.committee.conflict.declare',
        'governance.election.committee.decide',
        'governance.election.committee.audit.view',
    ];

    public const MAP = [
        'super_admin'     => ['*'],
        'platform_admin'  => [
            'scope:global', 'scope:tenant',
            'app.admin.access', 'app.app.access', 'app.launcher.access', 'app.calendar.access',
            // Platform administrators are the authorized owners of the corporate public-content lifecycle.
            'public-content.review',
        ],
        'tenant_admin'    => [
            'scope:tenant',
            'app.portal.access', 'app.calendar.access', ...FinanceRolePermissionGrants::MAP['tenant_admin'], 'app.hr.access',
            'file.folder.view', 'file.folder.manage', 'file.tag.view', 'file.tag.manage', 'file.tag.assign', 'file.favorite', 'file.share',
            'app.admin.access', 'app.arna.access', 'app.app.access', 'app.launcher.access',
        ],
        'manager'         => [
            ...DocumentsRolePermissionGrants::MAP['manager'],
            'app.calendar.access', 'calendar.view', 'calendar.create', 'calendar.update',
            'task.view', 'task.view_all', 'task.create', 'task.update', 'task.assign',
            'user.profile.view', 'user.list',
            'file.list', 'file.view', 'file.download', 'file.folder.view', 'file.tag.view', 'file.tag.assign', 'file.favorite', 'announcement.view',
            ...FinanceRolePermissionGrants::MAP['manager'], 'app.hr.access', 'app.portal.access',
        ],
        'finance_manager' => [...FinanceRolePermissionGrants::MAP['finance_manager'], 'dashboard.executive.view',
            'task.view', 'task.create', 'task.update'],
        'hr_manager'      => [
            'task.view', 'task.create', 'task.update',
            'app.hr.access',
            'file.upload', 'file.download', 'file.view', 'file.list', 'file.folder.view', 'file.tag.view', 'file.favorite',
            'user.profile.view',
        ],
        'shareholder' => [
            // Personal and explicitly assigned tasks only; no tenant-wide task visibility.
            'task.view', 'task.create', 'task.update',
            'app.app.access',
            'app.launcher.access',
            'notifications.view',
            'announcement.view',
            'app.calendar.access',
            'calendar.view',
            'app.portal.access',
            'user.profile.view',
        ],
        'board'           => [
            ...DocumentsRolePermissionGrants::MAP['board'],
            'app.calendar.access', 'calendar.view', 'task.view', 'task.create', 'task.update',
            'app.portal.access', ...FinanceRolePermissionGrants::MAP['board'],
            'user.profile.view',
            'file.view', 'file.list', 'file.download',
        ],
        'president'       => [
            ...DocumentsRolePermissionGrants::MAP['president'],
            'app.calendar.access', 'calendar.view', 'task.view', 'task.create', 'task.update',
            'app.portal.access', ...FinanceRolePermissionGrants::MAP['president'], 'app.admin.access',
            'user.profile.view', 'user.list',
            'file.view', 'file.list', 'file.download', 'announcement.view', 'announcement.approve', 'announcement.publish',
            'role.list', 'permission.list', 'dashboard.executive.view',
        ],
        'secretary'       => [
            ...DocumentsRolePermissionGrants::MAP['secretary'],
            'app.calendar.access', 'calendar.view', 'calendar.create', 'calendar.update',
            'task.view', 'task.create', 'task.update',
            'app.portal.access', 'user.profile.view', 'announcement.view', 'announcement.manage',
            'file.view', 'file.list', 'file.download', 'file.upload', 'file.update', 'file.folder.view', 'file.folder.manage', 'file.tag.view', 'file.tag.manage', 'file.tag.assign', 'file.favorite', 'file.share',
        ],
        'cashier'         => [...FinanceRolePermissionGrants::MAP['cashier'], 'task.view', 'task.create', 'task.update'],
        'ceo'             => [
            ...DocumentsRolePermissionGrants::MAP['ceo'],
            'app.calendar.access', 'calendar.view', 'calendar.create', 'calendar.update', 'calendar.reserve',
            'task.view', 'task.view_all', 'task.create', 'task.update', 'task.assign',
            'app.portal.access', ...FinanceRolePermissionGrants::MAP['ceo'], 'app.hr.access', 'app.admin.access',
            'user.profile.view', 'user.list', 'user.create', 'user.update',
            'role.list', 'permission.list', 'dashboard.executive.view',
            'file.view', 'file.list', 'file.download', 'file.upload', 'file.update',
            'file.folder.view', 'file.folder.manage', 'file.tag.view', 'file.tag.manage', 'file.tag.assign', 'file.favorite', 'file.share',
        ],
        // Executive operational access is deliberately narrower than CEO.
        'coo' => ['app.launcher.access', 'app.app.access', 'app.calendar.access', 'calendar.view', 'task.view'],
        // Audit is read-only; security-event resolution and all mutation grants remain excluded.
        'auditor' => ['app.launcher.access', 'app.app.access', 'audit.view'],
        // Committee reads are limited by active body membership in Governance policies and queries.
        'committee' => ['app.launcher.access', 'app.app.access', 'governance.body.view'],
        // CFO receives Finance read/report capabilities only; no posting, reversal, approval or execution.
        'cfo' => [
            'app.launcher.access', 'app.app.access', 'app.finance.access',
            'finance.entity.view', 'finance.account.view', 'finance.period.view',
            'finance.journal.view', 'finance.report.view', 'finance.document.view',
            'finance.dimension.view', 'finance.ai.view', 'finance.subledger.view',
            'finance.integration.view',
        ],
        // Department-head reads are restricted to the active assigned unit tree by Organization policies.
        'department_head' => ['app.launcher.access', 'app.app.access', 'task.view', 'organization.unit.view', 'organization.assignment.view'],
        // Chair-specific actions require a matching active Governance appointment and authority grant.
        'committee_chair' => ['app.launcher.access', 'app.app.access', 'governance.body.view'],
    ];
}