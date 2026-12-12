# ARNA Dashboard A3-W1 Work Packages and Exact-SHA Acceptance Plan — API

**Status:** W1 plan established; implementation not yet started.  
**Branch:** `feat/dashboard-a3-w0-w1-api-2026-12-13-r2`  
**PR:** #325 (draft; must remain unmerged).  
**W0 contract baseline:** `4b6e8595ea2c118a8cf3bd7fbc1f70eaa9d4178d`  
**Current pre-plan branch head:** `acfa8be9b68db0d670cb8bed4194e69497732540`

## Scope and dependency order

W1 is an additive, read-only dashboard runtime. Preserve existing Executive Overview and Admin overview routes. Do not enable domain providers by default, mutate source-domain data, change production configuration, run production migrations/seeds, grant permissions, merge, or deploy.

### W1.1 — HTTP and provider contract freeze (blocking)
Deliverables:
- Versioned endpoint and response envelope for family discovery and composition.
- Stable identifiers and deterministic status/error taxonomy.
- Explicit authenticated principal, audience, widget permission, tenant/entity/currency scope, freshness and lineage semantics.
- Provider interface: typed input/context/output, timeout/failure behavior, read-only guarantee, no arbitrary SQL or client-selected provider execution.
- OpenAPI/contract fixtures and API↔App compatibility policy.

Decisions that must be explicit before implementation:
- Canonical route(s), HTTP methods, version negotiation and family identifier location.
- Envelope shape and per-widget status representation.
- Whether unauthorized widgets are omitted or represented as forbidden; ensure no private metadata/data leakage.
- Missing family/provider, invalid scope, stale data, partial composition and provider failure behavior.
- Authenticated scope resolution from server context; client scope is a filter request only and never authority.
- No-store headers and prohibition on shared caching.

**Gate W1.1:** schema/OpenAPI validation; positive and negative contract tests; response compatibility fixtures; authorization/error non-disclosure tests; App/API contract review. No runtime code until all decisions are frozen.

### W1.2 — Registry and composition core
Deliverables:
- Immutable family/widget registry with duplicate/unknown-key rejection.
- Composition service that validates family, audience and widget metadata and resolves registered providers only.
- Deterministic ordering and bounded fan-out/timeouts.
- Unit tests for duplicate family/widget/provider registration, unknown IDs and partial composition.

**Gate W1.2:** focused unit suite, static analysis/PHP lint, deterministic output tests, no arbitrary provider resolution, and exact-SHA assertion.

### W1.3 — Authorization and scope enforcement
Deliverables:
- Per-widget permission evaluation through existing authorization policies.
- Tenant, legal-entity and currency scope derived from authenticated context/domain policy.
- Explicit denial/revocation handling; no cross-tenant/entity/currency consolidation.
- Non-disclosure tests for forbidden widget existence, values and lineage as contract dictates.

**Gate W1.3:** allow/deny/revoke matrix; cross-tenant and cross-entity isolation; currency-boundary tests; cache/private header tests; full relevant security suite.

### W1.4 — Read-only provider adapter boundary and runtime states
Deliverables:
- Provider registry/interface and one test-only fixture provider; production/domain providers remain disabled until separately specified.
- Typed success, empty, unavailable, stale, partial and error outcomes.
- Freshness and lineage propagation; sanitized error metadata.
- No-store response headers; no persistent/shared cache in W1.

**Gate W1.4:** provider contract tests, mutation/side-effect assertions, timeout/failure tests, freshness/lineage tests, private-cache tests, exception non-disclosure tests.

### W1.5 — API integration hardening
Deliverables:
- Route/controller/service wiring, dependency registration and API documentation.
- Regression protection for Executive Overview and Admin overview.
- Exact-SHA evidence record with run IDs, checked-out SHA, jobs/steps, test totals and skips.

**Gate W1.5:** full PHPUnit, focused Dashboard suite, route/auth tests, disposable MySQL migration/integration checks where required, tenant/security regression, static/dependency checks, all required jobs green.

## Exact-SHA acceptance protocol

For every package candidate:
1. Record immutable target SHA and paired App/API SHA where relevant.
2. Use free GitHub Actions only; checkout the requested SHA and assert `git rev-parse HEAD` equals it.
3. Run the package's focused tests plus all required regression gates listed above.
4. Inspect every job and step, including skipped/cancelled steps and PHPUnit skip reasons.
5. Record run URL/ID, workflow, expected and actual SHA, test/assertion totals, skip classification, artifacts and conclusion.
6. Any subsequent commit invalidates prior acceptance for that new candidate SHA.
7. Do not call a package accepted while required gates are pending, skipped without disposition, or failed.

## W1 exit criteria
- Contract frozen and consumed consistently by API and App.
- Registry/composition is deterministic and provider execution is allow-listed.
- API authorization is authoritative per widget and all scope boundaries are enforced server-side.
- Runtime states, freshness, lineage and no-store behavior are explicit and tested.
- No production domain provider is enabled without its own data-owner and permission review.
- All W1 gates pass on exact candidate SHAs; all residual test skips remain visible.
- PR #325 remains open and unmerged pending separate merge authorization.
