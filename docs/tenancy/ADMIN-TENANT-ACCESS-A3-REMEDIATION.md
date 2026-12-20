# Admin Tenant Access API — A3 Remediation Contract

**Status:** Draft implementation contract; no merge or deployment authority.  
**Baseline:** `main` at `5b00c3ab30152fa4212edf6cd86bc2fadafbdc4e`.  
**Failing acceptance source:** `tests/Feature/AdminTenantAccessHttpTest.php`.

## 1. Problem statement

The existing feature test exercises a tenant-scoped Administration API at `/api/admin/tenant-access`, but the baseline has no corresponding route group/controller, no `TenantGroup` model, and no group/access-assignment persistence schema. The test currently imports the missing model and expects tables that do not exist. This is an implementation gap, not a reason to weaken or skip the acceptance tests.

This remediation is deliberately separate from PR #395 (D01–D30 platform foundation) and from the broader access-control proposals in PRs #373 and #375. It must not import either branch wholesale or create a second competing authorization resolver.

## 2. Ownership and invariants

1. Tenant context is resolved by the existing `TenantContextService` and trusted tenant middleware. Request body `tenant_id`, `actor_id`, `created_by`, and similar fields never select authority.
2. Every query and mutation is constrained to the resolved tenant. Foreign tenant identifiers return 404 where existence would otherwise be disclosed.
3. Authentication, active-account checks, active tenant membership, and existing permission middleware remain authoritative. No new bypass or default administrator grant is introduced.
4. Role and permission records remain owned by the existing Authorization domain. This feature manages tenant-scoped assignments; it does not duplicate role/permission catalogues or alter the canonical resolver without a separately reviewed contract.
5. Group membership and group assignment records are tenant-owned, auditable, lifecycle-aware records. Revocation is a status transition, not destructive deletion.
6. Assignment summaries distinguish direct user, group, tenant-policy, role-derived, and legacy direct-user permission sources.
7. All responses containing tenant access data are private and non-cacheable (`private, no-store`).
8. Validation, transaction boundaries, actor attribution, effective dates, and reason/audit fields are enforced server-side.

## 3. Required API surface

Implement the paths and response envelopes exercised by `AdminTenantAccessHttpTest`:

- Groups: list, detail, create, update, and tenant-scoped group membership add/revoke.
- Group role assignments: create and revoke.
- Group permission assignments: create.
- Users: tenant-scoped list/search and detail.
- User role and permission assignments: create.
- User effective assignment summary: direct, group-inherited, tenant-policy, role-derived, and legacy permission sources.
- Tenant policy assignments: role and permission create operations.
- Roles and permissions: tenant-scoped list/search and detail, with inactive/foreign permissions excluded and literal `%`/`_` search behavior.
- Assignment lifecycle: reject inactive-permission roles; exclude expired and revoked inherited assignments.

Do not add endpoints not required by the accepted contract without documenting their authorization and data-ownership rationale.

## 4. Persistence and model contract

Before adding migrations, reconcile the existing schema and pivots. Add only missing tenant-scoped structures, with explicit tenant foreign keys/indexes and uniqueness constraints appropriate to active assignments:

- `tenant_groups` and `TenantGroup` model.
- `tenant_group_memberships` with status and joined/revoked lifecycle metadata.
- `tenant_group_role_assignments` with status, effective dates, actor, and reason.
- `tenant_user_role_assignments` with tenant scope, status, effective dates, actor, and reason.
- `scoped_permission_assignments` for user/group subjects and tenant scope.
- `tenant_policy_assignments` for tenant role/permission policy grants.

Names above are the test contract where the test explicitly asserts table names. Before creating a table, inspect the current migration history and existing equivalent structures; do not duplicate an existing canonical table. Use additive migrations and preserve existing assignment data. No production migration or seeding is authorized by this PR.

## 5. Acceptance gates

Keep `tests/Feature/AdminTenantAccessHttpTest.php` intact as the behavioral acceptance source. Required evidence:

- All tests in that file pass against SQLite and MySQL 8.0.32.
- Cross-tenant read/write isolation, caller-supplied authority-field rejection, and non-disclosure tests pass.
- Active membership and active-account checks deny access before management operations.
- Group membership, user/group role and permission assignments, policy assignments, effective summaries, revocation, expiry, and legacy compatibility pass.
- Role/permission search treats SQL wildcard characters literally and excludes inactive/foreign permissions.
- Private/no-store response headers are asserted.
- Clean-install migration, repeat migration/seed idempotence, and rollback safety are proven.
- Full PHPUnit and focused MySQL evidence must identify the exact tested commit SHA and publish inspectable JUnit artifacts.

No skip-list expansion, assertion weakening, fixture deletion, or broad catch-and-return workaround is acceptable.

## 6. Implementation sequence

1. A2 schema and authorization reconciliation against `main`, including every relevant migration, model, route middleware, and pivot.
2. Add only the missing additive schema and `TenantGroup` model/factory.
3. Implement tenant-scoped query/service layer and authorization policy using existing trusted tenant context and permission checks.
4. Add thin HTTP controller/routes and private response headers.
5. Run syntax/static checks locally in CI, then focused SQLite acceptance.
6. Run focused MySQL clean-install/idempotence and full PHPUnit after source review; fix failures one at a time.
7. Keep this PR draft until all exact-SHA gates and independent review pass.

## 7. Explicit exclusions

- No PR #395 changes, D01–D30 catalogue changes, or platform foundation edits.
- No replacement authorization engine and no wholesale cherry-pick from PR #373 or #375.
- No frontend work, merge, production migration, deployment, or production data mutation.
