# ARNA Universal Admin — W0/W1 Isolated Implementation Plan

**Document ID:** ARNA-UDM-W0-W1-PLAN-002  
**Status:** A2 closed; W0/W1 plan established; implementation branch creation authorized only as isolated branches  
**API baseline:** `ba07789ab147ea3101a1be9f7351f6715b151602`  
**App baseline:** `a1bcafe76d179f5d13278017b9603952f97cc285`  
**Date:** 2026-12-22 EAT

## 1. Branch strategy

Create isolated current-main branches:
- API: `feat/universal-admin-w0-w1-api-current-main`
- App: `feat/universal-admin-w0-w1-app-current-main`

Each branch starts from its exact main SHA above. No stale donor branch is a base. No wholesale cherry-pick. No unrelated membership, finance, governance, design-system or dependency changes. PRs remain draft. No merge/deploy/production changes.

The documentation closure branch is separate from these implementation branches.

## 2. Donor reconciliation

- API donor: PR #325, head `f6557f9f386b2bdf175dffb11c365a99ffa9386d`; selectively inspect manifest validator, family controller, registry, composition service, provider executor, authorization gates and read-only People adapter.
- App donor: PR #214, head `dfc47791eeaea5ea8cdf1faf63b6c5cacc031a68`; selectively inspect typed consumer, authenticated client, discovery/composition route, status states and request cancellation/sequence handling.
- Donors are stale; preserve as references. Reimplement or port only reviewed units into current-main architecture. Retain current App route guards, shared navigation, design tokens, visual primitives and API authorization middleware.

## 3. W0 — contract and source reconciliation

### API deliverables
1. Add versioned v2 schema/OpenAPI contract matching `ARNA-UDM-CONTRACT-2.0.0.md`.
2. Add typed DTOs/value objects and strict validators for node, manifest, widget, scope, lineage, freshness and status.
3. Add pure node hierarchy validator (stable identity, parent type, cycle detection, maximum depth).
4. Add provider contract interface with read-only methods and declared schema/version.
5. Add fixtures for global, executive, platform, application, domain, functional and public projection nodes.
6. Add negative authorization and tenant/app/entity isolation tests.

### App deliverables
1. Add TypeScript types generated from or checked against the same schema.
2. Add schema fixtures and contract tests; do not duplicate API business rules.
3. Define named route mapping and hierarchy breadcrumb contract.
4. Define renderer status-state mapping and safe error handling.
5. Keep client route guards as UX only; never treat them as server authorization.

### W0 exit gate
Schema fixtures validate; node graph tests pass; no unknown permission/provider accepted; authorization negatives pass; public/private boundary passes; exact contract version pinned in both repos.

## 4. W1 — universal engine and renderer

### API deliverables
1. Implement node registry as an application service over an explicit registry source. Start with code/config-backed registry if persistence would require a new table; do not create migrations in W1.
2. Implement authorized node discovery and detail endpoints.
3. Implement composition runtime with provider registry, per-widget authorization, bounded execution and partial-failure isolation.
4. Add initial read-only adapters for already verified sources only: platform overview, application inventory, domain inventory, integration inventory, audit/security summary, monitoring health, and selected domain aggregate providers after permission review.
5. Return lineage, freshness, state and correlation metadata.
6. Keep public projection gateway separate and allowlist-only.

### App deliverables
1. Implement shared UDME client and typed API adapter.
2. Implement one UniversalDashboardRenderer with node header, breadcrumb, child navigation and widget slots.
3. Implement status-specific widget states: loading, empty, partial, stale, unavailable, timeout, forbidden and error.
4. Add responsive layout manager and accessible visualization adapters.
5. Add request cancellation, context sequence guard and cache isolation.
6. Mount the renderer in Global, Executive, Platform, application and domain routes using named route IDs and permission-filtered discovery.
7. Preserve separate app route trees and public-site public projection boundary.

### W1 exit gate
API and App exact-SHA pair passes schema, PHPUnit, SQLite and isolated MySQL tests; frontend typecheck and all five builds; browser SSO; tenant/app authorization; public privacy; accessibility/responsive; request race/cancellation; provider timeout/partial failure; no cross-scope cache leakage.

## 5. Proposed file ownership boundaries

API:
- `arna_core/src/Dashboard/Contracts/**` — DTOs/interfaces/schema version.
- `arna_core/src/Dashboard/Models/**` — registry/node value models only if compatible with current persistence strategy.
- `arna_core/src/Dashboard/Services/NodeRegistry.php`
- `arna_core/src/Dashboard/Services/NodeAuthorizationResolver.php`
- `arna_core/src/Dashboard/Services/CompositionService.php`
- `arna_core/src/Dashboard/Services/ProviderRegistry.php`
- `arna_core/src/Dashboard/Providers/**` — read-only provider adapters.
- `app/Http/Controllers/Dashboard/V2/**` — versioned discovery/composition endpoints.
- `routes/api.php` — minimal versioned route registration after middleware mapping.
- `tests/Feature/Dashboard/V2/**`, `tests/Unit/Dashboard/**`.

App:
- `src/features/universal-dashboard/contracts/**`
- `src/features/universal-dashboard/api/**`
- `src/features/universal-dashboard/components/**`
- `src/features/universal-dashboard/composables/**`
- `src/features/universal-dashboard/routes/**`
- `tests/universal-dashboard-*.test.mjs`

These are proposed ownership paths, not permission to add every file at once. Reconcile with existing namespaces before implementation.

## 6. Explicit exclusions from W0/W1

- No DB01–DB30 or D01–D30 catalogue renumbering.
- No new business-domain tables or migrations.
- No dashboard writes to Finance, Shareholder, Governance, Loan, Wallet, People or Documents.
- No role/permission grants, bypasses or permission-name invention.
- No public endpoint returning private dashboard manifests.
- No traffic analytics claims until a real event source, consent/legal basis, aggregation and retention contract exist.
- No arbitrary manifest-supplied HTML, scripts, SQL, imports or remote URLs.
- No merge, deployment or production configuration change.

## 7. Ordered execution and workflow discipline

1. Confirm no active workflows on both repos before any validation dispatch.
2. Implement W0 API contract/schema/tests first.
3. Review W0 API diff and commit exact SHA.
4. Implement matching App types/fixtures against that exact API contract SHA.
5. Validate W0 one workflow at a time; wait, inspect complete logs/artifacts, then decide next event.
6. Implement W1 API engine/provider adapters.
7. Implement W1 App renderer and route integration against pinned API SHA.
8. Run one exact-SHA validation at a time; no concurrent/duplicate runs.
9. Inspect all test reports, security results, skipped tests, build artifacts and integration evidence.
10. Keep both PRs draft; prepare acceptance report. No merge/deploy without explicit authorization.

## 8. W0/W1 progress and readiness baseline

| Workstream | Status at closure |
|---|---|
| A1 hierarchy | Owner-directed and documented |
| A2 API/App source inventory | Complete recursive tree inventory captured; source ownership crosswalk written |
| W0 contract | Frozen as 2.0.0 |
| W0 implementation | Not started |
| W1 API engine | Not started |
| W1 App renderer | Not started |
| A4 exact-SHA pair | Not run for v2 |
| A5 production readiness | Not ready / not authorized |

**A2 closure does not imply W0 implementation or A4 acceptance.** The source crosswalk records current-main evidence and gaps; the v2 contract is now normative for implementation.
