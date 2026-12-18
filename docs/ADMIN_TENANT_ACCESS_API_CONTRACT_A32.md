# ARNA Tenant Access Management API Contract — A3.2

**Status:** Frozen contract v1.0  
**Repository:** `akefadaka-git/arna-api`  
**Branch:** `feat/admin-scoped-assignment-groups-a31`  
**PR:** #382 (must remain draft until A4 evidence and independent review pass)  
**Parent baseline:** `b712e74f70cf5191b84cfc1bafc8e67a96c81d4c`

## 1. Purpose and authority model

This API provides tenant-scoped administration of access groups, tenant members, tenant roles, tenant permissions, and assignment policies. It is an administrative control plane, not a replacement RBAC engine. All effective authorization remains in the central `AuthorizationService`.

A tenant administrator can administer only the tenant resolved by trusted tenant context and only to the extent of their effective tenant-scoped permissions. A tenant administrator cannot grant authority they do not possess, cross tenant boundaries, modify platform-global role/permission definitions, or change platform-owner/super-admin authority.

## 2. Mandatory request pipeline

Every route in this contract runs in this order:

1. `auth:sanctum` — authenticate the caller and enforce revoked-token handling.
2. `RequirePasswordChange` — block access until mandatory credential change is complete.
3. `tenant.membership` — require an active membership in the already-resolved tenant context.
4. `auth.permission:app.admin.access` — require Admin application access.
5. Operation-specific permission middleware.
6. Controller-level tenant-scoped lookup and lifecycle-service authorization.

The resolved tenant is obtained only from `arna_tenant()`. Request body, query string, path, and headers are never accepted as an authority for `tenant_id`, `actor_id`, `assigned_by`, `granted_by`, audit identity, or approval identity.

## 3. Permission matrix

| Capability | Permission | Scope | Notes |
|---|---|---|---|
| Read access dashboard and tenant access inventory | `platform.access.assignments.read` | tenant | Read-only summaries and paginated resources |
| Read members, groups, roles, permissions and assignments | `platform.access.assignments.read` | tenant | All queries tenant-filtered; no global catalogue disclosure |
| Create/deactivate groups; add/revoke members | `platform.access.assignments.manage` | tenant | Lifecycle service is authoritative |
| Assign/revoke a role on a group | `platform.access.assignments.manage` | tenant | Active tenant role only; bounded effective window |
| Assign a role directly to a tenant user | `platform.access.assignments.manage` | tenant | Active tenant member and same-tenant role only |
| Apply a tenant-wide role policy | `platform.access.assignments.manage` | tenant | Active same-tenant role only |
| Grant a scoped permission to a user or group | `platform.access.overrides.manage` | tenant/resource | Permission must be active and tenant-scoped |
| Apply a tenant-wide permission policy | `platform.access.overrides.manage` | tenant | Active tenant permission only |
| Inspect access-assignment audit events | `platform.access.audit.read` | tenant | Read-only, sanitized metadata; no secrets |
| Revoke direct user-role assignment | Not exposed in v1.0 | — | Requires a transactional lifecycle-service revoke operation and cache/audit regression tests |
| Revoke direct scoped-permission assignment | Not exposed in v1.0 | — | Requires a transactional lifecycle-service revoke operation and cache/audit regression tests |
| Revoke tenant policy assignment | Not exposed in v1.0 | — | Requires a transactional lifecycle-service revoke operation and cache/audit regression tests |
| Create/edit/deactivate role or permission definitions | Not exposed in v1.0 | — | Definitions are governed catalog data; assignment management is distinct from catalogue administration |
| Platform/global role, permission, or user administration | Not exposed in tenant API | platform | Separate platform-owner control plane and approval policy |

The read and audit permission slugs must be provisioned through the existing authorization catalogue/seed process before their routes are enabled. They are not silently substituted with a broader manage permission.

## 4. HTTP route contract

Base path: `/api/admin/tenant-access`

| Method | Path | Permission | Purpose |
|---|---|---|---|
| GET | `/overview` | `platform.access.assignments.read` | Counts and effective access summary |
| GET | `/users` | `platform.access.assignments.read` | Search/paginate active tenant members |
| GET | `/users/{userId}` | `platform.access.assignments.read` | Tenant member profile and access summary |
| GET | `/users/{userId}/assignments` | `platform.access.assignments.read` | Direct and inherited tenant assignments |
| POST | `/users/{userId}/roles` | `platform.access.assignments.manage` | Assign tenant role |
| POST | `/users/{userId}/permissions` | `platform.access.overrides.manage` | Grant scoped permission |
| GET | `/groups` | `platform.access.assignments.read` | Search/paginate groups |
| POST | `/groups` | `platform.access.assignments.manage` | Create group |
| GET | `/groups/{groupId}` | `platform.access.assignments.read` | Group, members and assignments |
| PATCH | `/groups/{groupId}` | **NOT EXPOSED in v1.0** | Reserved path; group metadata updates are disabled until an audited lifecycle-service operation is implemented |
| DELETE | `/groups/{groupId}` | `platform.access.assignments.manage` | Deactivate group (soft-delete is a separate lifecycle action) |
| POST | `/groups/{groupId}/members` | `platform.access.assignments.manage` | Add active tenant member |
| DELETE | `/groups/{groupId}/members/{userId}` | `platform.access.assignments.manage` | Revoke group membership with reason |
| POST | `/groups/{groupId}/roles` | `platform.access.assignments.manage` | Assign tenant role with optional start/end |
| DELETE | `/group-role-assignments/{assignmentId}` | `platform.access.assignments.manage` | Revoke active group-role assignment |
| POST | `/groups/{groupId}/permissions` | `platform.access.overrides.manage` | Grant scoped permission |
| GET | `/roles` | `platform.access.assignments.read` | Tenant role catalogue and assignment counts |
| GET | `/roles/{roleId}` | `platform.access.assignments.read` | Role detail and tenant-scoped permission list |
| GET | `/permissions` | `platform.access.assignments.read` | Tenant-assignable permission catalogue |
| GET | `/permissions/{permissionId}` | `platform.access.assignments.read` | Permission metadata and application scope |
| POST | `/policies/roles` | `platform.access.assignments.manage` | Apply tenant role policy |
| POST | `/policies/permissions` | `platform.access.overrides.manage` | Apply tenant permission policy |
| GET | `/audit-events` | `platform.access.audit.read` | Paginated access audit trail |

Only routes backed by an implemented lifecycle-service operation may be activated. The PATCH `/groups/{groupId}` path is explicitly reserved and is not part of the v1.0 exposed API; no route or controller action is registered for it. Group metadata updates remain disabled until an audited lifecycle-service operation and cache invalidation tests are implemented. The three direct-assignment revoke operations also remain disabled until their service methods, audit semantics, and cache invalidation tests are implemented. This avoids a route contract that promises unsupported state transitions.

### User assignment summary semantics

`GET /users/{userId}/assignments` returns only currently effective assignments in the resolved tenant. Each role entry identifies its origin with `source_type` (`user`, `group`, `tenant_policy`, or `legacy_user_role`) and its `source_id`; each permission entry identifies `source_type` (`user`, `group`, `tenant_policy`, `role`, or `legacy_user`). Role-derived permissions include `role_id`. Expired, not-yet-effective, revoked, inactive, soft-deleted, cross-tenant, or non-tenant permissions are excluded. Group-derived entries require an active group membership and active, non-deleted group. Legacy user-role and user-permission pivots are included only when their tenant scope is provable.

## 5. Validation and data contract

- Positive integer route IDs; invalid formats fail before model lookup.
- Group name 2–160 chars; slug 2–100 chars, lowercase kebab-case, unique within resolved tenant.
- Optional description bounded to 2,000 chars.
- Reasons required for privileged grants/revocations; 10–1,000 chars after trimming.
- Assignment windows accept ISO-8601 datetimes; end must be later than start.
- Subject user must be active and an active member of the resolved tenant.
- Role must be active, tenant-scoped, owned by the resolved tenant, and contain no non-tenant permission.
- Permission must be active and tenant-scoped. v1.0 exposes tenant-wide scoped grants only; resource-scoped grants are deliberately disabled until a typed resource resolver can prove that the target resource belongs to the resolved tenant and application.
- Unknown and forbidden fields (including tenant/actor/grantor/audit fields) are rejected or ignored by explicit allow-list validation; never mass-assigned.
- Pagination is bounded to 1–100; search strings are length-bounded and wildcard-escaped.

## 6. Tenant isolation and information disclosure

- Every read query begins with the resolved tenant predicate; child rows are joined through tenant-scoped parent keys.
- Cross-tenant and soft-deleted resources return the same not-found behavior as absent resources.
- Never trust a route-bound Eloquent model until its tenant predicate has been applied.
- Never expose password hashes, tokens, MFA secrets, credential references, internal cache keys, or unfiltered audit payloads.
- Responses use the standard `{success:true,data:...}` envelope and `Cache-Control: private, no-store`.

## 7. Transaction, audit, cache, and concurrency invariants

- Mutations call `TenantGroupLifecycleService`; controllers do not duplicate write SQL or audit logic.
- Business mutation, audit event, and assignment lifecycle changes are atomic.
- A failed audit write rolls back the business mutation.
- Assignment changes dispatch tenant access invalidation after commit; no stale permission cache may survive a membership, group, role, or permission transition.
- Revoke operations lock the tenant-scoped assignment row and are idempotent only where explicitly specified; repeated revoke of a non-active assignment returns a validation conflict.
- No direct writes to permission pivots or assignment tables from HTTP controllers.

## 8. HTTP regression gates

Required tests: authentication, password-change gate, missing tenant context, inactive membership, missing Admin application permission, per-operation permission denial, tenant A/B isolation for user/group/role/permission/assignment IDs, soft-deleted group invisibility, validation and mass-assignment rejection, pagination/search bounds, response envelope and no-store headers, audit rollback, cache invalidation, and SQLite + MySQL 8.0 execution.

## 9. Release boundary

This contract is frozen as v1.0 for A3.2 implementation. Any semantic route or permission change requires a versioned contract revision and corresponding tests. PR #382 remains draft. No merge, production migration, deployment, Plesk action, or production data change is authorized by this work.
