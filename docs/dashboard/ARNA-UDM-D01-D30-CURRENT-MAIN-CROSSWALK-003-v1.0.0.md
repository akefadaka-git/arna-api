# ARNA D01–D30 Current-Main Source, Permission and Application Crosswalk

**Record:** ARNA-UDM-DOMAIN-CROSSWALK-003  
**Baseline:** API `f9b123b13b0d1115861af71329930658c04f4fe2`; App `a1bcafe76d179f5d13278017b9603952f97cc285`  
**Refreshed:** 2026-12-22 (EAT)  
**Scope:** Static repository source reconciliation. No production database, runtime permission pivot, or live tenant data was queried.  
**Disposition:** D01–D30 catalogue rows reconciled to current-main source evidence; dashboard activation remains individually gated.

## 1. Reconciliation rules

- D01–D30 are business-domain ownership identifiers; DB01–DB30 are dashboard-family/presentation identifiers. They are not a one-to-one mapping.
- Existing domain services remain authoritative. Dashboard providers are read-only projections.
- A source model or route does not establish a certified dashboard metric.
- A listed permission family is a candidate gate only where the canonical permission is actually registered and the relevant policy/scope is enforced. No role grants are inferred from role names.
- Where no canonical permission/source exists, keep the domain node unregistered or disabled. Do not mint permissions or invent data.
- Tenant and legal-entity context must be resolved server-side. Public-site payloads use a separate public-safe projection.
- DB08 remains Platform Administration; DB01 is Global. D08 remains Task & Work Management; Organization & Structure remains a separate unassigned capability.

## 2. D01–D30 source crosswalk

| Domain | Current API source and persistence evidence | Canonical authorization evidence | Current App surface / owning app | Dashboard disposition |
|---|---|---|---|---|
| D01 Strategy & Enterprise Planning | No strategy aggregate/model, migration, provider or API route identified in current API tree. | No D01 permission catalogue identified. | No strategy feature/API identified. | Disabled; no certified strategy data. Future app owner TBD. |
| D02 Enterprise Performance Management | ExecutiveOverviewController is an adjacent read model; no KPI dictionary, EPM schema or certified metric registry. | `dashboard.executive.view` is an entry gate only; widget gates remain independent. | Workspace Executive Overview; not a separate EPM app. | Partial adjacency only; no enterprise KPI widget until owner, formula, source and scope are certified. |
| D03 Corporate Governance & Board | `arna_core/src/Domains/Governance`: governance models, migrations (including current-main `2026_12_16_120000_extend_director_candidate_nomination_form`), routes, elections, meetings, attendance, proxies, authority and committee lifecycle. | Governance permission/role/committee/proxy seeders; `governance.*` and `app.governance.access` families. | Workspace Governance, nomination/eligibility/receipt forms and Election Authority lifecycle panel; Admin election operations; Finance governance-settlement adapter. | Substantial domain foundation, but DB03 Board and DB05 Governance dashboards remain incomplete. Board audience view must be separately authorized. |
| D04 Enterprise Risk Management | No risk register, risk assessment, treatment-plan or control-risk API/persistence family identified. | No D04 permission catalogue. | No risk-management feature/API. | Disabled; platform security events are not ERM. |
| D05 Compliance & Internal Control | No compliance obligation, control-test, attestation or remediation domain identified. Audit/security records are adjacent only. | Audit/security permissions do not constitute compliance permissions. | Admin audit/security review surface only. | Disabled as compliance dashboard; do not relabel audit logs as compliance status. |
| D06 Legal & Regulatory Affairs | No operational legal matters/contracts/regulatory-obligations API or domain schema identified. | No D06 permission namespace identified. | Public Site legal-information routes are static/public content, not legal operations. | Disabled as operational legal dashboard. |
| D07 Project/Programme/Portfolio Management | No project/programme/portfolio model, migration or provider identified. Task records are not project records. | No D07 permission catalogue. | No project portfolio feature/API. | Disabled; do not infer project metrics from tasks. |
| D08 Task & Work Management | `arna_core/src/Domains/Task`: Task model/controller/service/policy; root migrations `2026_11_25_000001_create_d08_task_management_tables`, `2026_11_25_000002_create_task_dependencies_table`; `/api/tasks`. | Core permission catalogue and role grants contain `task.view`, `task.create`, `task.update`, `task.assign` and related task permissions; TaskPolicy and route middleware enforce. | Workspace Tasks; Admin Task Operations. | Partial operational domain; D08 ownership is confirmed. Project linkage and complete workload/SLA semantics remain incomplete. |
| D09 People & Human Capital | `arna_core/src/Domains/People`: Person, EmployeeRecord, PersonDocumentLink, PersonTenantAccess, PersonPolicy, identity/workforce services; root employee/people/tenant-access migrations. | `people.manage` for governed mutations; `people.workforce.view` is a separate tenant-scoped read permission with no default grants. Workforce provider must fail closed. | Workspace People directory/profile; Executive aggregate widget. | Partial People foundation, not full HR lifecycle. No employee-level Executive widget; aggregate count only with independent permission. |
| D10 Shareholder & Ownership | `arna_core/src/Domains/Shareholder`: shareholder, share-class, holding, holding-entry, certificate and register-evidence persistence; domain routes/provider. | Shareholder permission/role seeders; `shareholder.*`, `share_class.*` and own-record policy boundaries. | Workspace Shareholders; Shareholder Portal holdings/certificates. | Strong partial foundation; self-service is own-record scoped. Enterprise/shareholder-wide dashboard metrics require separate authorization and certification. |
| D11 Finance & Accounting | `arna_core/src/Domains/Finance`: ledger, journal, period, dimension, source mapping, FX/consolidation and dividend foundations; Finance provider mounts `/api/finance`. | FinancePermissionCatalogue and role grants; `finance.*`, including `finance.report.view` and `finance.entity.view`; legal-entity policy remains mandatory. | Finance application; FinanceDashboardView and FinanceWorkspaceView. | Partial/substantial; finance widgets must be entity/currency scoped. DB14/DB15 do not imply complete finance/accounting coverage. |
| D12 Treasury & Cash | No separate bank-account, treasury cash-position, liquidity forecast or treasury settlement domain identified. Finance/Wallet are adjacent, not Treasury. | No Treasury-specific permission catalogue. | No Treasury app feature/API. | Disabled as a distinct domain. |
| D13 Loan & Credit | `arna_core/src/Domains/Loan`: loan/product/installment/collateral/restructuring/write-off/status/interest/penalty persistence and provider routes. | Loan permission/role seeders; `loan.*` and own-record policies. | Workspace loan products/list/detail/schedule/statement; Portal own loans. | Partial; underwriting, collection, impairment and arrears governance remain incomplete. Current-main `LoanProductsSeeder` and `LoanProductRulesPolicySeeder` are retired fail-closed seeders that throw if invoked; `DatabaseSeeder` explicitly excludes them. No default loan products or financial terms are provisioned. |
| D14 Wallet & Digital Financial Services | `arna_core/src/Domains/Wallet`: wallets, obligations, payments, allocations, reversals and entries; provider routes. | Wallet permission/role seeders; `wallet.*` with own-record policy semantics. | Workspace Wallet; Portal own wallet. | Partial; external payment rails, custody and settlement coverage incomplete. |
| D15 Procurement & Supplier | No procurement, supplier, tender, purchase-order or receipt model/provider identified. | No D15 permission catalogue. | No App procurement feature/API. | Disabled. |
| D16 Inventory & Supply Chain | No item, warehouse, stock, movement or inventory valuation domain identified. | No D16 permission catalogue. | No App inventory feature/API. | Disabled. |
| D17 Sales, Marketing & CRM | No customer pipeline, opportunity, quotation, order or campaign domain identified. Public content/inquiry features are not CRM. | Public-content review/publication permissions are editorial permissions, not CRM permissions. | Public Site and Admin CMS/public-content management. | Disabled as CRM; public content is not sales pipeline evidence. |
| D18 Operations & Service Delivery | No enterprise service-request, dispatch, SLA or fulfilment domain identified. Task operations and platform integration are narrower capabilities. | Task/platform permissions do not authorize D18 service-delivery data. | Admin Task Operations and platform administration only. | Disabled as a unified D18 dashboard. |
| D19 Enterprise Asset & Facilities | No fixed-asset register, depreciation, maintenance or facilities schema/provider identified. | No D19 permission catalogue. | No App asset/facilities feature. | Disabled. |
| D20 Documents & Records | `arna_core/src/Domains/Documents`: Document, lifecycle/workflow events/aggregate, evidence/signature and retention-related services; root/core migrations; no dedicated domain HTTP provider/route file verified. | DocumentsPermissionCatalogue and DocumentsRolePermissionGrants; file API separately uses `file.*` and object policy. | Workspace Files feature and `/api/files/*`; no complete document-workflow UI/API. | Partial records/files foundation; formal records workflow dashboard disabled pending API/UI integration and source ownership. |
| D21 Communication & Stakeholder Engagement | Announcement/notification models and migrations; root `/api/announcements` and `/api/notifications` routes/controllers. | Tenant membership and distinct manage/approve/publish capabilities; notification access must use its canonical permission/policy. | Workspace Communications/Announcements/Notifications. | Partial internal communications; stakeholder CRM/engagement metrics not established. |
| D22 Calendar, Events & Scheduling | Calendar core, appointment, reschedule and notification-outbox migrations; CalendarController and tenant-scoped routes. | Core `app.calendar.access` plus `calendar.view/create/update/reserve`; the current role map grants app access to platform_admin, tenant_admin, manager, shareholder, board, president, secretary and ceo; calendar.view is granted to manager/shareholder/board/president/secretary/ceo, create/update to manager/secretary/ceo, and reserve to ceo. Authenticated tenant membership and permission middleware remain mandatory. | Workspace Calendar and Appointments; Ethiopian-calendar UI. | Partial scheduling domain; enterprise resource booking and reminder coverage incomplete. |
| D23 Enterprise Reporting & BI | ExecutiveOverviewController and Finance reporting primitives; no semantic layer, certified KPI registry or cross-domain BI engine. | Executive entry permission plus independent Finance/People widget permissions; no general BI permission model. | Workspace Executive Overview and Finance reports. | Partial reporting only; DB29/DB01 enterprise BI not active. |
| D24 IT & Digital Systems | Platform overview, app/domain registries, platform and tenant integration inventory/operations APIs, provider adapters, health checks, webhook/delivery and tenant-connection persistence, plus audit/security APIs; no complete ITSM/CMDB/change-management domain. | `app.admin.access`, `platform.overview.read`, `platform.applications.read`, `platform.domains.read`, plus registered `platform.integrations.read/manage/approve/health_check/webhooks.manage/deliveries.read/deliveries.retry` and tenant `integration.connection.view/manage`, `integration.webhook.view/manage`, `integration.delivery.view/retry`. The integration permissions are registered, but no default role grants for them were found in the current core RolePermissionGrants map; only the super_admin wildcard is evident there. Do not infer platform_admin integration-management access. | Administration app: /admin, /admin/platforms, /admin/domains, /admin/audit-security, Admin Integrations and Tenant Integrations routes. | Partial platform control plane. DB08 remains platform-specific; D24 ITSM is incomplete. |
| D25 Investment & Capital | Shareholder capital/register and Finance legal-entity/dividend/consolidation are adjacent; no investment appraisal/allocation/portfolio domain. | Shareholder/Finance permissions only; no distinct D25 catalogue. | Shareholder Portal and Finance. | Disabled as a separate investment domain; adjacent records cannot be aggregated as portfolio return. |
| D26 Business Development & Partnerships | No partner pipeline, agreement or partnership outcome domain identified. | No D26 permission catalogue. | No App feature/API. | Disabled. |
| D27 Corporate Development & M&A | No target register, due-diligence or M&A transaction domain identified. | No D27 permission catalogue. | No App feature/API. | Disabled. |
| D28 Product, Service & Innovation | Public content may publish product/service-like entries; no product lifecycle or innovation portfolio domain identified. | Editorial/public-content permissions only; no D28 catalogue. | Public Site and Admin CMS. | Disabled as an innovation domain. |
| D29 Grants, Funding & Financing | No funder, grant programme, application, award or grant reporting domain identified. | No D29 permission catalogue. | No App feature/API. | Disabled. |
| D30 Enterprise Investment Asset Portfolio | No investment asset portfolio, valuation, allocation, performance or exit-plan model/provider identified. | No D30 permission catalogue. | No App feature/API. | Disabled. |


## 2.1 Current-main delta from the December 12 audit baseline

The recursive API/App trees were re-fetched at the stated December 22 baseline SHAs and compared path-by-path with the December 12 audit commits. Both trees are complete and non-truncated. No paths were removed from the checked D-domain folders. Relevant additions are:

- API D03 Governance: `2026_12_16_120000_extend_director_candidate_nomination_form.php`.
- App D03 Governance: Director Candidate Application Receipt, Eligibility and Nomination forms, plus Election Authority Lifecycle panel.
- API D24 Platform/IT: eight platform/tenant integration and monitoring migrations, plus Admin Monitoring, Platform Integration Inventory/Operations/Registry, Provider Adapter, and Tenant Integration controllers.
- App D24 Administration: Admin Integrations and Tenant Integrations route pages; the launcher platform-destination adapter was also added.

The current-main source-tree comparison found 98 API blobs and 55 App blobs added relative to the December 12 audit trees, with no blob removals in the full repositories. The API blob count changed from 1,282 to 1,380; the App blob count changed from 630 to 685. These counts are tree-path deltas, not runtime route or production schema counts. D03 and D24 descriptions above incorporate the relevant additions; other D01–D30 rows remain unchanged by this path comparison.

## 3. Application ownership and universal hierarchy links

The five registered application nodes are:

| Application node | Owning application | Domain children / known source domains | Audience and boundary |
|---|---|---|---|
| `app:workspace` | Workspace (ApplicationRegistry slug `app`) | D03, D08, D09, D10, D13, D14, D20, D21, D22; links to authorized Finance views | Personal/team task context and permission-filtered domain entry points. |
| `app:shareholder-portal` | Shareholder Portal (registry slug `portal`) | D10, D13, D14 and own-record slices of other approved domains | Own holdings, certificates, own wallet/loans, candidacy and proxy self-service only. |
| `app:admin` | Administration (registry slug `admin`) | D24; administrative slices of D03, D08, D21 and public-content lifecycle | Platform control-plane permissions; no implicit business-data authorization. |
| `app:finance` | Finance (FinanceApplicationCatalogue slug `finance`) | D11 and separately approved finance-owned projections of D03, D10, D13/D14 | Legal-entity, currency and Finance permission scoped. |
| `app:public-site` | Public Site (UDME logical app ID; no ApplicationRegistry row in current main) | Explicit public content/publication projections; no private D01–D30 payloads | Unauthenticated public projection allowlist only; not an authenticated launcher tile. |


### 3.1 Current ApplicationRegistry reconciliation

The December 22 API main `ApplicationRegistry` declares eight records: `portal`, `finance` (composed from FinanceApplicationCatalogue), `calendar`, `hr`, `admin`, `arna`, `app` and `launcher`. This registry is not identical to the owner-approved five top-level UDME applications. Apply the following mapping; do not automatically promote every launcher registry row into a top-level dashboard app:

- `app` → canonical `app:workspace`; `portal` → `app:shareholder-portal`; `admin` → `app:admin`; `finance` → `app:finance`.
- Public Site is absent from `ApplicationRegistry`; register `app:public-site` in the UDME logical registry with stable logical application ID `public-site`, separate public allowlist and no authenticated launcher exposure. Do not fabricate a platform_applications row as part of dashboard work.
- `calendar` is a registered module with an App route under Workspace. Keep it as a functional/domain child of `app:workspace` (D22), not a sixth top-level application node. Its `app.calendar.access` and `calendar.*` permissions remain authoritative.
- `hr` is registered but `is_frontend_ready=false`; keep its functional node draft/disabled until frontend, data and permission gates pass.
- `arna` is the cross-application ARNA AI assistant service, not a peer dashboard application node. `launcher` is the cross-app entry point, not DB04 and not a dashboard data provider.

The registry flags currently show `is_frontend_ready=true` for `app`, `portal` and `calendar`; `finance`, `admin`, `hr`, `arna` and `launcher` are false. These flags are app-catalogue readiness metadata, not RBAC grants and not a reason to expose unapproved nodes.

Every domain-to-application edge must be stored explicitly in the registry. The table above is a source ownership crosswalk, not authorization to expose every domain to every app. Shared domains may have multiple application adapters, but one authoritative domain owner and one source contract remain canonical.

## 4. Dashboard-family relationship

DB01 Global, DB02 Executive and DB08 Platform are hierarchy nodes, not Dxx business domains. DB03 Board is an Executive audience view; DB04 Workspace remains distinct from the cross-app launcher; DB05 Governance is a domain-family surface. Existing DB01–DB30 identifiers remain stable. Do not infer a DB family from a D number or create a one-to-one mapping. DB14–DB30 domain family targets must be registered only after their source and authorization gates pass.

## 5. Shared source and authorization invariants

1. Domain provider calls existing domain services; it does not issue writes or reproduce business calculations.
2. Every widget checks entry audience, canonical widget permission, trusted tenant, authorized entity/resource scope and data classification.
3. A platform administrator is not automatically authorized to read tenant business metrics.
4. Shareholder portal adapters use own-record policy; no peer shareholder or enterprise-wide disclosure by default.
5. Finance results preserve entity/currency boundaries; no cross-entity/currency consolidation without separately approved contract.
6. Workforce provider requires explicit `people.workforce.view`; no default role/user grants. `people.manage` is not equivalent.
7. Unimplemented domains remain absent from discovery; no placeholder widget with fabricated zero.
8. Public Site projection is separate, allowlisted, publication-state checked and never shares private dashboard caches.
9. Cache keys include principal, tenant, entity, audience, application, widget, period and schema version; sensitive responses default private/no-store.
10. Audit configuration mutations and provider denials without leaking hidden node/widget metadata to clients.

## 6. Residual verification boundary

This crosswalk reconciles current-main recursive Git trees and checked-in source, migration, seeder, permission, route and App feature evidence. It does not prove:
- effective production role/user permission pivots;
- live route registration in production;
- actual tenant/entity row counts or data completeness;
- certified formulas/targets for enterprise KPIs;
- approval of any new role grant or public metric;
- completeness of every lifecycle workflow.

Those are separate runtime, owner and production-readiness gates. A2 is source-reconciled for this static crosswalk, but domain activation remains gated per row.
