<?php

declare(strict_types=1);

namespace Database\Seeders\Data;

use MaaleArna\Arna\Core\Domains\Finance\Database\Seeders\FinanceRolePermissionGrants;
use MaaleArna\Arna\Core\Domains\Documents\Database\Seeders\DocumentsRolePermissionGrants;

/**
 * RolePermissionGrants
 *
 * The mapping of which permissions each of the fifteen platform roles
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

    public const COMMON_APP_ENTRY = [
        // Every authenticated active user can enter Workspace and Launcher.
        // These grants do not confer domain, feature, action or record authority.
        'app.app.access', 'app.launcher.access',
        'notifications.view', 'announcement.view',
    ];

    public const MAP = [
        'super_admin' => ['*', ...self::COMMON_APP_ENTRY],
        'platform_admin' => [
            ...self::COMMON_APP_ENTRY,
            'app.admin.access', 'app.calendar.access',
            'platform.access.read', 'platform.access.applications.manage',
            'platform.access.permissions.read', 'platform.access.permissions.manage',
            'platform.access.roles.read', 'platform.access.roles.manage',
            'platform.access.assignments.read', 'platform.access.assignments.manage',
            'platform.access.overrides.manage', 'platform.access.audit.read',
            'scope:global', 'scope:tenant',
            // Platform administrators own the corporate public-content lifecycle.
            'public-content.review',
        ],
        'tenant_admin' => [
            ...self::COMMON_APP_ENTRY,
            'organization.unit.view', 'organization.unit.manage', 'organization.assignment.view', 'organization.assignment.manage',
            'organization.department.create', 'organization.department.activate', 'organization.department.view', 'organization.department.leadership.manage',
            'organization.employee.view', 'organization.employee.transfer', 'organization.project.view', 'organization.project.create',
            'organization.project.manage', 'organization.project.member.assign',
            'app.portal.access', 'app.calendar.access', 'app.admin.access',
            'app.hr.access', 'app.arna.access',
            'platform.access.read', 'platform.access.permissions.read',
            'platform.access.roles.read', 'platform.access.roles.manage',
            'platform.access.assignments.read', 'platform.access.assignments.manage',
            'platform.access.overrides.manage', 'platform.access.audit.read',
            'scope:tenant',
            ...FinanceRolePermissionGrants::MAP['tenant_admin'],
            'file.folder.view', 'file.folder.manage', 'file.tag.view', 'file.tag.manage',
            'file.tag.assign', 'file.favorite',
        ],
        'manager' => [
            ...self::COMMON_APP_ENTRY,
            'app.portal.access', 'app.calendar.access', 'app.hr.access',
            ...DocumentsRolePermissionGrants::MAP['manager'],
            'calendar.view', 'calendar.create', 'calendar.update',
            'task.view', 'task.create', 'task.update', 'task.assign',
            'user.profile.view',
            'file.folder.view', 'file.tag.view', 'file.tag.assign', 'file.favorite',
            ...FinanceRolePermissionGrants::MAP['manager'],
        ],
        'finance_manager' => [
            ...self::COMMON_APP_ENTRY,
            ...FinanceRolePermissionGrants::MAP['finance_manager'],
            'dashboard.executive.view',
            'task.view', 'task.create', 'task.update',
        ],
        'cfo' => [
            ...self::COMMON_APP_ENTRY,
            ...FinanceRolePermissionGrants::MAP['cfo'],
            'dashboard.executive.view',
            'task.view', 'task.create', 'task.update',
        ],
        // Employee is a baseline identity role. Department and project capabilities
        // are added only through active, resource-scoped assignments.
        'employee' => [...self::COMMON_APP_ENTRY],
        'hr_manager' => [
            ...self::COMMON_APP_ENTRY,
            'app.hr.access',
            'organization.employee.view', 'organization.employee.transfer', 'organization.assignment.view',
            'task.view', 'task.create', 'task.update',
            'user.profile.view',
        ],
        'shareholder' => [
            ...self::COMMON_APP_ENTRY,
            'app.portal.access', 'app.calendar.access',
            'calendar.view', 'user.profile.view',
        ],
        'board' => [
            ...self::COMMON_APP_ENTRY,
            'app.portal.access', 'app.calendar.access',
            ...DocumentsRolePermissionGrants::MAP['board'],
            'calendar.view',
            ...FinanceRolePermissionGrants::MAP['board'],
            'user.profile.view',
        ],
        'president' => [
            ...self::COMMON_APP_ENTRY,
            'app.portal.access', 'app.calendar.access', 'app.admin.access',
            'app.hr.access', 'app.arna.access',
            ...DocumentsRolePermissionGrants::MAP['president'],
            'calendar.view', 'task.view', 'task.create', 'task.update',
            ...FinanceRolePermissionGrants::MAP['president'],
            'user.profile.view',
            'announcement.approve', 'announcement.publish',
            'dashboard.executive.view',
        ],
        'secretary' => [
            ...self::COMMON_APP_ENTRY,
            'app.portal.access', 'app.calendar.access',
            ...DocumentsRolePermissionGrants::MAP['secretary'],
            'calendar.view', 'calendar.create', 'calendar.update',
            'task.view', 'task.create', 'task.update',
            'user.profile.view', 'announcement.manage',
        ],
        'cashier' => [
            ...self::COMMON_APP_ENTRY,
            ...FinanceRolePermissionGrants::MAP['cashier'],
        ],
        'ceo' => [
            ...self::COMMON_APP_ENTRY,
            'organization.department.activate',
            'organization.unit.view', 'organization.unit.manage', 'organization.assignment.view', 'organization.assignment.manage',
            'organization.department.create', 'organization.department.view', 'organization.department.leadership.manage',
            'organization.employee.view', 'organization.employee.transfer', 'organization.project.view', 'organization.project.create',
            'organization.project.manage', 'organization.project.member.assign',
            'app.portal.access', 'app.calendar.access', 'app.admin.access',
            'app.hr.access', 'app.arna.access',
            ...DocumentsRolePermissionGrants::MAP['ceo'],
            'calendar.view', 'calendar.create', 'calendar.update', 'calendar.reserve',
            'task.view', 'task.view_all', 'task.create', 'task.update', 'task.assign',
            ...FinanceRolePermissionGrants::MAP['ceo'],
            'user.profile.view', 'dashboard.executive.view',
        ],
        // These roles receive only universal Workspace/Launcher entry by default.
        // Additional platform access requires a separately approved assignment.
        'coo' => [
            ...self::COMMON_APP_ENTRY,
            'organization.department.activate',
            'organization.unit.view', 'organization.unit.manage', 'organization.assignment.view', 'organization.assignment.manage',
            'organization.department.create', 'organization.department.view', 'organization.department.leadership.manage',
            'organization.employee.view', 'organization.employee.transfer', 'organization.project.view', 'organization.project.create',
            'organization.project.manage', 'organization.project.member.assign',
        ],
        'auditor' => [...self::COMMON_APP_ENTRY, 'audit.view'],
        'committee' => [...self::COMMON_APP_ENTRY],
    ];
}