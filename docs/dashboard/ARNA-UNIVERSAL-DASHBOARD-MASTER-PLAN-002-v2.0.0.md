# ARNA Universal Dashboard Master Plan — v2.0.0

**Document ID:** ARNA-UDM-MASTER-002  
**Version:** 2.0.0  
**Date:** 2026-12-22 (EAT)  
**Status:** Refreshed planning baseline; documentation only; W0/W1 implementation remains gated  
**Canonical owner:** `akefadaka-git/arna-api`  
**App companion:** `arna-app/docs/dashboard/ARNA-UNIVERSAL-DASHBOARD-APP-INTEGRATION-PLAN-002-v2.0.0.md`  
**Supersedes:** 2026-12-12 dashboard hierarchy as to hierarchy only; existing DB01–DB30 and D01–D30 catalogues remain preserved pending the crosswalk below.

## 1. Owner-directed architecture decision

The authoritative dashboard hierarchy is:

1. **DB01 Global — master dashboard.** A role-aware universal entry point across all ARNA domains, applications, platforms and the public website.
2. **DB02 Executive.** Executive oversight and decision intelligence.
3. **DB08 Platform.** Platform control plane, administration, security and operations.
4. **Application dashboards.** One linked, application-specific dashboard node for every registered application (Workspace, Shareholder Portal, Administration, Finance, Public Site and future apps).
5. **Domain dashboards.** Linked dashboards for each business domain, scoped to its owning application(s), domain, role, tenant and legal entity.
6. **Department/team and functional views.** Scoped work, registers, queues, reports and authorized actions.

This is a strict logical/navigation parent chain: **Global → Executive → Platform → Application → Domain → Department/functional**. A user's visible route is a permission-filtered projection of this graph, not a requirement to visit every parent. Board and other governing audiences receive role-specific Executive views. Domain family DB03–DB30 identifiers are preserved as catalogue identifiers; their parent application and audience are resolved from the authoritative registry, not inferred from the numeric ID.

### Public website boundary

The Public Site is an application node in the same Universal Dashboard Management Engine (UDME), with the same design tokens, registry discipline and observability. Public visitors receive only a separately approved public projection containing published, non-sensitive data. They never receive private DB01, Executive, Platform, tenant, shareholder, employee, financial or security payloads. A public projection is not a public authorization to the private Global dashboard.

### Role-aware Global dashboard

DB01 is the universal master dashboard, not a static super-admin screen. It resolves the authenticated principal, active application, role/audience, tenant, legal entity, permissions, data classifications and enabled modules. It then composes only permitted summaries and links. Owner/GM, CEO, Board, Platform Admin, Finance, shareholder, employee and public audiences may see different projections. A role, app tile or dashboard setting never grants an underlying business permission.

## 2. Universal Dashboard Management Engine (UDME)

One engine manages all dashboard surfaces. It consists of:

1. **Dashboard node registry:** global, executive, platform, application, domain, department and functional nodes; stable IDs; parent-child relationships; app/domain ownership.
2. **Versioned manifest registry:** family/widget schema, labels, audiences, required entry permission, widget permission, scope, data lineage, freshness, cache policy and supported visualizations.
3. **Composition runtime:** discover permitted nodes, compose widget payloads, isolate provider failures, enforce execution budgets and return explicit status.
4. **Authorization resolver:** authenticated user, role/audience, tenant membership, application access, domain permission, legal entity, object/resource policy and data classification. Every widget is independently authorized.
5. **Provider registry:** read-only projections from authoritative domain services. Dashboards do not write journals, approve workflows, transfer shares, disburse loans or mutate business records.
6. **Layout and presentation manager:** responsive grid, widget placement, size, ordering, saved views, user preferences and approved role templates.
7. **Dashboard administration UI:** register/retire nodes, map apps/domains, configure approved layouts, publish/version/rollback manifests, inspect provider health and audit configuration changes.
8. **Universal App renderer:** one typed client/runtime and shared ARNA visual components consumed by all five App outputs and future clients.
9. **Public projection gateway:** explicit allowlisted public widgets and published content only.
10. **Telemetry and evidence:** provider latency, freshness, partial failures, denied access, schema compatibility, composition timing and audit trail.

Dashboard configuration may reference existing permissions; it cannot create, grant, widen or bypass permissions. Registry metadata must not disclose hidden families, private widget keys, permission slugs or denial reasons.

## 3. Node identity and DB/D separation

Keep the two catalogues distinct:

- **DB01–DB30:** dashboard family/presentation catalogue.
- **D01–D30:** business-domain ownership and functional-page catalogue.

Use a typed node identity in UDME:
- `global:main` — DB01.
- `executive:main` — DB02.
- `platform:main` — DB08.
- `app:<registered-app-slug>` — one application dashboard node per registered application.
- `domain:<Dxx>` and/or `dashboard:<DBxx>.<family-slug>` — domain dashboard family instances.
- `department:<stable-org-unit-id>` — only after organization ownership and permission semantics are approved.
- `functional:<stable-route-or-workflow-id>` — functional destination.

Every non-root node has an explicit `parent_node_id`, `node_type`, owner application/domain, audience, entry permission and activation state. No parent or ownership is guessed from labels or route names.

DB04 Workspace remains the Workspace application/dashboard surface and launcher distinction is preserved: the cross-app launcher discovers applications; the in-app dashboard composes authorized work and metrics. DB03 Board is an Executive audience-specific view. DB05 Governance and other domain families are linked beneath their authorized application node. DB08 is the Platform dashboard, not a synonym for DB01. D08 remains **Task & Work Management**; Organization & Structure remains a separate unassigned capability.

## 4. Manifest/API contract disposition

The best existing candidate manifest is schema **1.1.0** on API PR #325. It adds family `entry_permission`, independent widget permissions, audience restrictions, tenant/legal-entity/currency scope, freshness, private-no-store cache policy and lineage.

However, schema 1.1.0 does not model the newly approved hierarchy, application nodes, parent relationships or public projections. The next W0 contract must define a **2.0.0 versioned node/manifest envelope** (or a rigorously backward-compatible discovery envelope) with:
- node ID/type and parent node ID;
- application slug and optional D-domain/DB-family identifiers;
- role/audience profile and entry permission;
- independent widget permission and audience;
- tenant/entity/currency/resource scope;
- data classification and public/private projection designation;
- provider key, schema version, lineage, calculation version and freshness;
- layout capabilities, responsive constraints and visualization type;
- cache policy, status/empty-state semantics and supported drill-down route;
- lifecycle state, manifest version and compatibility rules.

Do not silently reinterpret v1.1.0. Keep v1.1.0 as the source-donor contract and write explicit v2 compatibility tests. If v1.1.0 runtime is retained temporarily, only private Executive pilot nodes may use it; do not claim it implements the universal hierarchy.

## 5. API/App exact-SHA baseline — 2026-12-22

| Repository | Current `main` SHA | Source |
|---|---|---|
| `arna-api` | `f9b123b13b0d1115861af71329930658c04f4fe2` | [API main](https://github.com/akefadaka-git/arna-api/commit/f9b123b13b0d1115861af71329930658c04f4fe2) |
| `arna-app` | `a1bcafe76d179f5d13278017b9603952f97cc285` | [App main](https://github.com/akefadaka-git/arna-app/commit/a1bcafe76d179f5d13278017b9603952f97cc285) |

The API main commit is a 2026-12-22 nightly repository assessment. App main's latest commit is 2026-12-17. The current main trees were inspected for dashboard routes and docs; no active universal dashboard registry/composition runtime or the old 2026-12-12 master-plan file is present on either current main. Existing Workspace launcher, Executive Overview, Admin platform overview, Finance workspace, Shareholder Portal, Calendar/Task/Governance pages and Public Site remain distinct surfaces.

## 6. Canonical W0/W1 source-donor selection

**Selected existing source-donor pair:**
- API: `feat/dashboard-a3-w0-w1-api-2026-12-13-r2`, exact head `f6557f9f386b2bdf175dffb11c365a99ffa9386d`, PR #325.
- App: `feat/dashboard-a3-w0-w1-app-2026-12-13`, exact head `dfc47791eeaea5ea8cdf1faf63b6c5cacc031a68`, PR #214.

These are the canonical **donor** branches for W0/W1 mechanics, not merge-ready integration branches. They are stale against current main and must be selectively reconciled into new current-main implementation branches. Do not force-update, wholesale merge, or close the donor branches.

### Why this pair

API PR #325 contains the most complete versioned manifest validator, family controller, registry, composition service, provider executor, two-gate authorization and read-only People adapter. App PR #214 contains the matching typed 1.1.0 consumer, authenticated API client, discovery/composition route, loading/empty/partial/stale/forbidden/error states and request-sequence/abort protection. Their PR descriptions explicitly pair these exact API/App heads.

### Exact comparison against current main

| Candidate | Exact head | Ahead | Behind | Changed files | Disposition |
|---|---|---:|---:|---:|---|
| API PR #325 | `f6557f9f386b2bdf175dffb11c365a99ffa9386d` | 84 | 295 | 48 | Primary API donor; selective port only |
| API PR #324 W0 | `ee8557f122270db810830b59896da3a354c6223d` | 4 | 465 | 4 | Superseded v1.0 schema/validator; do not use as primary |
| API registry/composition branch | `5ee0ff3b950a5ae9d41425448a96b52c755b4c97` | 51 | 779 | 24 | Legacy v1.0 architecture; preserve as reference only |
| API W1.3 provider adapter | `388aad1c4d866e2dea8ba7e87b290443ca7e1575` | 36 | 426 | 34 | Superseded/incomplete donor |
| API W1.4 provider adapter | `2d04a43dc3fce0ed7d6465b03756f652aca3d61d` | 39 | 426 | 36 | Superseded/incomplete donor |
| API W1.4 code branch | `c942021e9ebf45d05d3ec0f13b34bf0c00573162` | 84 | 426 | 48 | Predecessor to PR #325 candidate; historical |
| App PR #214 | `dfc47791eeaea5ea8cdf1faf63b6c5cacc031a68` | 68 | 196 | 25 | Primary App donor; selective port only |
| App race-fix branch | `a3720b4b5036b5e0bf2d2787192eaf58da0e642c` | 63 | 253 | 23 | Earlier runtime/race donor; #214 contains later paired consumer |
| App registry branch | `3c1bd34d4e1d507ef65a4ce8c084095c8322f249` | 31 | 1,406 | 16 | Legacy catalogue implementation; do not merge wholesale |
| App design-system-v2-complete | `9aa562bd87b96af21ede8d649a8bcdea81927f7f` | 14 | 2,099 | — | Superseded design direction |
| App nextgen-ui-foundation | `d06ec9205c8fd19dd1781178d12a0084efb789b2` | 419 | 1,921 | 234 | Large stale branch; no wholesale port |
| App ui-v2-a3-foundations | `653d17037c53f64b73c62d6abf841040733baf53` | 68 | 1,707 | — | Historical reference only |
| App ui-file-by-file | `86eea1fc507b49065ec017dfa59f15153f9ddaaa` | 189 | 1,921 | — | Historical reference only |

Ahead/behind values are Git commit-graph counts from the current `main` refs at the time of this refresh; they are not test or completion scores. Branch inventories enumerated 316 API branches and 204 App branches. The table lists the dashboard, executive, design-system and directly relevant provider candidates, not every unrelated business-domain branch.

## 7. PR dependency and evidence reconciliation

### API PR #325
- Current head: `f6557f9f386b2bdf175dffb11c365a99ffa9386d`; historical PR base: `539f8fd32c33399cb0b846bb9dfec55bd0b580fe`; current main has advanced.
- API full PHPUnit run [49087065775](https://github.com/akefadaka-git/arna-api/actions/runs/49087065775): completed/success on exact SHA `539f8fd32c33399cb0b846bb9dfec55bd0b580fe`; PR body records 2,474 tests, 10,522 assertions and 38 skipped.
- Executive A4 API [49087069234](https://github.com/akefadaka-git/arna-api/actions/runs/49087069234): completed/success on the same SHA.
- MySQL exact-SHA run [49087067498](https://github.com/akefadaka-git/arna-api/actions/runs/49087067498): completed/failure on the same SHA. Recorded failure is unrelated Admin Platform Domain Inventory pagination: expected total 2, actual 4; focused MySQL acceptance was skipped. This is an unresolved release exception, not a dashboard pass.
- Independent human review and owner merge authorization were outstanding in the PR record.
- Current PR metadata: open, unmerged, mergeable=false. Title says [DRAFT], though GitHub draft metadata was false at inspection.

### App PR #214
- Current head: `dfc47791eeaea5ea8cdf1faf63b6c5cacc031a68`; historical PR base: `7fa94037ea58fc060a868ef445ba301e16dc41c1`; current main has advanced.
- Frontend verification [49098868136](https://github.com/akefadaka-git/arna-app/actions/runs/49098868136): completed/success on exact App SHA.
- Finance integration [49098868125](https://github.com/akefadaka-git/arna-app/actions/runs/49098868125): completed/success; PR evidence states exact API SHA `f6557f9f386b2bdf175dffb11c365a99ffa9386d`.
- Executive A4 frontend [49098868109](https://github.com/akefadaka-git/arna-app/actions/runs/49098868109): completed/success.
- Browser SSO [49098868142](https://github.com/akefadaka-git/arna-app/actions/runs/49098868142): completed/success; exact API/App pair recorded.
- Files integration [49098868104](https://github.com/akefadaka-git/arna-app/actions/runs/49098868104): completed/success.
- Public/WCAG [49098868115](https://github.com/akefadaka-git/arna-app/actions/runs/49098868115): completed/success.
- The App candidate's exact-head evidence is historical and does not validate the current App main or a future v2 contract.
- Independent human review and owner merge authorization were outstanding. Current PR metadata: open, unmerged, mergeable=false; title says [DRAFT], metadata false.

### Other dependencies
- API PR #324 is superseded by the v1.1.0 contract in #325; do not implement both schemas independently.
- API dashboard registry branch is a different v1.0.0 composition model and is not the canonical W0/W1 implementation.
- App calendar PR #230 is a separate DB30/domain-specific dashboard extension; it is not the universal W0/W1 runtime.
- API Calendar PR #341 is recorded by current GitHub metadata as merged, despite stale PR body text saying draft/unmerged. Reconcile its actual merge commit and current-main file presence before treating the API calendar adapter as live; do not rely on PR body alone.
- App #191 Admin overview/application registry is merged; #197 Ethiopian typography is merged; #200/#201 shared token/component hardening are merged. Use current App main as design-system source of truth, not stale design branches.
- The current App main contains the existing five application outputs and shared visual foundations. Public-site participation in UDME remains unimplemented.

## 8. Exact current workflow queue — no new validation started

At inspection, API had three active runs:
- [51020024506](https://github.com/akefadaka-git/arna-api/actions/runs/51020024506) — queued — SHA `5440b721cf8973489adacb70f48a33a93c40121c`.
- [51020024465](https://github.com/akefadaka-git/arna-api/actions/runs/51020024465) — in progress — SHA `5440b721cf8973489adacb70f48a33a93c40121c`.
- [51019931946](https://github.com/akefadaka-git/arna-api/actions/runs/51019931946) — in progress — SHA `2aabbd563308f0d2e3bfe644bc79c6f89be146e1`.

App had no queued/in-progress runs in the latest 100-run page. These existing API runs were not started by this dashboard task. No run was cancelled or started. They require owner review before any new workflow dispatch.

## 9. Canonical implementation branch plan

Do not reuse the stale donor branches as active integration branches. Create two new implementation branches from the exact current main SHAs only after the existing API workflow queue is reviewed:

- API integration branch: `feat/universal-dashboard-w0-w1-api-current-main`, base `f9b123b13b0d1115861af71329930658c04f4fe2`.
- App integration branch: `feat/universal-dashboard-w0-w1-app-current-main`, base `a1bcafe76d179f5d13278017b9603952f97cc285`.

Port reviewed, minimal source sets from the selected donor pair. Do not cherry-pick 84 API or 68 App commits wholesale. Keep API as the contract/authorization authority. App implementation must pin the API schema/contract version and test the exact API/App SHA pair.

## 10. W0/W1 execution sequence and dependencies

### W0 — Architecture and contract
1. Approve node types, parent hierarchy, application registry mapping and public/private audience boundary.
2. Publish v2 node/discovery/manifest/composition JSON Schemas and OpenAPI contracts.
3. Define DB01–DB30 ↔ D01–D30 ↔ application mapping; keep unknown ownership disabled.
4. Define role/audience profiles and entry/widget permission separation.
5. Define typed widget payloads, data classification, lineage, freshness, cache, status and layout metadata.
6. Generate API and TypeScript contract tests from the same schema fixtures.

**W0 exit:** schema validation, compatibility, negative authorization and mapping tests pass; no live provider activation is implied.

### W1 — Universal engine foundation
1. API node registry and immutable/versioned manifest registry.
2. API authorization and trusted scope resolver.
3. Provider registry and bounded read-only executor.
4. Discovery and composition endpoints.
5. App typed client and request sequencing/abort guard.
6. Universal renderer, navigation graph and responsive widget grid.
7. Management console for node mappings, approved layout and manifest lifecycle.
8. Public projection gateway and public-only test fixtures.
9. Observability and audit events for configuration and provider health.

**W1 exit:** exact API/App SHA pair passes API unit/feature tests, isolated MySQL acceptance, App typecheck, all five builds, browser SSO, public-site privacy boundary, accessibility, responsive and cross-application route tests.

## 11. UI and visual system integration

Preserve the current Light Fusion design authority and shared component foundation on App main. Do not port superseded dark-theme or NextGen UI branches wholesale.

Use current shared foundations:
- semantic design tokens, spacing and responsive layout;
- shared cards, buttons, dialogs, tables, forms and progress primitives;
- MetricWidget and ChartPanel as initial visual adapters, not the final chart catalogue;
- BaseIcon central registry;
- self-hosted Noto Sans Ethiopic, Inter and JetBrains Mono (merged through App PR #197);
- existing abstract/media/motion primitives where they comply with Light Fusion.

W1 must define typed widget rendering slots and states. Later W5 expands KPI, analytical, operational, alert, activity and target cards; line/area, stacked bar, donut, waterfall, heatmap, scatter, gauge and sparkline charts; abstract graphics and motion; accessible alternatives; negative-value handling; Amharic/Ethiopic typography tests. A chart or card never fabricates missing values.

## 12. Security and data invariants

- Server-derived tenant/entity context only.
- Family entry permission and widget permission are independent.
- App access, domain permission, audience and resource/object policy are independently enforced.
- Public, tenant, platform and owner scopes are explicitly typed; no fallback from platform to tenant or vice versa.
- Cross-tenant, cross-entity and cross-currency aggregation is denied unless separately approved and reconciled.
- Public site uses explicit allowlisted public data only.
- Providers are read-only and bounded; timeout and partial failure are explicit.
- Cache scope includes complete authorization/data context; sensitive data defaults to private no-store.
- No synthetic values, guessed freshness, hidden permission leakage or client-side aggregation.
- User/role/tenant changes invalidate sensitive client state and stale requests.
- Dashboard management cannot grant roles or business permissions.

## 13. Current status and gates

- A1 hierarchy: refreshed to owner-directed Global → Executive → Platform → Application → Domain → Department/functional.
- A2 repository inventory: current main SHAs and 316 API / 204 App branch inventory recorded; relevant dashboard/design/provider branch comparisons recorded.
- A2 complete D01–D30 model/table/migration/permission crosswalk: **PARTIAL**. The full current-main recursive source ownership matrix still requires a separate source audit; do not claim complete domain implementation.
- W0 contract: **NOT STARTED on current main**; v2 hierarchy schema required.
- W1 runtime: **NOT STARTED on current main**; selected donor pair only.
- A4: not run on current-main integration branches.
- A5 / production: not ready and not authorized.

Overall ARNA progress remains the Owner-maintained 46% scorecard from the 2026-12-22 report. This dashboard plan does not change that percentage. No code, migrations, permissions, production data, merge or deployment were changed by this document.
