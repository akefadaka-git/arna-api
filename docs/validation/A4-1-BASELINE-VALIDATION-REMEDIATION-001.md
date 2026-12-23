# A4.1 Baseline Validation Remediation — 2026-12-23

## Purpose and isolation

This remediation is deliberately separate from Universal Dashboard Management Engine (UDME) W0. It addresses validation failures observed on the W0 candidate without changing the W0 implementation or weakening its acceptance criteria.

- Repository: `akefadaka-git/arna-api`
- Baseline branch: `main`
- Baseline SHA: `ba07789ab147ea3101a1be9f7351f6715b151602`
- W0 candidate SHA under investigation: `2e0c8420e3b10d22f629f4a02eaf00783e2c7889`
- Baseline relationship: W0 candidate is based directly on the recorded main SHA.
- Baseline comparison: `tests/Feature/AdminTenantAccessHttpTest.php` and `routes/api.php` have identical Git blob SHAs on baseline and W0 candidate. The expected `arna_core/src/Core/Tenancy/Models/TenantGroup.php` path is absent on baseline.
- Scope: test/application baseline defects and CI validation reliability only. No production data, schema, permission, or deployment changes.

## Evidence inventory

### Tenant-access HTTP suite

The completed full PHPUnit run reported 14 failures and 2 errors in the tenant-access HTTP suite. Observed status mismatches include expected 200/201/400/403/404 responses receiving 404/405. Two errors report the missing class:

`MaaleArna\\Arna\\Core\\Tenancy\\Models\\TenantGroup`

The test file and route file are byte-identical at baseline and candidate. These failures therefore cannot be attributed to the UDME changes. The missing model path on baseline is an independent pre-existing defect. The route contract and actual registered routes must be reconciled before changing either tests or implementation; do not make assertions pass by weakening authorization or changing expected status codes without a contract decision.

### Skip policy

The feature-2 shard executed its tests without test failures/errors, but the shard gate failed because one skipped test was not covered by the current zero-entry allowlist. Feature-4 also reported a stale allowlist entry. The remediation must derive the allowlist from actual JUnit reports, remove stale entries, and require every permitted skip to have an exact test identifier, owner, reason, and expiry/review date. No blanket skip allowances and no suppression of JUnit skips.

### Loan shard timeouts

Loan-1 and Loan-2 each reached the configured 45-minute timeout (exit 124); JUnit output was empty and phase diagnostics recorded no completed phase. These are inconclusive executions, not passing tests or demonstrated functional regressions. The loan suite must be inventoried by test class/method and runtime, then divided into deterministic bounded shards with isolated MySQL schemas and independent JUnit/log/diagnostic artifacts. Do not simply raise the timeout ceiling or omit slow tests.

## Remediation work packages

### R1 — Tenant-access contract and baseline repair

1. Capture the full JUnit failure/error details and exact test method names.
2. Enumerate registered tenant-access routes from the baseline application and compare them with the paths/methods asserted by `AdminTenantAccessHttpTest`.
3. Trace each 404/405 to route registration, prefix/middleware, or test expectation; document the intended contract before editing.
4. Resolve the missing `TenantGroup` class against the canonical tenancy model location and PSR-4 namespace. If the domain intentionally uses a different model, update the tests to the canonical model only after confirming the relationship and tenant scoping.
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
