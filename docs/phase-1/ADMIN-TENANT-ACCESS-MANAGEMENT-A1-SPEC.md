# Admin Tenant Access Management — A1 acceptance specification

## Purpose

Define the tenant-scoped administration API and its acceptance boundary. This is a separate platform capability and must not be folded into Communications Hub work.

## Authority and security invariants

- Resolve the tenant exclusively from the authenticated request's trusted tenant context. Never trust caller-supplied `tenant_id`, `actor_id`, or equivalent authority fields.
- Require authentication, an active account, active tenant membership, `app.admin.access`, and the appropriate assignment read/manage permission.
- Scope every user, group, role, permission, assignment, and child lookup by the resolved tenant.
- Return not-found for foreign-tenant identifiers when the caller is an authorized member of the resolved tenant; reject non-members through tenant-membership middleware.
- Record the authenticated actor, tenant, reason, and lifecycle timestamps for mutations.
- Reject assignment of inactive roles or roles containing inactive, deleted, application-scoped, or foreign-tenant permissions.
- Do not expose inactive permissions in role detail or permission counts.
- Search literal `%` and `_` characters as literal input, not SQL LIKE wildcards.
- Effective assignment summaries include active tenant-scoped user and group grants, active tenant role assignments, group-derived grants, and tenant policy assignments. Expired and revoked assignments are excluded.
- The legacy `user_has_permissions` pivot is not an authority source for tenant-scoped permissions. The `role_has_permissions` pivot remains the role-to-permission catalogue relation, but a tenant role only grants effective access through a valid active tenant membership and scoped role-assignment ledger.
- Group member detail/counts include only active users with active tenant membership and active group membership.

## Required API capabilities

1. List/create tenant groups; show tenant-scoped group details.
2. Add/revoke group memberships.
3. Assign/revoke group roles and assign group-scoped permissions.
4. Assign tenant roles and direct scoped permissions to users.
5. Apply tenant-wide role and permission policies.
6. List/search tenant users, roles, and permissions; show a tenant user's effective assignments.
7. Enforce tenant context, membership, account status, and permission denial consistently.
8. Expose a tenant-scoped assignment audit history with actor, reason, lifecycle and validity metadata.

## Persistence reconciliation

The donor migration `2026_12_20_000002_create_tenant_access_management_tables.php` is not to be replayed into the current API candidate: the candidate already has later canonical migrations and services for tenant groups, tenant memberships, `user_role_assignments`, `scoped_permission_assignments`, and `tenant_policy_assignments`. Reconcile against those existing schemas and preserve their validity, revocation, actor-attribution, and scoped authorization semantics. Do not create duplicate tables such as `tenant_user_role_assignments`, or replace the current `TenantAccessAssignmentService` / `TenantEffectiveAccessResolver` path with legacy direct SQL writes.

## Acceptance gates

- Preserve existing `AdminTenantAccessHttpTest` assertions and the four A1 donor tests; adapt fixtures to the current scoped-permission ledger rather than weakening runtime authorization.
- Add focused tests for tenant isolation, permission boundaries, lifecycle expiry/revocation, concurrency and literal wildcard search.
- Run targeted tests first, then the full PHPUnit suite on an exact SHA.
- Keep the reconciliation isolated on the shareholder/API staging branch until exact-SHA acceptance. Do not merge, deploy, run production migrations/seeders, or modify production data.
- Production migration rehearsal and Plesk deployment handoff remain user-controlled and outside this workstream.

## Phasing

- A1: Freeze this acceptance contract.
- A2: Reconcile canonical models, migrations, authorization middleware, tenant context, and audit conventions.
- A3: Implement or reconcile persistence and API handlers with narrow changes.
- A4: Run targeted acceptance and full-suite exact-SHA validation.
- A5: Prepare a migration rehearsal and deployment handoff; no production execution in this workstream.
