# R1-A Tenant Access Persistence and Lifecycle Contract

**Status:** Approved implementation baseline — repository work only  
**Date:** 2026-12-23  
**Repository baseline:** `ba07789ab147ea3101a1be9f7351f6715b151602`  
**Remediation PR:** #414  
**Scope:** Six tenant-owned persistence tables and the access-resolution contract. This document does not authorize production migration, data mutation, permission grants, merge, or deployment.

## 1. Authority and separation

1. The six tables in this contract are the authoritative persistence for tenant-specific groups, assignments, and tenant policies.
2. Existing `roles`, `permissions`, and `role_has_permissions` remain the role/permission catalogue and role-to-permission relation.
3. Existing `user_has_roles` and `user_has_permissions` remain unchanged legacy relations. They are not tenant assignment ledgers, and legacy direct user-permission pivots are not an effective tenant-permission source. Legacy application/global role paths remain separately scoped.
4. Tenant-specific role grants are stored only in `tenant_user_role_assignments` and `tenant_group_role_assignments`; tenant-specific direct/group permission grants are stored in `scoped_permission_assignments`; tenant defaults/policies are stored in `tenant_policy_assignments`.
5. Tenant and actor identity are derived only from the authenticated request, resolved `TenantContextService`, and authenticated user. Request body `tenant_id`, `actor_id`, `created_by`, and equivalent authority fields are ignored.
6. Canonical model namespace/path is `MaaleArna\\Arna\\Core\\Tenancy\\Models` / `arna_core/src/Tenancy/Models`.

## 2. Common lifecycle contract

- All six tables have an immutable numeric primary key, `tenant_id`, timestamps, and tenant-scoped uniqueness/indexes appropriate to their subject and target.
- Every tenant-owned relationship is constrained by a composite tenant-aware foreign key wherever the referenced table supports it. A child row may never point to a group, user membership, or role owned by a different tenant. `scoped_permission_assignments` may reference a shared catalogue permission (`permissions.tenant_id IS NULL`) or a permission owned by the same tenant; tenant-owned foreign permissions are rejected by the assignment service and excluded by the effective-access resolver.
- Assignment records use `status` with the values `active`, `revoked`, and `expired`. Expiry is a persisted lifecycle transition performed transactionally before a replacement grant; `expired_at` records that transition. Only active rows with `valid_from <= now` and (`valid_until IS NULL OR valid_until > now`) are effective.
- Assignment creation records `assigned_at`, `assigned_by`, and a non-empty `reason`. Group-membership `reason` is nullable only for compatibility with historical fixture/import rows; the tenant-access API supplies a server-generated reason when a caller omits one. Revocation is a state transition, not a delete: it records `revoked_at`, `revoked_by`, and `revocation_reason`. Historical rows remain queryable to authorized audit readers.
- `valid_from` defaults to assignment time; `valid_until` is nullable and must be later than `valid_from`. Expired and revoked rows never contribute to effective access.
- Re-adding an assignment must not erase its prior revocation or expiry evidence. The persistence layer must allow multiple historical rows while enforcing at most one row in the active lifecycle state for a tenant/subject/target tuple. On MySQL 8, use a nullable generated active-key column (1 for active, NULL otherwise) with a unique index over tenant, subject, target, and active key; confirm exact generated-column support in the project's test MySQL version before migration implementation.
- Foreign keys for tenant-owned resource relationships use restrictive deletion semantics; tenant groups and assignment history are not cascade-deleted. User/actor references use nullable attribution where account deletion policy requires it, preserving the historical row and reason.
- Mutations execute transactionally. Concurrent duplicate active assignment attempts must resolve to one active record or return a conflict; they must not create duplicate effective grants.
- API responses containing tenant access data set `Cache-Control: private, no-store`. Authorization cache entries must be invalidated for affected users after assignment, membership, group-role, scoped-permission, tenant-policy, role activation, or permission activation changes. Until a proven invalidation integration exists, tenant-access effective reads must bypass shared authorization caches.

## 3. Table contracts

### 3.1 `tenant_groups`

Tenant-owned group catalogue.

Required columns:
- `id`, `tenant_id`
- `name` (required), `slug` (required)
- `is_active` (boolean, default true)
- `created_by`, `updated_by` (nullable actor references)
- `created_at`, `updated_at`, optional `deleted_at` only if the implementation consistently excludes soft-deleted groups

Constraints:
- Unique `(tenant_id, slug)`.
- Unique `(tenant_id, id)` to support composite tenant-aware child foreign keys.
- Group reads and writes are always scoped by the resolved tenant. A foreign group ID is concealed as 404.
- Group deactivation/deletion does not erase memberships or assignment history; inactive groups contribute no effective grants.

### 3.2 `tenant_group_memberships`

Membership history between a tenant group and a user who is an active member of that same tenant.

Required columns:
- `id`, `tenant_id`, `group_id`, `user_id`
- `status` (`active`, `revoked`, or `expired`)
- `assigned_at`, `assigned_by`, compatibility `joined_at`
- `valid_from`, `valid_until`
- `revoked_at`, `revoked_by`, `revocation_reason`, `expired_at`
- `created_at`, `updated_at`

Constraints and semantics:
- Composite tenant-aware foreign keys to group `(tenant_id,id)` and tenant membership `(tenant_id,user_id)`.
- Only an active, non-suspended tenant member with an active user account can be added to a group.
- At most one active, currently valid membership per `(tenant_id, group_id, user_id)`; retain revoked/expired history.
- Revoking tenant membership or deactivating a user/group immediately removes inherited group grants from effective access, even if a group-membership row remains active.

### 3.3 `tenant_user_role_assignments`

Direct tenant-scoped role grants to a tenant member.

Required columns:
- `id`, `tenant_id`, `user_id`, `role_id`
- `status`, `assigned_at`, `assigned_by`, `reason`
- `valid_from`, `valid_until`
- `revoked_at`, `revoked_by`, `revocation_reason`
- timestamps

Constraints and semantics:
- Composite tenant-aware foreign keys to `tenant_memberships(tenant_id,user_id)` and `roles(tenant_id,id)` (or equivalent verified unique keys).
- The role must have `scope='tenant'`, matching `tenant_id`, be active, and not be soft-deleted.
- A role containing any inactive/soft-deleted permission is not assignable. Role detail may still be read, but inactive permissions are omitted and do not count.
- One active assignment per tenant/user/role; preserve revoked and expired history.

### 3.4 `tenant_group_role_assignments`

Role grants inherited by active members of a tenant group.

Required columns:
- `id`, `tenant_id`, `group_id`, `role_id`
- `status`, `assigned_at`, `assigned_by`, `reason`
- `valid_from`, `valid_until`
- `revoked_at`, `revoked_by`, `revocation_reason`
- timestamps

Constraints and semantics:
- Composite tenant-aware foreign keys to `tenant_groups(tenant_id,id)` and tenant-scoped `roles(tenant_id,id)`.
- The role eligibility rules in §3.3 also apply.
- One active assignment per tenant/group/role; preserve history.
- Group role grants are effective only while the group, group membership, tenant membership, user, assignment, role, and all role permissions are active and valid.

### 3.5 `scoped_permission_assignments`

Direct permission grants to a user or group within a tenant.

Required columns:
- `id`, `tenant_id`
- `subject_type` (closed enum/string allowlist: `user`, `group`)
- `subject_id`
- `permission_id`
- `scope_type` (must be `tenant` for this subsystem)
- `status`, `assigned_at`, `assigned_by`, `reason`
- `valid_from`, `valid_until`
- `revoked_at`, `revoked_by`, `revocation_reason`
- timestamps

Constraints and semantics:
- Permission must have `scope='tenant'`, be active, and not be soft-deleted. A shared catalogue permission (`tenant_id IS NULL`) may be assigned within a tenant; a tenant-owned permission must have `tenant_id` equal to the assignment tenant. The assignment table references `permissions.id` directly because shared catalogue rows do not carry a tenant owner; the assignment service enforces ownership and the resolver independently filters to shared or matching-tenant permissions.
- Because `subject_id` is polymorphic, enforce tenant ownership in the service transaction: a user subject must have an active tenant membership; a group subject must belong to the resolved tenant. Do not accept arbitrary morph classes.
- One active assignment per tenant/subject type/subject ID/permission/scope; preserve history.
- User and group permission grants are independent of role grants and are labelled by source in effective assignment readback.

### 3.6 `tenant_policy_assignments`

Tenant-wide policy grants to every eligible active member of the tenant.

Required columns:
- `id`, `tenant_id`
- `assignment_type` (closed allowlist: `role`, `permission`)
- `role_id` nullable, `permission_id` nullable; exactly one is populated and must match `assignment_type`
- `status`, `assigned_at`, `assigned_by`, `reason`
- `valid_from`, `valid_until`
- `revoked_at`, `revoked_by`, `revocation_reason`
- timestamps

Constraints and semantics:
- Composite tenant-aware foreign keys to tenant-scoped role/permission records.
- A role policy must reference an active tenant-scoped role owned by the same tenant; a permission policy must reference an active tenant-scoped permission owned by the same tenant.
- One active policy assignment per tenant/type/target; preserve history.
- Tenant policy cannot grant platform/global/application permissions or cross tenant boundaries.

## 4. Effective access resolution

For a target user in the resolved tenant, the explainable effective assignment readback is the union of:

1. Direct tenant role assignments (`source_type=user`).
2. Roles from active group memberships and active group-role assignments (`source_type=group`).
3. Active tenant policy role assignments (`source_type=tenant_policy`).
4. Active permissions derived from each eligible role's `role_has_permissions` relation (`source_type=role`, retaining the originating `role_id`).
5. Direct user and group scoped permission assignments (`source_type=user` / `group`).
6. Active tenant policy permission assignments (`source_type=tenant_policy`).
7. No legacy direct-pivot source. Eligible legacy direct permission rows are copied into `scoped_permission_assignments` by a forward-only backfill. Tenant-owned permissions are scoped only to their owning tenant. Shared catalogue permissions are backfilled only when the user has exactly one active tenant membership; ambiguous multi-tenant grants are skipped. Legacy pivots remain intact for audit/history but cannot independently authorize tenant access.

The resolver must:
- Require a resolved tenant and active tenant membership before returning tenant-effective access.
- Exclude inactive users, inactive/soft-deleted tenants, suspended/revoked tenant memberships, inactive groups, revoked/expired assignments, inactive/soft-deleted roles, and inactive/soft-deleted permissions.
- Never infer tenant authority from a request payload, query parameter, or user-controlled assignment field.
- Deduplicate effective permission IDs while preserving all contributing source records for explainability/audit.
- Never allow tenant grants to override platform-level deny/guard conditions or grant a permission whose scope/tenant does not match.
- Use a dedicated tenant-access resolver integrated with the existing authorization authority; do not silently reinterpret global RBAC pivots as tenant assignments.

## 5. API and audit requirements

- Middleware order: authentication, trusted tenant context resolution, active tenant membership, then tenant-access permission checks.
- Required access permissions remain explicit: `app.admin.access`, `platform.access.assignments.read`, `platform.access.assignments.manage`, `platform.access.overrides.manage`, and `platform.access.audit.read` according to operation.
- Foreign tenant resource IDs return 404; missing tenant context returns 400; inactive/non-member callers return 403; authenticated members lacking the required permission return 403.
- Tenant user search includes only active users with active membership in the resolved tenant; searches persisted Amharic/English name fields and email. SQL LIKE metacharacters `%` and `_` are escaped and treated literally.
- Responses use the standard success/error envelope and `private, no-store` cache policy.
- Actor attribution always uses the authenticated user ID. Client-supplied tenant/actor/creator fields are ignored.
- Revocation requires a non-empty reason. No assignment row is hard-deleted through the tenant-access API.

## 6. Implementation and validation order

1. Implement migrations and model relationships with MySQL-compatible tenant-aware constraints and active-row uniqueness; verify against the repository's supported MySQL version.
2. Add tenant-access persistence/service layer and transactional lifecycle operations.
3. Add the dedicated effective-access resolver and cache invalidation integration.
4. Add controllers/routes with trusted middleware ordering and explicit per-operation permissions.
5. Preserve and satisfy all existing tenant-access acceptance assertions; add negative cross-tenant, expired/revoked, inactive subject, concurrency, cache and audit tests.
6. Run focused MySQL tenant-access tests, inspect JUnit and diagnostics, then proceed to the broader API validation gates.

This contract is the approved R1 implementation baseline. Any deviation affecting tenant boundaries, grant inheritance, revocation history, or authorization cache semantics requires a documented design change and explicit owner approval. Production migration/deployment remains separately unauthorized.
