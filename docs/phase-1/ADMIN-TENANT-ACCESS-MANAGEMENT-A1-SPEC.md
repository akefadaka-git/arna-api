# Admin Tenant Access Management — A1 acceptance specification

## Purpose

Restore the tenant-scoped administration API required by the existing
`AdminTenantAccessHttpTest` suite on the current API mainline. This capability
is independent of Communications Hub and must remain a separately reviewable,
draft-only change.

## Authority and security invariants

- Resolve tenant authority exclusively through the authenticated request's
  `TenantContextService` context. Never trust caller-supplied `tenant_id`,
  `actor_id`, or equivalent authority fields.
- Require authentication, password-change policy, active account, active tenant
  membership, and `app.admin.access` on every endpoint.
- Reads require `platform.access.assignments.read`.
- Group creation/update, group membership changes, group-role assignment and
  revocation, and group-permission assignment require
  `platform.access.assignments.manage`.
- Direct user-role and direct user-permission assignment, plus tenant-wide role
  and permission policy changes, require
  `platform.access.overrides.manage`.
- Effective-assignment summaries require both
  `platform.access.assignments.read` and `platform.access.audit.read`.
- Read permission never authorizes mutation. Assignment-manage permission does
  not imply override-manage or audit permission.
- Scope every user, group, role, permission, assignment, and child lookup by
  the resolved tenant. Foreign-tenant identifiers return not-found without
  disclosing their existence.
- Record the authenticated actor and lifecycle metadata for mutations.
- Reject inactive roles and roles containing inactive, deleted, or
  foreign-tenant permissions. Do not expose inactive permissions in role
  details or permission counts.
- Treat `%` and `_` as literal search characters, not SQL LIKE wildcards.
- Effective assignment summaries include direct-user, group-inherited,
  tenant-policy, role-derived, and legacy direct-user permissions; expired and
  revoked assignments are excluded.
- Group member detail and counts include only active users with active tenant
  membership and active group membership.
- Group soft deletion must be respected by normal Eloquent lookups.

## Required API capabilities

1. List, create, update, and show tenant-scoped groups.
2. Add and revoke tenant group memberships.
3. Assign and revoke group roles; assign group-scoped permissions.
4. Assign direct tenant roles and scoped permissions to users.
5. Apply tenant-wide role and permission policies.
6. List/search tenant users, roles, and permissions; show effective assignments
   only to callers with the separate audit permission.
7. Enforce tenant context, active account, active membership, and the exact
   permission boundary on every endpoint.

## Canonical persistence contract

The sole migration for this capability is
`database/migrations/2026_12_20_000001_create_tenant_access_management_tables.php`.
It creates exactly six tenant-keyed tables:

- `tenant_groups`
- `tenant_group_memberships`
- `tenant_group_role_assignments`
- `tenant_user_role_assignments`
- `scoped_permission_assignments`
- `tenant_policy_assignments`

The migration is authoritative for lifecycle fields, actor attribution,
effective-time indexes, uniqueness constraints, soft deletion, and the
`tenant_policy_assignments.target_id` representation. Do not add or retain a
competing `000002` migration that creates the same tables.

## Acceptance gates

- Preserve every existing assertion in `AdminTenantAccessHttpTest`; do not
  skip, weaken, or rewrite tests to hide failures.
- Add regressions proving read-only administrators can read but cannot create
  groups, change memberships, assign roles, or read audit summaries.
- Add regressions for `app.admin.access` without assignment-read permission,
  inactive accounts, and active accounts without active tenant membership.
- Verify caller-supplied tenant/actor fields cannot alter resolved authority.
- Verify foreign tenant identifiers are not disclosed, and assignment lifecycle
  and effective-time boundaries are respected.
- Validate a clean MySQL install creates each of the six tables exactly once.
- Run focused HTTP acceptance first. Run broader regression gates only after
  the focused gate passes, one workflow at a time, on exact commit SHAs.
- Keep the pull request draft until all required gates pass and acceptance is
  explicitly granted.

## Phasing

- A1: Freeze this acceptance contract.
- A2: Reconcile the live mainline, routes, middleware, models, service, and
  canonical migration.
- A3: Implement only the approved tenant access changes and regression tests.
- A4: Run exact-SHA syntax, migration, and HTTP acceptance validation.
- A5: Prepare a deployment handoff. No merge, deployment, production migration,
  or production data changes are included in this work.
