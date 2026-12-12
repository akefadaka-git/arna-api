# ARNA Dashboard A3-W0/W1 Implementation Freeze — API

**Status:** A3-W0 implementation in progress / A3-W1 not started  
**Lifecycle:** A2 closed for repository/source audit. A3-W0/W1 are prepared only.  
**Base:** `main` at `57e8e16192fd1fa925ed94c3f0add1ac18b442fc`  
**Branch:** `feat/dashboard-a3-w0-w1-api-2026-12-13-r2`  
**Scope:** API contract, registry/composition runtime, read-only widget provider boundary, authorization/scope enforcement and API verification.  
**Out of scope:** merging, production deployment, production migrations/seeding, granting permissions, altering existing domain behavior, and porting the legacy dashboard branch wholesale.

## 1. Frozen sequencing

### A3-W0 — contract and metadata foundation
1. Define a versioned dashboard-family manifest schema and validation rules.
2. Define widget metadata: stable ID, family, provider key, audience, permission, tenant/entity/currency scope, freshness, cache class, empty/unavailable behavior and lineage.
3. Define registry and composition response contracts, versioning and deterministic error semantics.
4. Define provider contract as read-only; providers cannot write domain state or bypass domain services/policies.
5. Freeze API response envelope and compatibility policy before adding routes.

### A3-W1 — shared runtime
1. Implement the family registry and composition engine behind isolated service boundaries.
2. Add read-only provider registry/adapters; no domain-specific provider is enabled by default.
3. Add registry/composition endpoints only after W0 schema and authorization contract tests pass.
4. Keep existing Executive Overview and Admin overview routes compatible; no silent route replacement.
5. Emit freshness, lineage, partial/unavailable and authorization metadata without leaking private records.

## 2. Non-negotiable invariants
- API authorization and policies are authoritative; frontend visibility is not authorization.
- Enforce authorization per widget, not only at family/route level.
- Resolve tenant and legal-entity scope from authenticated context and domain policy; never trust client-supplied scope as authority.
- No implicit cross-tenant, cross-entity or cross-currency aggregation.
- No fabricated zero values for missing, inaccessible, stale or unavailable data.
- Missing providers and unknown family IDs return deterministic, non-sensitive outcomes.
- Private dashboard responses use `Cache-Control: private, no-store`; no shared/public cache.
- Cache entries, if any are introduced later, must be scope-keyed and invalidated/re-authorized on permission changes. W1 should default to no caching.
- Read paths must not mutate source-domain records, counters, approvals or audit-sensitive business state.
- Ethiopian calendar and Amharic-first presentation metadata must remain representable; API values remain typed and locale-neutral where appropriate.

## 3. API exact-SHA verification gates
Every run MUST bind to one immutable commit:
- Workflow input `target_sha` is mandatory for manual dispatch.
- Checkout the exact target SHA, then assert `git rev-parse HEAD == target_sha`.
- Record expected SHA, event SHA, checked-out SHA, workflow/run ID and test environment in evidence.
- A run on a different SHA is not evidence for the candidate.
- After any push, all required checks must be green on the new head SHA; previous-SHA success does not carry forward.
- Inspect all jobs and steps, including skipped/cancelled steps and test skip reasons. A green aggregate with unexplained required-test skips is not sufficient.

Required gates for each W0/W1 candidate SHA:
1. PHP syntax/static validation and locked Composer dependency validation.
2. Full PHPUnit suite.
3. Clean-install migration regression on disposable MySQL 8.0.32, including migration discovery/order and intended seeding sequence.
4. Fresh migration + seed regression, including idempotency/reconciliation and fail-closed behavior.
5. API route/contract tests: registry, unknown family, unsupported schema version, composition, malformed manifest and provider missing/unavailable states.
6. Widget-level authorization tests: audience allow/deny, permission revocation, forbidden metadata/data non-disclosure.
7. Tenant isolation tests for all provider execution paths.
8. Legal-entity and currency scope tests; prove no implicit consolidation.
9. Cache/no-store and stale-permission-revocation tests.
10. Read-only provider tests proving no source-domain writes.
11. Regression tests for existing Executive Overview and Admin platform overview contracts.
12. Security and dependency checks required by repository policy.

A gate is accepted only when the run conclusion is success, every required job is successful, no required step is skipped, test skips are individually understood and accepted, and evidence explicitly records the candidate SHA.

## 4. W0/W1 acceptance criteria
- Manifest schema is versioned, machine-validated and rejects invalid or ambiguous definitions.
- Family registry is deterministic and does not infer authorization from family visibility.
- Composition engine evaluates each widget independently and returns typed status/freshness/lineage.
- Provider boundary is read-only and scoped; no cross-domain aggregation is implicit.
- Error and unavailable states do not expose internal exception messages, SQL, identifiers or private data.
- All required exact-SHA gates above pass on the same candidate commit.
- No implementation is considered complete solely because docs or branch creation exist.

## 5. Branch and merge discipline
- API implementation starts only on this branch, or a replacement branch explicitly rebased from a newly confirmed `main` SHA.
- Keep W0 and W1 commits separable and reviewable; W1 runtime work depends on accepted W0 contract.
- Do not merge this branch or create a production release without separate explicit authorization.
- Do not cherry-pick/rebase the legacy `feat/dashboard-a3-registry-composition` branch wholesale: it diverges (51 commits ahead / 314 behind the audited API main) and requires selective source review.
- Do not modify production data, migrations or permission grants as part of this freeze.

## 6. Baseline evidence
- A2 source audit: `docs/dashboard/ARNA-DASHBOARD-A1-A2-REPOSITORY-AUDIT-2026-12-12.md`.
- Dashboard implementation plan: `docs/dashboard/ARNA-DASHBOARD-MASTER-IMPLEMENTATION-PLAN-001-v1.0.0.md`.
- API A2 documentation head before this branch: `367f7f63c7ce9af049cc546f4901dacb74c46a2c`.
- API current-main base used for this isolated branch: `e8e4c4a68b3e67c9f4bf2dfb4bfdde214cc39f2f`.
- CI reference on the A2 documentation head: runs `49016327731`, `49016327678`, `49016327705`, `49016327718` all succeeded. These runs validate the baseline, not future A3 code.


## 7. W0 implementation checkpoint
- JSON Schema: `arna_core/src/Dashboard/Contracts/dashboard-family-manifest-v1.schema.json`.
- Pure PHP validator: `arna_core/src/Dashboard/Contracts/DashboardFamilyManifestValidator.php`.
- Focused tests: `tests/Unit/Dashboard/DashboardFamilyManifestValidatorTest.php`.
- Candidate head: `13659d4662b1b0797c33fd4dad0d2590ad86b2bb`.
- Draft PR: https://github.com/akefadaka-git/arna-api/pull/325.
- The earlier branch/PR #324 is superseded because API main advanced to `57e8e16192fd1fa925ed94c3f0add1ac18b442fc`; no merge is requested.
- Exact-SHA CI is running against the current-main candidate. W0 is not accepted until those checks and the focused test suite are inspected.
