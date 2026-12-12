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


## 10. D01-D30 source evidence matrix — exact current-main trees

Baseline: API e8e4c4a68b3e67c9f4bf2dfb4bfdde214cc39f2f; App 229e397e8a82814d8198c9226108b90e66b159ab. Full non-truncated recursive manifests are preserved in docs/dashboard/manifests/ in both repositories. "Not found" means no current-main source evidence for the capability was found.

| ID | API models / migrations / routes / middleware | Seeder and permission evidence | App page/API ownership | Status |
|---|---|---|---|---|
| D01 Strategy & Enterprise Planning | No strategy model, schema, provider or route. | No D01 permission catalogue. | No strategy feature/API. | Not implemented; DB06 absent. |
| D02 Enterprise Performance Management | ExecutiveOverviewController is only an adjacent read model; no EPM/KPI schema. | dashboard.executive.view; no certified KPI catalogue. | /executive-overview -> ExecutiveOverviewView -> executive-overview/api.ts -> GET /api/dashboard/v1/overview. | Partial adjacency only; DB07 absent. |
| D03 Governance & Board | Governance provider; 26 models, 25 domain migrations; governance Routes/api.php covers bodies, terms, positions, appointments, meetings, elections, proxies and candidate cases. | Governance application/permission/role/committee/proxy seeders in ArnaBaselineSeeder; governance.* and app.governance.access. | Workspace governance views; governance/api.ts, attendance-api.ts, election-api.ts, proxy-api.ts; Admin election pages; Finance settlement adapter. | Partial/substantial; DB03/DB05 dashboards absent. |
| D04 Enterprise Risk | No ERM register, control assessment or treatment-plan domain. | No D04 permissions; platform security events are not ERM. | No ERM page/API. | Not implemented; DB11 absent. |
| D05 Compliance & Internal Control | No compliance obligations/testing/remediation domain; platform audit/security records exist. | Audit/security grants do not form a compliance catalogue. | Admin /admin/audit-security only. | Not implemented as compliance; DB10 absent. |
| D06 Legal & Regulatory | No legal case, contract register or regulatory-obligation domain. | No D06 permission namespace. | Public /legal and /legal/:slug static Legal Center routes; no legal operations API. | Not implemented operationally. |
| D07 Project/Programme/Portfolio | No project or portfolio model/schema/provider. Tasks are not project management. | No D07 permission catalogue. | No project feature/API. | Not implemented. |
| D08 Task & Work | Task model; root migrations 2026_11_25_000001_create_d08_task_management_tables and 2026_11_25_000002_create_task_dependencies; TaskController, TaskPolicy, /api/tasks. | Core PermissionCatalogue and RolePermissionGrants define task.*; route middleware uses task.view/create/update/assign. | /tasks -> TaskWorkspaceView -> tasks/api.ts; Admin /admin/tasks -> AdminTaskOperationsRoute. | Partial; task lifecycle present, project linkage/DB04/DB26 incomplete. D08 ownership confirmed. |
| D09 People & Human Capital | Person, EmployeeRecord, PersonDocumentLink, PersonTenantAccess; root migrations for employees, people, domain links, tenant access and document links; PersonController /api/people. | Core catalogue people.manage and people.workforce.view; protected mutations require people.manage; workforce provider fail-closed. | /people and /people/:publicId -> PeopleDirectoryView/PeopleProfileView -> people/api.ts; Executive workforce widget. | Partial; no full HR lifecycle/DB25. |
| D10 Shareholder & Ownership | 9 models, 7 domain migrations; registered Shareholder provider loads schema/routes at /api/shareholders. | Shareholder permission/role seeders in baseline; shareholder.* and share_class.*. | Workspace shareholder views/forms and Portal holdings/certificates; shareholders/api.ts/service.ts. | Partial/strong foundation; DB20 dashboard absent. |
| D11 Finance & Accounting | 22 models, 26 migrations; registered Finance provider mounts /api/finance; ledger, journals, periods, dimensions, source mappings, FX/consolidation and dividends. | FinancePermissionCatalogue/RolePermissionGrants compose into core RBAC; finance.*; CoA seeder in DatabaseSeeder. | Finance host, FinanceDashboardView/FinanceWorkspaceView; finance/api.ts. | Partial/substantial; statements/consolidation/DB14-15 incomplete. |
| D12 Treasury & Cash | No separate treasury/bank/cash-position/forecasting domain. Finance ledger/FX and Wallet are adjacent, not Treasury. | No Treasury permission catalogue. | No Treasury page/API. | Not implemented; DB17 absent. |
| D13 Loan & Credit | 9 models, 9 migrations; registered Loan provider mounts /api/loans; products, installments, collateral, restructuring, write-off and accruals. | Loan permission/role seeders in baseline; loan.* and own-record policies. | Workspace loan list/detail/products/schedule/statement and Portal my/loans; loans/api.ts. | Partial; underwriting/collections/impairment gaps. |
| D14 Wallet & Digital Finance | 6 models, 6 migrations; registered Wallet provider mounts /api/wallets; obligations, payments, allocations, reversals and entries. | Wallet permission/role seeders; wallet.* with own-record policy semantics. | Workspace wallet views/forms and Portal my/wallet; wallet/api.ts. | Partial; external rails/custody/settlement gaps. |
| D15 Procurement & Supplier | No procurement/supplier model, migration, provider or route. | No D15 permission catalogue. | No App feature/API. | Not implemented; DB18 absent. |
| D16 Inventory & Supply Chain | No stock/warehouse/supply-chain domain. | No D16 permission catalogue. | No App feature/API. | Not implemented; DB19 absent. |
| D17 Sales/Marketing/CRM | No sales pipeline/customer/campaign/CRM domain. Public corporate content supports business/service/marketplace entries and inquiries only. | Public-content review permissions are editorial, not CRM. | Public-site/public-content and Admin CMS; public-content/api.ts. | Not implemented as CRM; DB28 absent. |
| D18 Operations & Service Delivery | No enterprise service-delivery/SLA/dispatch domain; Admin task operations and platform integration are narrower. | Task/platform permissions do not create D18 grants. | Admin Task Operations/platform administration only. | Not implemented as unified domain. |
| D19 Asset & Facilities | No fixed-asset, depreciation, maintenance or facilities domain. | No D19 permission catalogue. | No App feature/API. | Not implemented; asset dashboard absent. |
| D20 Documents & Records | Documents domain has 4 models and workflow/signature/evidence services; 3 central migrations for registry/numbering, workflow aggregate, immutable evidence/signing. CoreServiceProvider binds services; no separate Documents provider or dedicated HTTP route file. | Documents permission catalogue and grants composed into core RBAC; File API uses file permissions and object policy. | Files feature -> files/api.ts -> /api/files/*; no dedicated document-workflow UI/API. | Partial; file management and backend workflow foundation, no formal HTTP/UI/dashboard integration. |
| D21 Communication & Stakeholder | Announcement/notification models and migrations; root /api/announcements and /api/notifications routes; announcement lifecycle controller. | Tenant membership; controller separates manage/approve/publish. | Communications/announcements and notifications views; communications/api.ts and notifications/api.ts. | Partial internal communication; stakeholder engagement/DB13 incomplete. |
| D22 Calendar & Scheduling | 4 Calendar core migrations plus appointment/reschedule migrations; CalendarController and tenant-scoped /api/calendar routes. | Core calendar.view/create/update/reserve; auth + password-change + tenant membership + permission middleware. | /calendar and /appointments; calendar/api.ts and appointments/api.ts; Ethiopian calendar UI. | Partial; enterprise scheduling/reminders/DB30 incomplete. |
| D23 Reporting & BI | ExecutiveOverviewController and Finance report primitives; no semantic layer, KPI registry, composition registry or certified cross-domain metrics. | dashboard.executive.view and frozen audience; Finance/People widgets separately permission/scope gated. | ExecutiveOverviewView and executive-overview/api.ts; Finance reporting views. | Partial Executive Overview only; DB29/DB01 absent. |
| D24 IT & Digital Systems | Platform Admin overview, application registry, domain inventory, audit/security APIs and platform RBAC; no full ITSM/CMDB/change-management domain. | app.admin.access, platform.overview.read, platform.applications.read, platform.domains.read, audit/security permissions; platform overview platform-scoped/no-store. | /admin, /admin/platforms, /admin/domains, /admin/audit-security. | Partial control-plane; DB08 partial, ITSM absent. |
| D25 Investment & Capital | Shareholder capital/register and Finance legal-entity/dividend/consolidation are adjacent; no investment appraisal/portfolio/capital allocation domain. | Only Shareholder/Finance permissions; no distinct D25 catalogue. | Shareholder and Finance pages/APIs; no investment route. | Not implemented as distinct domain. |
| D26 Business Development & Partnerships | No partner pipeline/agreement/business-development domain. | No D26 permissions. | No App feature/API. | Not implemented. |
| D27 Corporate Development & M&A | No M&A target/due-diligence/transaction domain. | No D27 permissions. | No App feature/API. | Not implemented. |
| D28 Product/Service/Innovation | Public content can publish service/product-like entries; no product lifecycle or innovation portfolio domain. | Editorial permissions only; no D28 grants. | Public-site/public-content only. | Not implemented as domain. |
| D29 Grants/Funding/Financing | No grant/funder/application/award domain. | No D29 permissions. | No App feature/API. | Not implemented. |
| D30 Investment Asset Portfolio | No portfolio/valuation/performance/allocation model or provider. | No D30 permissions. | No App feature/API. | Not implemented. |

### 10.1 Cross-cutting provider, migration, seeder and middleware reconciliation

- bootstrap/providers.php registers Shareholder, Wallet, Loan, Governance and Finance providers. Each loads its own migration directory and mounts its domain Routes/api.php. CoreServiceProvider loads arna_core/src/Migrations. Root/core migrations must therefore be reconciled with domain-local migrations.
- DatabaseSeeder -> ArnaCoreSeeder -> ArnaBaselineSeeder establishes tenant/application/RBAC reference data before business seeders. Core PermissionCatalogue composes Finance and Documents definitions and includes core People, Task and Calendar permissions. RolePermissionGrants composes domain grants. ArnaBaselineSeeder explicitly runs Shareholder, Wallet, Loan and Governance permission/role seeders. Finance chart-of-accounts and Loan products run later in DatabaseSeeder.
- Organization & Structure is a separate unassigned capability: OrganizationUnit, OrganizationAssignment and OrganizationAuditEvent models; root migration 2026_10_28_000002_create_organization_units_table; OrganizationController and /api/organization/units. Tenant-member middleware and hierarchy policy apply. No Organization permission catalogue/seeder or App management page was found. It is not D08.
- Current main has no verified DashboardFamilyRegistry, DashboardCompositionEngine, GET /api/dashboard/v1/registry or family composition route; App has no /dashboards family route. DB01-DB30 remain specification/catalogue, not a runtime registry.
- Route guards are not substitutes for API authorization. Every future widget provider must enforce permission, tenant/entity/currency scope, freshness, lineage, private no-store and fail-closed semantics.
- This is static repository-source reconciliation. Effective production DB grants, production row counts and runtime route list were not inspected and remain a pre-production verification gate.

### 10.2 A2 disposition

A1 hierarchy/catalogue frozen; exact non-truncated API/App manifests committed; D01-D30 models/migrations/providers/routes/seeders/permissions and App page/API ownership reconciled; Organization & Structure kept unassigned; runtime-registry absence recorded; PR #305/#191 separately reconciled; updated-head documentation CI passed.

A2 is CLOSED for repository architecture and source-level audit. Production RBAC grants and runtime route registration remain a later release gate. This authorizes A3 preparation only, not code merge, deployment, migrations, permission grants or production activation.
