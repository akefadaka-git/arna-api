# ARNA Dashboard A3-W1.4 — Provider Adapter Integration Work Package

**Status:** Planning-only work package; no domain provider is enabled by this document.  
**Repository:** `akefadaka-git/arna-api`  
**Branch:** `feat/dashboard-a3-w1.4-provider-adapters-2026-12-13`  
**Planning base SHA:** `f77e60290d0a9254bad0ab7e15c2ef07cd9d1163`  
**Accepted API runtime candidate:** `1cc05caea37ec38fae76002905c0bfa9e73c6fe1`  
**Accepted App consumer candidate:** `2f5a87c2b416ce380fcf7330ea72bdccb46a44fb`  
**Current App evidence/documentation head:** `68ff293c38aaffd4da50f5e670d34d0b90c4fb09`  
**Related PRs:** API #325 and App #214 — both remain draft/open/unmerged.

## 1. Purpose and boundaries

Implement the first narrowly scoped, read-only domain provider adapter for the Dashboard Family Runtime v1 contract. Preserve the API-owned family registry, server-side authorization, tenant resolution, freshness/lineage metadata and `private, no-store` response behavior.

This work package does not authorize:
- enabling Finance or other domain providers by default;
- cross-tenant, cross-entity or cross-currency aggregation;
- client-selected tenant/entity/currency/provider scope;
- changes to source-domain business rules or write paths;
- production configuration, production migrations/seeding, merge, release or deployment.

## 2. Independent A4 findings that must be closed before provider activation

### A4-01 — App stale-response race (high)

In `src/features/dashboard-runtime/DashboardFamilyRoute.vue`, `load()` assigns the awaited response directly to `composition.value` or `discovery.value` before checking `requestSequence` and `controller.signal.aborted`. A request that resolves after a tenant/user/family change can therefore write stale data before the sequence guard returns.

**Required repair:** await into a local variable; check sequence and abort state; only then publish to reactive state. Apply to both discovery and composition. Keep clearing old data at request start and aborting on context change/unmount.

**Required test:** deterministic deferred-promise race test for A→B context change where A resolves after B, for both discovery and composition. Assert A never renders or replaces B, including after unmount.

### A4-02 — Provider timeout claim is not implemented (high)

The provider interface documentation says timeouts/failures are bounded by a composition executor, but the current `DashboardFamilyCompositionService` invokes `$provider->provide($context)` directly and sequentially. No executor is present in the Dashboard Services directory.

**Required repair:** implement an explicit bounded execution boundary before registering any domain adapter. Define per-provider and whole-family budgets, bounded fan-out/ordering, safe exception mapping and observable timeout outcomes. Use transport/database-native timeouts for blocking I/O and check a monotonic deadline between providers. Do not claim arbitrary synchronous PHP code can be safely pre-empted; providers without enforceable I/O bounds must remain unregistered. Do not introduce `pcntl_alarm` as a web-SAPI timeout strategy.

**Required tests:** timeout, provider exception, total-budget exhaustion, slow-provider isolation, no exception/SQL detail leakage, and deterministic partial/unavailable composition.

### A4-03 — Platform-scope authorization semantics (medium)

In `DashboardFamilyAccessPolicy`, the non-Executive permission path uses `$widgetTenantId ?? $resolvedTenantId` for permission evaluation. For a platform-scoped widget, this can evaluate a tenant-specific permission against the currently resolved tenant rather than the platform/global scope.

**Required repair/test:** explicitly distinguish platform scope from tenant scope; define whether a platform widget requires a global grant and evaluate it with the correct null/platform scope. Add tests for a platform grant, tenant-only grant, no grant, and active tenant switching. The current manifest is tenant-required, but platform scope is part of the declared contract and must not be activated with ambiguous semantics.

### A4-04 — App UI acceptance is not dashboard-specific (medium)

The W1.3 exact-SHA fan-out passed, but the new dashboard runtime route's focused tests are static source-contract tests. The route currently renders widget values as generic JSON and uses browser `toLocaleString()`; it does not yet demonstrate a domain-specific accessible renderer or ARNA Amharic-first/Ethiopian-calendar presentation.

**Required acceptance:** add component/browser tests for each runtime state and the family route at desktop/tablet/mobile widths. Keep values typed and never coerce missing/forbidden/unavailable to zero. Add a typed widget renderer boundary and verify locale/calendar formatting against the existing ARNA locale/date services before visual acceptance. This can be a paired App follow-up, not a reason to couple domain aggregation into Vue.

## 3. First vertical slice — People workforce active count

Start with one tenant-scoped, read-only provider candidate:

- Widget ID: `people.workforce.active`
- Provider key: `people.workforce.active`
- Permission: `people.workforce.view`
- Audience: only the approved Executive Overview audiences, still requiring the widget permission independently.
- Scope: tenant required; legal entity and currency not applicable.
- Source service: existing `MaaleArna\\Arna\\Core\\Domains\\People\\Services\\WorkforceAggregateProvider::activeEmployeeCount(int $tenantId)`.
- Value: a typed object containing the active count, with an observation timestamp and lineage.
- Cache: private/no-store only; no local/shared cache.
- Mutations: none.

The existing source provider counts active, non-deleted employee rows for exactly one tenant. Call it through the existing domain service; do not duplicate its query in the dashboard adapter.

**Do not** wrap the legacy `ExecutiveOverviewController` as one aggregate provider. That controller independently gates Finance report/entity access and People workforce access. A single broad `dashboard.executive.view` widget must not bypass those source-specific grants.

Update the family manifest to expose the workforce widget with its own `people.workforce.view` permission. Preserve audience restrictions and require active tenant membership. If the user lacks the widget permission, omit that widget from discovery/composition according to the frozen non-disclosure contract.

Finance trial-balance adapters are deferred. The existing Finance report is legal-entity and currency scoped; the current runtime context intentionally has no trusted entity/currency resolver. Keep Finance widgets hidden/unregistered until a server-owned resolver and per-entity permission tests exist. Never combine different legal entities or currencies into a single client or provider total.

## 4. Implementation sequence

1. **A4 remediation:** fix App stale-response publication ordering; add deterministic race tests. Correct platform-scope permission evaluation and tests.
2. **API execution boundary:** add the bounded provider executor/deadline policy and test-only provider fixture. Keep production provider registration empty by default.
3. **Authorization contract:** test audience + current permission + active membership on every request, including permission revocation and tenant switching. Verify hidden widget metadata/value/lineage is not disclosed.
4. **People adapter:** implement one adapter using `WorkforceAggregateProvider`; add typed value, observation timestamp, lineage and bounded execution.
5. **Manifest/registry:** register only the People widget in the controlled candidate configuration; reject unknown/duplicate provider keys and invalid scope.
6. **App rendering:** add a typed renderer for the People value, all runtime states, retry behavior and ARNA localization/calendar formatting. No client-side authorization or aggregation.
7. **Integrated verification:** run exact-SHA API and App workflows against the exact paired revisions and controlled test data only.

## 5. Exact-SHA acceptance gate

Every code candidate gets immutable API and App SHAs. A later commit invalidates acceptance for that candidate.

### API gates

- Assert checked-out API SHA equals the requested SHA in every job.
- PHP lint/static analysis and focused Dashboard contract/service/policy/executor tests.
- Positive/negative permission matrix: audience, widget permission, revoked grant, inactive membership, wrong tenant, no tenant, platform scope.
- Provider registry allow-list, duplicate/unknown key rejection, no dynamic class resolution.
- Tenant isolation and source-domain authorization regression.
- Provider timeout, total-budget, failure, stale/freshness, lineage and exception-redaction tests.
- Private/no-store headers on success and error responses; no shared caching.
- Read-only/side-effect assertions; no writes or source-domain mutations.
- Full PHPUnit, dedicated MySQL integration where required, clean-install/migration regression, security and dependency gates.
- Inspect every job/step, cancelled/skipped state and PHPUnit skip reason. Residual skips are reported, never counted as passes.

### App gates

- Assert checked-out App SHA and paired API SHA exactly.
- Type-check and all five independent static builds.
- Runtime schema/fixture compatibility with API v1.0.0.
- Deferred-promise stale-response race tests for discovery/composition/context changes/unmount.
- Browser tests for loading, empty, partial, unavailable, stale, forbidden, retryable error and successful workforce value.
- Desktop/tablet/mobile, keyboard/focus, accessibility announcements and ARNA locale/calendar tests.
- Confirm no tenant/entity/currency/provider scope is supplied by route parameters or local storage.
- Preserve Workspace `/dashboard`, Executive Overview, Admin, Finance and Shareholder Portal routes/permissions.
- Confirm dashboard data is not persisted to browser storage, shared cache or logs.

### Evidence record

For each run record: workflow/run URL and ID, job IDs, expected/actual SHA, paired API/App SHA, step totals, failed/skipped/cancelled steps, test/assertion totals, classified test skips, artifact IDs, artifact hashes where available, and final conclusion.

**Acceptance rule:** no provider-enabled candidate is accepted until every required API and App gate passes on the exact paired SHAs. No merge, release, production deployment or production data action is implied.

## 6. Current status

- API W1.2 runtime candidate `1cc05caea37ec38fae76002905c0bfa9e73c6fe1` has its published acceptance record and passing evidence.
- API PR head `f77e60290d0a9254bad0ab7e15c2ef07cd9d1163` is two documentation-only commits ahead of that accepted candidate; compare reports 2 ahead / 0 behind.
- App W1.3 source candidate `2f5a87c2b416ce380fcf7330ea72bdccb46a44fb` passed the seven-run PR/push verification fan-out. Publication head `68ff293c38aaffd4da50f5e670d34d0b90c4fb09` passed the follow-up push build/security fan-out.
- PR #214 remains draft/open/unmerged. No independent PR review submissions or inline review threads were present at review time.
- This branch contains planning documentation only. No provider adapter has been implemented or enabled.
