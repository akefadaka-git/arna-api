# Admin Tenant Access Management — A1 acceptance specification

## Purpose
Implement the tenant-scoped administration API already described by `tests/Feature/AdminTenantAccessHttpTest.php`. This is a separate pre-existing platform capability gap; it is not part of Communications Hub and must not be folded into PR #392.

## Authority and security invariants
- Resolve the tenant exclusively from the authenticated request's tenant context. Never trust caller-supplied `tenant_id`, `actor_id`, or equivalent authority fields.
- Require authentication, an active account, active tenant membership, `app.admin.access`, and the appropriate assignment read/manage permission.
- Scope every user, group, role, permission, assignment, and child lookup by the resolved tenant.
- Return not-found for foreign-tenant identifiers to avoid disclosing their existence.
- Record the authenticated actor, tenant, reason, and lifecycle timestamps for mutations.
- Reject assignment of inactive roles or roles containing inactive permissions.
- Do not expose inactive permissions in role detail or permission counts.
- Search literal `%` and `_` characters as literal input, not SQL LIKE wildcards.
- Effective assignment summaries must include direct user, group-inherited, tenant-policy, role-derived, and legacy direct-user permissions; exclude expired/revoked assignments.
- Group member detail/counts include only active users with active tenant membership and active group membership.

## Required API capabilities
1. List/create tenant groups; show tenant-scoped group details.
2. Add/revoke group memberships.
3. Assign/revoke group roles and assign group-scoped permissions.
4. Assign tenant roles and direct scoped permissions to users.
5. Apply tenant-wide role and permission policies.
6. List/search tenant users, roles, and permissions; show a tenant user's effective assignments.
7. Enforce tenant context, membership, account status, and permission denial consistently.

## Persistence contract
Use tenant-keyed tables with foreign keys, indexes, uniqueness constraints, lifecycle status, actor attribution, reason, effective start/end timestamps, and created/updated timestamps. Proposed entities are tenant groups, group memberships, user role assignments, group role assignments, scoped permission assignments, and tenant policy assignments. Final schema must be reconciled against existing migrations before implementation; do not duplicate an existing canonical table.

## Acceptance gates
- Preserve all existing assertions in `AdminTenantAccessHttpTest`; do not skip, weaken, or rewrite tests to hide failures.
- Add focused unit/feature tests for tenant isolation, permission boundaries, lifecycle expiry/revocation, and literal wildcard search.
- Run targeted tests first, then the full PHPUnit suite on an exact SHA.
- Keep this work on `feat/admin-tenant-access-management`, separate from Communications Hub PR #392.
- No merge, production migration, deployment, or live permission changes without explicit authorization.

## Phasing
- A1: Freeze this acceptance contract.
- A2: Reconcile canonical models, migrations, authorization middleware, tenant context, and audit conventions.
- A3: Implement persistence and API handlers with narrow changes.
- A4: Run targeted acceptance and full-suite exact-SHA validation.
- A5: Prepare a staging/production migration rehearsal and deployment handoff; no production execution in this workstream.
