# ARNA Dashboard A1/A2 Repository Audit

**Record:** ARNA-DASH-A1A2-AUDIT-2026-12-12  
**Version:** 1.0.0  
**Assessment date:** 2026-12-12 (EAT)  
**Repositories:** `akefadaka-git/arna-api`, `akefadaka-git/arna-app`  
**Mode:** Read-only source, route, PR, and workflow reconciliation  
**Disposition:** A1 architecture baseline recorded; dashboard-scoped A2 inventory refreshed; full current-main recursive/domain-source refresh remains PARTIAL.  
**No merge, production mutation, migration, permission grant, or deployment is authorized by this record.**

## 1. Executive result

ARNA has several real dashboard-like surfaces, but no unified Global dashboard and no active 30-family registry/composition framework on current `main`.

The main distinction is between:
- a feature launcher/navigation dashboard;
- a platform control-plane overview;
- an executive business overview;
- domain operational pages;
- a future cross-domain Global dashboard.

These are different products and must not be represented as one completed dashboard.

### 1.1 Exact repository baselines

| Repository | Default branch | Exact `main` SHA at audit | Latest commit |
|---|---|---|---|
| API | `main` | `e8e4c4a68b3e67c9f4bf2dfb4bfdde214cc39f2f` | Operations safe rebase runner for API PR #313 |
| App | `main` | `229e397e8a82814d8198c9226108b90e66b159ab` | Operations safe rebase runner for App PR #191 |

All new documentation must branch from these exact baselines. The December 2 A2 source manifest and crosswalk are historical evidence, not a current-main recursive manifest.

## 2. Architecture baseline (A1)

The approved logical hierarchy is:

1. **L0 — Global enterprise dashboard:** Owner/GM cross-domain enterprise intelligence.
2. **L1 — Governing and control dashboards:** Executive, Board, Platform Administration, Operations.
3. **L2 — Application/platform dashboards:** Workspace, Shareholder Portal, Finance, Administration and other ARNA applications.
4. **L3 — Domain dashboards:** one view per authorized business domain or domain family.
5. **L4 — Department/unit dashboards:** department, branch, team and accountable-unit views.
6. **L5 — Functional pages/widgets:** registers, details, workflows, approvals, reports, transactions and settings.

The hierarchy is navigational and compositional, not a permission inheritance model. Every API provider must independently enforce its domain permission, tenant/entity scope, object policy and data classification.

### A1 invariants

- Domain services remain the system of record; dashboards are read-only projections.
- Registry metadata is not business data.
- Entry permission is not permission to read every widget.
- Tenant and legal-entity context must come from trusted authenticated server context.
- Cross-tenant, cross-entity and cross-currency consolidation is denied by default.
- No fabricated zero values, synthetic production KPIs or guessed data freshness.
- Hidden/inaccessible widgets, permission slugs and denial reasons must not leak.
- A dashboard provider must not execute domain commands such as journal posting, approvals, share transfers or loan disbursement.
- Amharic-first localization and Ethiopian-calendar-first display are preserved.
- Workspace feature launcher and cross-application launcher remain separate.

## 3. Current-main dashboard inventory

### 3.1 Confirmed implemented surfaces

| Surface | Current evidence | Classification |
|---|---|---|
| Workspace `/dashboard` | `DashboardView.vue`; six permission-filtered feature tiles | Feature launcher, not enterprise KPI dashboard |
| Executive `/executive-overview` | API `GET /api/dashboard/v1/overview`; Finance Trial Balance and People workforce aggregate providers | Partial executive dashboard |
| Administration `/admin` | API `GET /api/admin/platform/overview`; nine platform-wide counts | Partial platform control-plane dashboard |
| Administration application registry | `/admin/platforms`; searchable/filterable/paginated application list | Operational registry page, not a domain dashboard |
| Administration domain inventory | `/admin/domains`; registered application/tenant domains with explicit unverified/unobserved states | Read-only inventory page |
| Administration task operations | `/admin/tasks`; tenant-scoped task totals, status counts and task detail drilldown | Operational dashboard slice |
| Administration audit/security | `/admin/audit-security`; audit records and security events | Operational review page, not full audit/compliance dashboard |
| Finance workspace | Finance entities, accounts, periods, journals, trial balance, dimensions and source mappings | Functional Finance workspace; dedicated DB14 dashboard not established |
| Shareholder Portal | Holdings, certificates, wallet, loans, candidacy, candidate cases and proxies | Self-service portal pages; no complete shareholder dashboard |
| Governance | Bodies, meetings, attendance, proxies, people and settlement views | Domain pages; no unified governance/Board dashboard |
| Calendar/Tasks | Calendar, appointments and task workspace | Functional domain pages; no enterprise calendar dashboard |
| Communications | Communication hub and announcements | Functional pages; no communication dashboard |
| Public corporate site | Public content and published layout experiences | Public application; not a private management dashboard |

### 3.2 Platform Administration overview facts

Current API source:
- `app/Http/Controllers/Admin/PlatformOverviewController.php`
- `GET /api/admin/platform/overview`
- Required permissions: `app.admin.access` and `platform.overview.read`
- Explicitly platform-scoped; route does not require tenant-membership middleware.
- Returns users, active users, tenants, active tenants, applications, active applications, active memberships, roles and permissions.
- Response uses `Cache-Control: private, no-store`.

This is a platform control-plane overview. It is not the Global enterprise dashboard and must not be used as a substitute for tenant financial, workforce, shareholder or operational reporting.

### 3.3 Executive overview facts

Current API source:
- `app/Http/Controllers/ExecutiveOverviewController.php`
- `GET /api/dashboard/v1/overview`
- Frozen entry audience: tenant-bound `ceo`, `president`, `finance_manager`, with `dashboard.executive.view`.
- Finance widget independently requires Finance report/entity permissions and the existing legal-entity policy.
- Workforce widget independently requires `people.workforce.view` and returns an aggregate count for the resolved tenant.
- Finance entities are presented separately; no cross-entity or cross-currency consolidation.
- Response is `private, no-store`.
- No default Workforce grant is inferred; provider remains unavailable unless an explicit valid grant exists.

### 3.4 Registry/composition status on current main

The current-main API search found the legacy Executive Overview controller/endpoint but did not find the candidate `DashboardCompositionController`, `DashboardFamilyRegistry` or `DashboardCompositionEngine`.

The current-main App contains the Executive Overview route and the existing feature launcher, but no `/dashboards` registry directory route.

Therefore:
- DB01–DB30 are not an active runtime catalogue on current main.
- `GET /api/dashboard/v1/registry` and `GET /api/dashboard/v1/{family}/composition` are not verified current-main endpoints.
- App PR #162's composition client is not integrated into current main.

## 4. Administration integration and PR reconciliation

| Repository / PR | Current state | Exact head | Audit disposition |
|---|---|---|---|
| API #311 | Merged | `723260fe6fc6135b233b065d51338a8920d03516` | Platform domain inventory API is in main |
| App #203 | Merged | `83480f8697a38d6ddd4876e85f83b0f611cb8e13` | Domain inventory UI is in main |
| App #198 | Merged | `f9b7c8b8e1a307ad0fa691ac6e1a6053a249af45` | Admin operations overview; five exact-head workflow runs succeeded |
| App #202 | Merged | `e114b03deef56624113d88145d5160a9694e1d5e` | Task operations dashboard; five exact-head workflow runs and all inspected job steps succeeded |
| API #305 | Open, draft | `443cdaed5bfbf0b48d61dea6480e499f214825d2` | 105 ahead / 1 behind current API main; mergeable=false; 31 associated workflow runs returned completed/success; contains broader integration APIs, migrations and tests; keep separate pending PR-scope review |
| App #191 | Open, draft | `8355cf5d521c759f39488dc01ab0440bf41d8557` | One commit ahead / zero behind; adds a duplicate `admin/platforms` route already present on current main; four workflows returned `action_required`; do not merge as-is |

### 4.1 App #202 exact evidence

The following exact-head runs completed successfully:
- 48975955479 — public build, CMS and WCAG browser checks.
- 48975955572 — Executive Overview frontend/security/browser checks.
- 48975955533 — Finance API-to-App integration.
- 48975955567 — frontend verification and five-platform builds.
- 48975955565 — isolated MySQL browser SSO.

All returned jobs were completed/success; inspected job steps were successful. This is strong A4 evidence for the merged App candidate, not a blanket acceptance of every D08 capability.

### 4.2 Existing dashboard candidate stack

| PR | Branch/head | Current-main comparison | Disposition |
|---|---|---|---|
| API #268 | `docs/dashboard-implementation-spec-001-v1` / `972a957fa982a1b1e008097fbb27b1c1e3095ec5` | 25 ahead / 314 behind | Draft documentation; stale source baseline |
| API #269 | `feat/dashboard-a3-registry-composition` / `5ee0ff3b950a5ae9d41425448a96b52c755b4c97` | 51 ahead / 314 behind | Draft implementation; mergeable=false; no workflow run returned for exact head |
| App #162 | `feat/dashboard-a3-registry-composition` / `3c1bd34d4e1d507ef65a4ce8c084095c8322f249` | 31 ahead / 1,153 behind | Draft implementation; four successful runs relate to this obsolete baseline, not current main |

Do not merge or rebase these branches wholesale. Preserve them and selectively port reviewed files/ideas onto new branches from current main after A2 closure.

## 5. Canonical 30 business-domain source baseline

The 30 dashboard families (DB01–DB30) are a presentation catalogue and are **not** a one-to-one mapping to the 30 business domains (D01–D30).

The December 2 A2 crosswalk remains the last complete model/table/migration/permission inventory. It found:
- D03 Governance: strong domain source foundation, partial maturity.
- D09 People: person/employee source foundation, incomplete workforce lifecycle.
- D10 Shareholder: register/holdings/certificates foundation, partial.
- D11 Finance: GL/ledger and trial-balance foundation, partial.
- D13 Loan: loan lifecycle/subledger foundation, partial.
- D14 Wallet: wallet/payment ledger foundation, partial.
- D20 Documents: data/services and permissions, but no complete formal HTTP provider.
- D21 Communications: announcements/notifications foundation, partial.
- D22 Calendar: supported calendar foundation.
- D23 BI: Executive Overview is not an enterprise semantic layer; approved enterprise KPI count was zero.
- D24 IT/Digital Systems: shared platform operations/security, not complete ITSM.
- D12, D15–D17, D19, D25–D30: missing dedicated domain sources in that baseline.
- D01, D04, D05, D07, D18 and D24: unverified or partial evidence only.

**Owner disposition:** D08 = Task & Work Management. The old Organization & Structure label for D08 is superseded. Organization & Structure remains a distinct unassigned capability; its existing API permission vocabulary was not seeded in the December 2 baseline and it must not be assigned a Dxx owner by inference.

### 5.1 December 12 targeted refresh

The current App main now has:
- Workspace task pages;
- Administration task operations page;
- tenant-scoped task API integration;
- verified browser/CI evidence on the merged App #202 head.

This improves the D08 Task implementation evidence but does not establish the complete D08 lifecycle or a separate DB04/DB26 dashboard.

The December 12 platform overview/domain inventory merges improve platform control-plane visibility, not business-domain readiness.

### 5.2 A2 closure boundary

A2 is **not globally closed**. The following remain required before implementation waves:
1. Refresh the full recursive API and App path/SHA manifests against the December 12 exact main SHAs.
2. Reconcile every current D01–D30 source owner, route, model/table, migration, effective permission and App page against current main, not only the December 2 baseline.
3. Reconcile the latest API #305 integration scope with current main and the App #191 duplicate-route branch.
4. Reconfirm the Workforce grant disposition and keep the provider fail-closed until approved.
5. Resolve Organization & Structure ownership/permission seeding without reassigning it to D08.
6. Refresh all dashboard PR dependencies and exact-head evidence before any A3 port.

## 6. A2 risks and blockers

| Priority | Blocker | Required disposition |
|---|---|---|
| P0 | No current-main 30-family registry/composition | Implement only after fresh A2 source/permission matrix |
| P0 | Stale API #268/#269 and App #162 | Preserve; selectively port after exact-current-main review |
| P0 | Organization permission catalogue/grants unresolved | Keep Organization capability out of active dashboard registry |
| P0 | Workforce permission has no default grant | Keep Workforce widget independently gated and omitted without grant |
| P1 | API #305 broad integration scope and merge conflict state | Separate integration workstream; review migrations/contracts and exact branch base |
| P1 | App #191 duplicate route and action_required checks | Do not merge; reconcile against current main and remove duplicate route if branch is reused |
| P1 | D01–D30 full source crosswalk not refreshed after December 2 | Refresh tree, routes, models, migrations, permissions and ownership |
| P1 | No certified enterprise KPI dictionary/semantic layer | No Global dashboard business KPI until metric owner, formula and source are approved |

## 7. A1/A2 disposition

- **A1 architecture:** BASELINED. Hierarchy and security invariants are recorded.
- **A2 dashboard route/PR inventory:** REFRESHED for current-main routes and identified candidate PRs.
- **A2 D01–D30 complete current-main source crosswalk:** PARTIAL; December 2 evidence must be refreshed.
- **A2 overall:** OPEN / PARTIAL. Do not declare A2 closed or start domain-family activation yet.
- **A3:** NOT STARTED by this documentation change.
- **A4/A5:** NOT AUTHORIZED by this record.

## 8. Source references

- API main: https://github.com/akefadaka-git/arna-api/commit/e8e4c4a68b3e67c9f4bf2dfb4bfdde214cc39f2f
- App main: https://github.com/akefadaka-git/arna-app/commit/229e397e8a82814d8198c9226108b90e66b159ab
- API PR #268: https://github.com/akefadaka-git/arna-api/pull/268
- API PR #269: https://github.com/akefadaka-git/arna-api/pull/269
- API PR #305: https://github.com/akefadaka-git/arna-api/pull/305
- API PR #311: https://github.com/akefadaka-git/arna-api/pull/311
- App PR #162: https://github.com/akefadaka-git/arna-app/pull/162
- App PR #191: https://github.com/akefadaka-git/arna-app/pull/191
- App PR #198: https://github.com/akefadaka-git/arna-app/pull/198
- App PR #202: https://github.com/akefadaka-git/arna-app/pull/202
- App PR #203: https://github.com/akefadaka-git/arna-app/pull/203


## 9. Current-main recursive manifest refresh (December 12)

A complete recursive Git tree was fetched directly from each recorded current-main commit. Both GitHub tree responses report `truncated=false`.

| Repository | Source commit | Git tree SHA | Entries | Blob objects | Truncated |
|---|---|---|---:|---:|---|
| API | `e8e4c4a68b3e67c9f4bf2dfb4bfdde214cc39f2f` | `e8e4c4a68b3e67c9f4bf2dfb4bfdde214cc39f2f` | 1,582 | 1,282 | false |
| App | `229e397e8a82814d8198c9226108b90e66b159ab` | `229e397e8a82814d8198c9226108b90e66b159ab` | 803 | 630 | false |

Machine-readable path/object-SHA manifests are committed alongside this audit:
- `manifests/arna-api-main-e8e4c4a68b3e67c9f4bf2dfb4bfdde214cc39f2f.tsv`
- App companion: `arna-app/docs/dashboard/manifests/arna-app-main-229e397e8a82814d8198c9226108b90e66b159ab.tsv`

The API tree contains 58 files under `database/migrations/` (distinct from the previously cited historical migration inventory). The domain source is organized under `arna_core/src/Domains/`, not Laravel's default `app/Models/` directory. Confirmed domain model families include Documents, Finance, Governance, Loan, Organization, People, Shareholder, Task and Wallet; root/shared models include authorization, calendar and audit. Domain migrations, permission catalogues and route providers also exist under `arna_core/src/Domains/*` and must be included in the source crosswalk.

This closes the recursive path-manifest refresh requirement only. It does **not** close D01–D30 source ownership, route, model/table, migration, effective-permission or App-page reconciliation. A2 remains OPEN/PARTIAL.
