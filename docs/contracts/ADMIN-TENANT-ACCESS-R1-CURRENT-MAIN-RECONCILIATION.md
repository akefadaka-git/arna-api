# ARNA Tenant Access — R1 Current-Main Reconciliation

**Assessment baseline**
- Current API main observed: `850da3cb152413f3983062f1174b55cd89b70945`
- Restoration candidate: `5a9d07e0c721e1cc0cf115e5a3c7c9277f9ba8cc`
- R1 reference PR head (not current-main validated): `96f024ec7748ce02c19fb44feb6079fdf1de75ac`

## Decision

PR #420 is a route/controller restoration slice, not the R1 access-control persistence contract. PR #414 contains the intended lifecycle and audit design, but its head is 115 commits ahead and 11 commits behind current main. Do not merge either branch as-is and do not treat their overlapping migrations as independently applicable.

The PR #420 migration `2026_12_20_000001_create_tenant_access_management_tables.php` and the R1 migration `2026_12_23_000001_create_tenant_access_persistence_tables.php` both create the same six logical tables with incompatible column names, lifecycle semantics, foreign keys, and uniqueness. A candidate must select one canonical schema and provide one clean-install migration history. Because neither candidate has been merged/deployed, consolidate the schema before release rather than shipping both create migrations or attempting a production repair migration.

## Canonical R1 persistence contract

Six tenant-owned tables:
- `tenant_groups`
- `tenant_group_memberships`
- `tenant_user_role_assignments`
- `tenant_group_role_assignments`
- `scoped_permission_assignments`
- `tenant_policy_assignments`

Required invariants:
1. Assignment actor, tenant, and membership authority are server-derived.
2. Tenant ownership is enforced by composite tenant-aware foreign keys, not only controller predicates.
3. Active assignments have a generated active key and database uniqueness backstop; revoked and expired rows remain historical.
4. Revocation is a state transition with required reason, authenticated actor, and timestamp. Regrant creates a new lifecycle row; it must not erase a prior revocation.
5. Assignment operations lock stable tenant/membership/group rows in one documented order and return a controlled 409 for duplicate active targets.
6. Permission evaluation resolves tenant-scoped role assignments from the tenant assignment ledger; legacy global RBAC pivots are not a tenant-assignment substitute.
7. Tenant membership and tenant active state are checked before tenant-scoped permissions. Cache invalidation occurs after commit.
8. Audit history is append-only and tenant-filtered before pagination.

## API surface

Base path: `/api/admin/tenant-access`. All endpoints require Sanctum authentication, password-change clearance, tenant membership, and `app.admin.access`; endpoint-specific permission checks are additional gates.

| Method | Path | Permission |
|---|---|---|
| GET | `/groups` | `platform.access.assignments.read` |
| POST | `/groups` | `platform.access.assignments.manage` |
| GET | `/groups/{groupId}` | `platform.access.assignments.read` |
| POST | `/groups/{groupId}/members` | `platform.access.assignments.manage` |
| DELETE | `/groups/{groupId}/members/{userId}` | `platform.access.assignments.manage` |
| POST | `/groups/{groupId}/roles` | `platform.access.assignments.manage` |
| DELETE | `/group-role-assignments/{assignmentId}` | `platform.access.assignments.manage` |
| DELETE | `/user-role-assignments/{assignmentId}` | `platform.access.assignments.manage` |
| POST | `/users/{userId}/roles` | `platform.access.assignments.manage` |
| POST | `/groups/{groupId}/permissions` | `platform.access.overrides.manage` |
| POST | `/users/{userId}/permissions` | `platform.access.overrides.manage` |
| DELETE | `/scoped-permission-assignments/{assignmentId}` | `platform.access.overrides.manage` |
| POST | `/policies/roles` | `platform.access.assignments.manage` |
| POST | `/policies/permissions` | `platform.access.overrides.manage` |
| DELETE | `/tenant-policy-assignments/{assignmentId}` | `platform.access.assignments.manage` |
| GET | `/roles`, `/roles/{roleId}` | `platform.access.assignments.read` |
| GET | `/permissions` | `platform.access.assignments.read` |
| GET | `/users`, `/users/{userId}`, `/users/{userId}/assignments` | `platform.access.assignments.read` |
| GET | `/audit-history` | `platform.access.audit.read` |

Every revoke request requires `{ "reason": string }` (5–1000 characters). Tenant identity must come from trusted request context (the current HTTP contract resolves it from `X-Tenant-ID` through tenant middleware); never accept tenant_id, assigned_by, or revoked_by as client authority.

## Registered permission identifiers

These exact stable slugs must exist in the canonical PermissionCatalogue and be seeded once:
- `platform.access.assignments.read`
- `platform.access.assignments.manage`
- `platform.access.overrides.manage`
- `platform.access.audit.read`

The app may not invent aliases or derive permissions from role labels. The backend permission catalogue and effective-access resolver are authoritative. The current-main review branch registers these four rows in PermissionCatalogue; it still requires explicit, tested grants for `super_admin`, `platform_admin`, and `tenant_admin` through the canonical role-permission seeder. A catalogue row alone does not authorize any role.

## Response and lifecycle contract

Use the existing ARNA JSON envelope:
- success: `{ success: true, data: T }`
- failure: `{ success: false, error: { code, message, ... } }`

Paginated list responses use Laravel pagination metadata inside `data`. Assignment records expose:
`id, tenant_id, status, assigned_at, assigned_by, reason, valid_from, valid_until, revoked_at, revoked_by, revocation_reason, expired_at`
where applicable. User/group/role/permission identifiers are numeric IDs; display labels are not authorization keys.

Effective access must distinguish grants by source (`user_role`, `group_role`, `tenant_policy`, `direct_permission`, `group_permission`) and preserve source assignment IDs so the UI can explain and revoke the actual grant. Audit records expose actor, action, target type/id, reason, before/after snapshots, and timestamp; do not synthesize audit history from current assignment rows.

## Merge blockers / required acceptance

- Replace the incompatible PR #420 schema with one canonical R1 migration; never run both create migrations.
- Port R1 models, assignment service, effective-access resolver, controller, route group, and permission catalogue as a coherent unit.
- Integrate tenant-aware permission resolution into User::hasRole/hasPermission and the canonical AuthorizationService; invalidate permission caches after commit.
- Add/retain MySQL tests for composite FK tenant mismatch, active uniqueness, lifecycle retention, all revocation paths, audit tenant isolation, cache invalidation, and independent-session duplicate grant races.
- Validate fresh MySQL migration first, then persistence/concurrency tests, focused HTTP tests, full PHPUnit, and security tests on one exact SHA.

## Current disposition

This file is a reconciliation contract, not evidence that the implementation has passed. The review branch currently contains the Finance lock-order correction and A4.1 diagnostic/time-budget corrections. R1 persistence/controller/auth integration remains an explicit implementation gate. No merge, production migration, or deployment is authorized.
