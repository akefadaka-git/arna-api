<?php

declare(strict_types=1);

namespace Database\Seeders\Data;

use MaaleArna\Arna\Core\Domains\Finance\Database\Seeders\FinanceRolePermissionGrants;
use MaaleArna\Arna\Core\Domains\Documents\Database\Seeders\DocumentsRolePermissionGrants;

/**
 * RolePermissionGrants
 *
 * The mapping of which permissions each of the twelve platform roles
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

    /**
     * Tenant-scope expansion must never inherit Finance capabilities. Finance grants
     * are role-specific and personal Finance remains owner-scoped at the API layer.
     *
     * @var array<int, string>
     */
    public const SCOPE_WILDCARD_EXCLUSIONS = [
        'platform.authorization.matrix.view',
        'platform.authorization.matrix.manage',
        // Discovery is an explicit literal grant, never a scope-wildcard side effect.
        'platform.catalogue.discover',
        'platform.authorization.matrix.approve',
        'app.finance.access',
        'finance.entity.view', 'finance.entity.manage',
        'finance.account.view', 'finance.account.manage',
        'finance.period.view', 'finance.period.manage',
        'finance.journal.view', 'finance.journal.create', 'finance.journal.cancel',
        'finance.journal.post', 'finance.journal.reverse', 'finance.report.view',
        'finance.document.view', 'finance.dimension.view', 'finance.dimension.manage',
        'finance.governance_settlement.configure', 'finance.governance_settlement.approve',
        'finance.governance_settlement.execute', 'finance.ai.view', 'finance.ai.propose',
        'finance.ai.approve', 'finance.subledger.view', 'finance.subledger.ingest',
        'finance.integration.view', 'finance.personal.dashboard.view',
        'finance.personal.transaction.view_own', 'finance.personal.transaction.create_own',
        'finance.personal.transaction.update_own', 'finance.personal.transaction.submit_own',
        'finance.personal.wallet.view_own', 'finance.personal.statement.view_own',
        'finance.personal.receipt.view_own',
    ];

    /**
     * Legacy persisted grants that must be actively revoked by the canonical seeder.
     *
     * @var array<string, array<int, string>>
     */
    public const REVOKED_GRANTS = [
        'cfo' => ['dashboard.executive.view'],
        'committee_chair' => ['app.governance.access'],
        'auditor' => ['audit.view'],
        'president' => ['app.admin.access'],
        'ceo' => ['app.admin.access', 'app.hr.access'],
    ];

    public const MAP = [
        'super_admin'     => ['*'],
        'platform_admin'  => [
            'scope:global', 'scope:tenant',
            'app.admin.access', 'app.app.access', 'app.launcher.access', 'app.calendar.access', 'app.governance.access',
            'platform.catalogue.discover',
            // Platform administrators are the authorized owners of the corporate public-content lifecycle.
            'public-content.review',
            'platform.authorization.matrix.view',
            'platform.authorization.matrix.manage',
        ],
        'tenant_admin'    => [
            'scope:tenant',
            'platform.access.assignments.read', 'platform.access.assignments.manage',
            'platform.access.overrides.manage', 'platform.access.audit.read',
            'app.portal.access', 'app.calendar.access', 'app.governance.access', 'platform.catalogue.discover', ...FinanceRolePermissionGrants::MAP['tenant_admin'], 'app.hr.access',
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
        'shareholder'     => [
            ...FinanceRolePermissionGrants::MAP['shareholder'],
            'app.calendar.access', 'calendar.view', 'task.view', 'task.create', 'task.update',
            'app.portal.access', 'user.profile.view',
            'file.view', 'file.list', 'file.download',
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
            'app.portal.access', ...FinanceRolePermissionGrants::MAP['president'],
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
        'cfo'             => [...FinanceRolePermissionGrants::MAP['finance_manager']],
        'employee'        => [
            'app.app.access', 'app.launcher.access', 'user.profile.view', 'user.profile.update',
            'task.view', 'task.create', 'task.update', ...FinanceRolePermissionGrants::MAP['employee'],
        ],
        'committee'       => [
            'app.app.access', 'app.launcher.access', 'app.calendar.access',
            'calendar.view', 'task.view', 'user.profile.view', ...FinanceRolePermissionGrants::MAP['committee'],
        ],
        'coo'             => [
            'app.app.access', 'app.launcher.access', 'app.calendar.access', 'calendar.view',
            'task.view', 'task.view_all', 'user.profile.view',
        ],
        'auditor'         => [
            'app.app.access', 'app.launcher.access', 'user.profile.view',
        ],
        'department_head' => [
            'app.app.access', 'app.launcher.access', 'app.calendar.access', 'calendar.view',
            'task.view', 'task.create', 'task.update', 'task.assign', 'organization.management.access',
        ],
        'committee_chair' => [
            'app.app.access', 'app.launcher.access', 'app.calendar.access',
            'calendar.view', 'task.view', 'user.profile.view',
        ],
        'ceo'             => [
            ...DocumentsRolePermissionGrants::MAP['ceo'],
            'app.calendar.access', 'calendar.view', 'calendar.create', 'calendar.update', 'calendar.reserve',
            'task.view', 'task.view_all', 'task.create', 'task.update', 'task.assign',
            'app.portal.access', ...FinanceRolePermissionGrants::MAP['ceo'],
            'user.profile.view', 'user.list', 'user.create', 'user.update',
            'role.list', 'permission.list', 'dashboard.executive.view',
            'file.view', 'file.list', 'file.download', 'file.upload', 'file.update',
            'file.folder.view', 'file.folder.manage', 'file.tag.view', 'file.tag.manage', 'file.tag.assign', 'file.favorite', 'file.share',
        ],
    ];
}