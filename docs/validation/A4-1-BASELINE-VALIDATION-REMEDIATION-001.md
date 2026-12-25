# A4.1 Baseline Validation Remediation — 2026-12-23

## Purpose and isolation

This remediation is deliberately separate from Universal Dashboard Management Engine (UDME) W0. It addresses validation failures observed on the W0 candidate without changing the W0 implementation or weakening its acceptance criteria.

- Repository: `akefadaka-git/arna-api`
- Baseline branch: `main`
- Baseline SHA: `ba07789ab147ea3101a1be9f7351f6715b151602`
- W0 candidate SHA under investigation: `2e0c8420e3b10d22f629f4a02eaf00783e2c7889`
- Baseline relationship: W0 candidate is based directly on the recorded main SHA.
- Baseline comparison: `tests/Feature/AdminTenantAccessHttpTest.php` and `routes/api.php` have identical Git blob SHAs on baseline and W0 candidate. The expected `arna_core/src/Tenancy/Models/TenantGroup.php` path is absent on baseline.
- Scope: test/application baseline defects and CI validation reliability only. No production data, schema, permission, or deployment changes.

## Evidence inventory

### Tenant-access HTTP suite

The completed full PHPUnit run reported 14 failures and 2 errors in the tenant-access HTTP suite. Observed status mismatches include expected 200/201/400/403/404 responses receiving 404/405. Two errors report the missing class:

`MaaleArna\\Arna\\Core\\Tenancy\\Models\\TenantGroup`

The test file and route file are byte-identical at baseline and candidate. A recursive baseline tree inspection confirms that the tenant-access test imports `MaaleArna\\Arna\\Core\\Tenancy\\Models\\TenantGroup`, but no `TenantGroup` class exists anywhere in the baseline tree; the actual tenancy models live under `arna_core/src/Tenancy/Models` and include `Tenant.php` and `TenantMembership.php`. More importantly, the baseline `routes/api.php` contains no `/admin/tenant-access` route registration at all: its tenant-scoped group starts with the executive overview and launcher. The tenant-access HTTP tests therefore target an API surface absent from the recorded baseline. These are confirmed baseline implementation/test-contract gaps, not changes introduced by UDME. R1 must establish the intended owner/controller/service contract and then implement the missing tenant-access API surface plus canonical model/relationship as required; do not merely rewrite tests to expect 404/405 or weaken authorization.

### Skip policy

The feature-2 shard executed its tests without test failures/errors, but the shard gate failed because one skipped test was not covered by the current zero-entry allowlist. Feature-4 also reported a stale allowlist entry. The remediation must derive the allowlist from actual JUnit reports, remove stale entries, and require every permitted skip to have an exact test identifier, owner, reason, and expiry/review date. No blanket skip allowances and no suppression of JUnit skips.

### Loan shard timeouts

Loan-1 and Loan-2 each reached the configured 45-minute timeout (exit 124); JUnit output was empty and phase diagnostics recorded no completed phase. These are inconclusive executions, not passing tests or demonstrated functional regressions. The loan suite must be inventoried by test class/method and runtime, then divided into deterministic bounded shards with isolated MySQL schemas and independent JUnit/log/diagnostic artifacts. Do not simply raise the timeout ceiling or omit slow tests.

## Remediation work packages

### R1 — Tenant-access contract and baseline repair

1. Capture the full JUnit failure/error details and exact test method names.
2. Enumerate registered tenant-access routes from the baseline application and compare them with the paths/methods asserted by `AdminTenantAccessHttpTest`.
3. Baseline route inspection confirms no `/admin/tenant-access` route registrations. Identify the intended route/controller/service source of truth, then implement the missing routes and handlers according to the established authorization contract.
4. Baseline recursive tree inspection confirms no `TenantGroup` class exists anywhere. Establish the canonical ownership, persistence model, migration/schema, relationships and tenancy semantics before adding a model. The expected `Core\\Tenancy\\Models` namespace/path is not canonical in this repository; current tenancy models are under `MaaleArna\\Arna\\Core\\Tenancy\\Models` only if supported by an explicit PSR-4 mapping, otherwise align with actual `MaaleArna\\Arna\\Core\\Tenancy\\Models` mapping and `arna_core/src/Tenancy/Models` path.
5. Preserve tenant isolation, non-disclosure of foreign identifiers, permission checks, private/no-store response headers, and negative authorization cases.
6. Add focused tests for every corrected route and the missing-model resolution. Run the tenant-access suite on baseline-derived code and the remediation candidate.

Acceptance: all tenant-access tests pass on MySQL; no authorization assertion is removed or weakened; route/middleware and model ownership are documented.

### R2 — Skip allowlist reconciliation

1. Parse all completed shard JUnit XML files and enumerate skipped test identifiers and emitted reasons.
2. Compare actual skips against `.github/a4-1-skip-allowlist.txt`.
3. Remove stale allowlist entries and add an entry only where a skip is intentionally approved, with exact identifier, rationale, owner and review/expiry date.
4. Make the gate fail on missing JUnit, malformed JUnit, unexplained skips, duplicate entries, and stale entries.
5. Publish a consolidated skip inventory as an artifact and step summary.

Acceptance: zero unexplained skips; zero stale allowlist entries; every approved skip is individually traceable.

### R3 — Loan suite bounded sharding

1. Inventory Loan tests by class/method and baseline runtime; identify expensive setup, migrations, database locks and repeated full-suite bootstraps.
2. Assign deterministic, non-overlapping test subsets to shards. Ensure every Loan test is covered exactly once.
3. Give each shard an isolated MySQL database and explicit timeout derived from measured runtime with bounded headroom.
4. Emit phase markers before and after setup, migrations, each test class, and teardown. On timeout/failure, capture process list, InnoDB status, Laravel logs, PHPUnit output and partial JUnit.
5. Validate that empty/missing JUnit is a hard failure, not a pass.
6. Demonstrate repeatability with two consecutive exact-SHA successful matrix executions.

Acceptance: all Loan tests execute, no timeout, no missing/empty JUnit, no test omitted, and all artifacts carry the requested and checked-out SHA.

## Exact-SHA validation sequence

1. Run focused tenant-access MySQL tests and inspect JUnit.
2. Run skip-policy self-tests using representative valid, stale, missing, duplicate and unexplained skip fixtures.
3. Run every Loan shard independently, then the complete matrix.
4. Run the full API PHPUnit suite and focused MySQL acceptance matrix.
5. Run exact-SHA verification and security/authorization regression checks.
6. Compare remediation candidate against baseline and W0 candidate; verify the remediation diff contains no UDME files or unrelated product changes.
7. Publish consolidated evidence: exact SHA, workflow URL/run ID/state, job/shard result, JUnit case/failure/error/skip counts, artifact names, and diagnostics.
8. Only after all gates pass, reconcile UDME W0 closure. W1 remains blocked until that closure is explicitly established.

## Guardrails

- Separate remediation branch and PR; do not add these changes to UDME PR #413.
- Keep UDME API PR #413 and App PR #288 draft and unmerged.
- Do not merge, deploy, migrate production, alter production data, or grant permissions.
- Do not alter the UDME contract or catalogue disposition to accommodate unrelated failures.
- Do not treat skipped, timed-out, cancelled, missing-JUnit, or baseline-failing tests as passing evidence.
- Any change to tenant authorization semantics requires explicit contract evidence and must retain negative cross-tenant tests.

## Current disposition

This document records the baseline-referenced remediation plan and evidence classification. It does not claim that R1–R3 have been implemented or that validation gates have passed. W1 is blocked pending exact-SHA passing evidence for all three work packages.


## Additional baseline confirmation (recursive Git tree and route source)

- The recursive baseline tree contains no `TenantGroup.php` or any `TenantGroup` symbol path.
- Canonical tenancy model directory at baseline is `arna_core/src/Tenancy/Models`, containing `Tenant.php` and `TenantMembership.php`; tenant services/middleware are under `arna_core/src/Tenancy`.
- `routes/api.php` at baseline has no `/admin/tenant-access` route declarations. The route comment documents the generic tenant-scoped middleware but does not implement the tested tenant-access API.
- Therefore R1 is an API-surface implementation gap at baseline, not merely a stale test fixture. It must be treated as a separate product/security change with route/controller/service/model/schema review. Any schema or migration changes remain confined to disposable CI validation until separately authorized; no production migration is authorized by this remediation.


## R1 architecture reconciliation — baseline review

### Existing tenancy and authorization authorities

The baseline Composer PSR-4 map is explicit:

- `MaaleArna\\Arna\\Core\\` → `arna_core/src/`.
- Therefore the canonical location for a tenancy model is `arna_core/src/Tenancy/Models`, not a nested `Core/Tenancy` directory.
- Existing tenancy primitives are `Tenant`, `TenantMembership`, `TenantContextService`, `TenantContextMiddleware`, and `TenantMembershipMiddleware`.
- `TenantContextMiddleware` resolves an active tenant and clears stale singleton state. `TenantMembershipMiddleware` enforces active membership after authentication and context resolution.
- Existing RBAC authorities are `Role`, `Permission`, and `AuthorizationService`. Roles already carry `scope` and `tenant_id`; permissions carry `scope` and `tenant_id`.
- Existing legacy user-role and user-permission relations use `user_has_roles` and `user_has_permissions`. These pivots are not tenant-assignment ledgers: neither stores a tenant ID, lifecycle status, validity window, or revocation reason. They must not be repurposed as tenant-specific assignment records.
- The existing authorization service resolves permission checks against the trusted tenant context; tenant membership is a separate middleware responsibility. R1 must preserve this separation and must not trust a request-supplied `tenant_id` or actor identifier.

### Contract enumerated from the existing HTTP acceptance suite

The baseline test file contains 17 test methods. Its observable contract includes:

- Group collection/detail/create, group membership add/revoke, group role add/revoke, and group permission assignment.
- Tenant-scoped role and permission collection/detail/search.
- Direct user role and permission assignment; tenant policy role and permission assignment.
- Effective assignment readback combining direct-user, group, tenant-policy, role-derived and legacy direct-permission sources.
- Tenant user search across persisted Amharic and English name fields and email, restricted to active tenant members.
- Tenant context required (400), active membership required (403), permission required (403), and foreign tenant resources concealed as 404.
- Server-derived tenant and actor authority; request-supplied tenant/actor fields are ignored.
- Private/no-store response caching; inactive permissions, expired assignments, revoked assignments, suspended/revoked memberships and inactive users are excluded.
- Literal treatment of SQL LIKE wildcards in role/permission search.

The suite asserts the following persistence tables, none of which exists in the baseline migration tree: `tenant_groups`, `tenant_group_memberships`, `tenant_user_role_assignments`, `tenant_group_role_assignments`, `scoped_permission_assignments`, and `tenant_policy_assignments`. The recursive baseline tree also confirms that no migration creates these tables.

### R1 implementation gate

This review establishes that the acceptance suite describes a new tenant access-management subsystem, not a missing thin controller over existing persistence. The suite supplies endpoint behavior and several column-level assertions, but it does not define the complete schema contract (foreign-key/delete semantics, uniqueness and concurrency rules, audit retention, status transitions, assignment validity constraints, or how existing effective-permission resolution incorporates group and tenant-policy grants).

Those decisions are security- and data-model-significant. In particular, adding six new assignment tables and wiring group/policy grants into effective authorization without a canonical schema and lifecycle contract could create inconsistent revocation, duplicate grants, privilege inheritance or cache invalidation behavior. The legacy global pivots cannot safely stand in for tenant-specific ledgers.

**Disposition:** R1 contract reconciliation is complete; R1 implementation is not yet safe to claim or merge. The remaining implementation gate is an approved persistence/lifecycle contract for the six tenant-access records and explicit integration rules for effective authorization/cache invalidation. Once that contract is established, implementation can proceed on this baseline-derived branch with migrations, models, service/controller/routes and negative tenant-isolation tests. This is repository code only; it does not authorize running migrations against production. R2 and R3 remain independent work packages and are not prerequisites for developing R1, but all three must pass exact-SHA validation before W0 closure.


## R1.1–R1.3 implementation progress — 2026-12-23

**Working branch:** `fix/r1-lifecycle-audit-api-2026-12-23`  
**Working branch head at this note:** `bb5259d84909e829cbaebdacd46f4ca6a247981d`  
**PR #414:** remains open, draft, and unmerged.

This addendum supersedes the earlier implementation-readiness statement only as a progress record. It does not erase the original baseline findings or claim that the new implementation has passed validation.

### R1.1 — Assignment lifecycle API and audit history

Implemented in the working branch:

- Added tenant-scoped revocation endpoints for direct user-role assignments, scoped permission assignments (user and group subjects), and tenant-policy assignments. Existing group-membership and group-role revocation operations remain available.
- Every revocation requires a reason, is attributed to the authenticated actor, preserves the row, and uses the existing tenant-scoped assignment service.
- Added `GET /api/admin/tenant-access/audit-history`, protected by `platform.access.audit.read`.
- Audit history unions all six persistence tables, returns assignment type, subject/target identifiers, lifecycle state, assignment/revocation attribution and reasons, validity timestamps, and is tenant-filtered before pagination.
- Added HTTP coverage for revoking every assignment type, retaining revoked rows, audit filtering, private/no-store headers, audit permission denial, and cross-tenant history non-disclosure.

### R1.2 — Authorization and cache assurance

Implemented in the working branch:

- Tenant-scoped role checks now resolve tenant roles from the tenant assignment ledger; the legacy `user_has_roles` pivot is not treated as a tenant assignment ledger.
- Tenant-scoped permission checks require active tenant membership. Legacy direct user-permission pivots cannot independently authorize tenant permissions; eligible legacy rows are backfilled into the scoped assignment ledger. Tenant-bound application roles remain a separate application-role path; platform/global roles cannot grant tenant-owned permission rows.
- Tenant-ledger effective access is resolved outside the shared legacy permission cache. The legacy permission cache namespace was versioned to prevent reuse of pre-remediation decisions.
- Role and permission model lifecycle observers invalidate affected users' caches after commit when activation, deletion, scope, tenant, or application ownership changes.
- Tenant membership transitions now schedule user-cache invalidation after the membership state and its security event commit.
- Added regression tests for legacy-pivot isolation, tenant-ledger role resolution, active-membership requirements, deactivation behavior, and cache invalidation methods.

### R1.3 — MySQL constraints and concurrency assurance

Implemented in the working branch:

- Assignment creation now expires elapsed active rows before checking for an existing active row and returns HTTP 409 for a duplicate active target.
- Grant operations use concrete InnoDB locking reads on the stable tenant membership row; group and tenant assignment paths retain their parent-row locks. The active-key unique indexes remain the final database-level guard.
- Expanded MySQL-only constraint coverage for invalid lifecycle states, validity windows, revocation/expiry metadata, policy target shape, scoped permission type, and active-key uniqueness across assignment categories.
- Added a dedicated two-worker, independent-MySQL-session test for concurrent duplicate direct-role grants and wired it into Gate 2 with `pcntl`.

### Validation status and restrictions

The above describes repository changes only. **No ordered validation run has yet been started for this working branch.** The previously successful five-gate run on `d4766febb001eb9d1cae2d7782ffa314d37fab01` remains historical evidence and must not be represented as validation of these changes.

The next validation must run the ordered five-gate workflow from Gate 1 on the final exact SHA after R1.1–R1.3 implementation review. Inspect all five jobs, JUnit reports, skip reasons, MySQL concurrency output, and diagnostics. PR #414 remains draft/unmerged; no production migrations, data changes, permission grants, or deployment are authorized.


### Permission catalogue and seeded administrator integration — follow-up

The final integration review identified that the new route permission slugs also needed to be present in the canonical permission catalogue. The working branch now adds:

- `platform.access.assignments.read`
- `platform.access.assignments.manage`
- `platform.access.overrides.manage`
- `platform.access.audit.read`

The existing `scope:tenant` role grants provide these permissions to `platform_admin` and `tenant_admin`; the `super_admin` wildcard grant also includes them. `ArnaBaselineSeederTest` now asserts the catalogue rows and all three seeded role grants.

Authorization boundary clarification for the shared permission catalogue:

- Tenant-scoped role grants continue to come from the tenant assignment ledger.
- Tenant-bound application roles may grant tenant permissions only when bound to the resolved tenant.
- Platform/global roles may grant shared tenant-catalogue permission rows (`scope=tenant`, `tenant_id=NULL`) only for a user with active membership in the resolved tenant; they cannot grant a tenant-owned permission row.
- Legacy direct user-permission pivots are not an authorization source for tenant permissions. A forward-only migration backfills tenant-owned grants only to their owning tenant and shared-catalogue grants only when the user has exactly one active tenant membership; ambiguous multi-tenant rows remain ungranted.
- Scoped direct-permission assignments may reference shared tenant-catalogue permissions or same-tenant-owned permissions; the assignment service rejects foreign-owned permissions and the effective resolver filters to shared or matching-tenant rows. Tenant-policy permission assignments remain tenant-owned and use tenant-aware foreign keys.

The earlier push/PR workflow pair on SHA `bd01093f84f0647ba48f6758fbb90d4ca26ff7f4` predates this permission-catalogue and authorization-policy follow-up. Those runs are superseded and must not be used as final R1 validation evidence. The final ordered five-gate run must use the updated candidate SHA.


### Final authorization-boundary follow-up — 2026-12-23

Working branch head at this note: `e3f2ae6c1a879c65fa611d9b601398530c3d7d75`.

- Added an explicit active-tenant check alongside active tenant membership for tenant-scoped direct, application-role, platform-role, and ledger-derived permission decisions.
- Platform/global legacy roles can grant only shared tenant-catalogue permissions (`scope=tenant`, `tenant_id=NULL`) and only within a tenant where the user has active membership. They cannot grant tenant-owned permission rows.
- Tenant-bound application roles remain limited to the same tenant. Tenant-scoped roles continue to resolve only from the tenant assignment ledger.
- Legacy direct user-permission pivots no longer participate in effective tenant access. Shared catalogue direct grants become effective only after an explicit tenant-scoped ledger assignment; ambiguous legacy multi-tenant grants are skipped by backfill.
- `User::hasRole()` and `User::hasPermission()`, Executive Overview widget authorization, and People identity management now use the canonical tenant-aware boundary or the tenant effective-access resolver.
- The four API permissions are seeded and granted through the existing role-scope grant policy; the MySQL baseline seeder test asserts those grants.

The ordered workflow runs triggered for earlier candidate SHAs, including `15e323b80d651d64a8c6c7968d59f635ad3690b9`, predate this final authorization-boundary follow-up and are superseded. Final validation must use the updated PR head after this addendum commit.


### Seeded-permission validation added to Gate 2 — 2026-12-23

The ordered workflow now runs `ArnaBaselineSeederTest` on disposable MySQL 8.0.32 before the persistence-constraint/concurrency tests, uploads a separate JUnit artifact, and resets the schema before the constraint suite. This verifies that the four tenant-access permissions are not merely present in the catalogue but are actually granted to the intended seeded administrator roles. The seeder test runs on MySQL rather than being silently skipped by the SQLite full-regression configuration.

The workflow change is part of the final candidate after the authorization-boundary follow-up; all runs on earlier SHAs remain superseded.
