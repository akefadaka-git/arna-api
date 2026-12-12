# ARNA Dashboard Master Implementation Plan

**Document ID:** ARNA-DASH-MASTER-PLAN-001  
**Version:** 1.0.0  
**Status:** Owner-authorized planning baseline; A2 source closure remains a pre-A3 gate  
**Date:** 2026-12-12  
**Canonical owner:** `akefadaka-git/arna-api`  
**App companion:** `docs/dashboard/ARNA-DASHBOARD-APP-INTEGRATION-PLAN-001-v1.0.0.md` in `arna-app`

## 1. Purpose

Deliver one coherent dashboard system for Maale Arna Smart System across the Global enterprise view, governing audiences, platform applications, 30 dashboard families, 30 business domains, departments, and functional pages.

This plan does not claim the 30 families or 30 domains are already implemented. It separates:
- existing current-main functionality;
- candidate code on unmerged branches;
- proposed dashboards and pages;
- integration and authorization prerequisites;
- exact-SHA acceptance and deployment gates.

## 2. Target hierarchy

| Level | Surface | Primary audience | Responsibility |
|---|---|---|---|
| L0 | Global Enterprise Dashboard (DB01) | Owner / General Manager | Authorized, reconciled enterprise-wide intelligence |
| L1 | Executive (DB02), Board (DB03), Platform Admin (DB08), Operations | Approved governing/operating audiences | Strategic oversight, governance, control plane and execution |
| L2 | Application dashboards | App owners and users | Workspace, Shareholder Portal, Finance, Administration and other application experiences |
| L3 | Domain dashboards | Domain owners/managers | Domain-specific KPIs, work queues, exceptions and reports |
| L4 | Department/unit dashboards | Department heads and team leads | Scoped performance, workload, targets and approvals |
| L5 | Functional pages/widgets | Authorized process users | Registers, profiles, transactions, workflows, reports and settings |

**Terminology:** DB08 is the Platform Administration dashboard family. It is distinct from DB01 Global enterprise intelligence. DB04 Workspace is distinct from the cross-application launcher. DB26 Departmental is distinct from DB04 Workspace.

## 3. Architecture rules

1. One versioned server-owned dashboard-family registry and widget/provider contract set serves all families.
2. API domain services remain authoritative for business records, calculations, lifecycle and policy.
3. Dashboard providers are read-only projections; no domain writes or approvals from dashboard composition.
4. Every widget independently enforces permission, tenant, entity, resource/object policy and data sensitivity.
5. Tenant context is derived from trusted authenticated server context; browser-supplied tenant/entity IDs are filters only, never authority.
6. Cross-tenant, cross-entity and cross-currency aggregation is denied unless an explicit approved consolidation contract exists.
7. Registry metadata never discloses hidden families, unavailable widget keys, permission slugs or denial reasons.
8. Missing/unverified owner, source, metric formula, permission or route means the provider remains disabled.
9. Every value carries source domain/key, calculation/schema version, generated/observed time and freshness state.
10. Partial provider failure is explicit; missing data is not rendered as zero.
11. Cache keys and cache lifetimes must include the complete authorization and data scope; sensitive responses default to `private, no-store`.
12. App route guards improve navigation UX; API policies remain authoritative.
13. Identity, role, permission or tenant changes clear sensitive client state and discard stale requests.
14. Amharic-first content, English alternative, Ethiopian-calendar-first date rendering and ARNA shared design tokens remain consistent.
15. No dashboard family is activated by a navigation tile alone.

## 4. Dashboard family catalogue DB01–DB30

The DB catalogue is a presentation catalogue. It is not the business-domain catalogue D01–D30 and does not imply one-to-one ownership.

| ID | Dashboard family | Current-main status | Target composition |
|---|---|---|---|
| DB01 | Global Dashboard | Not built | Executive, finance, workforce, shareholder, operations, risk and strategy projections after certification |
| DB02 | Executive Dashboard | Partial; `/executive-overview` exists | Strategy, financial results, people, operations, risks, decisions and entity-scoped drilldowns |
| DB03 | Board Dashboard | Not built; Governance/Board pages exist | Board papers, resolutions, meetings, decisions, strategic oversight and risk |
| DB04 | Workspace Dashboard | Feature launcher exists; not a metrics dashboard | Personal work queue, assigned tasks, approvals, calendar, notifications and authorized shortcuts |
| DB05 | Governance Dashboard | Governance pages exist; unified dashboard not built | Governing bodies, authority, meetings, resolutions, attendance and delegations |
| DB06 | Strategy & Planning Dashboard | Not built | Strategic objectives, initiatives, plans, milestones and review cycles |
| DB07 | Performance & KPI Dashboard | Not built; no certified KPI catalogue | Approved metric dictionary, targets, scorecards, variance and corrective actions |
| DB08 | Platform Administration Dashboard | Partial; `/admin` platform overview exists | Platform health, users, tenants, apps, access, domains, integrations and administrative exceptions |
| DB09 | Security & Access Dashboard | Audit/security page exists; unified dashboard not built | Identity, MFA/session posture, roles, permissions, access review and security events |
| DB10 | Audit & Compliance Dashboard | Audit page exists; compliance domain not built | Audit evidence, control tests, findings, compliance obligations and remediation |
| DB11 | Risk Management Dashboard | Not built | Risk register, exposure, assessment, controls, treatment and incident trends |
| DB12 | System Health Dashboard | Health endpoint exists; dashboard not built | API, database, queues, jobs, storage, service availability and SLOs |
| DB13 | Notifications & Communication Dashboard | Communication/announcement pages exist | Inbox, delivery, announcements, correspondence and engagement |
| DB14 | Finance Dashboard | Finance workspace exists; dedicated dashboard incomplete | Financial position, cash, receivables/payables, entity results and close status |
| DB15 | Accounting Dashboard | Accounting functionality exists inside Finance; dashboard not built | GL, journals, periods, trial balance, reconciliations and statements |
| DB16 | Budget Dashboard | Not built | Budget allocation, commitments, execution, variance and reforecast |
| DB17 | Treasury & Cash Dashboard | Not built | Cash position, bank accounts, liquidity, payments and reconciliation |
| DB18 | Procurement Dashboard | Not built | Requisitions, sourcing, tenders, purchase orders, suppliers and delivery |
| DB19 | Inventory & Asset Dashboard | Not built | Stock, warehouses, asset register, movement, valuation and maintenance |
| DB20 | Shareholders Dashboard | Shareholder pages/portal exist; dashboard not built | Register, holdings, share classes, certificates, transfers and ownership changes |
| DB21 | Election Dashboard | Election workflows/pages exist; dashboard not built | Eligibility, nominations, candidate cases, proxies, milestones and certified outcomes |
| DB22 | General Assembly Dashboard | Governance meeting pages exist; dashboard not built | Notices, agenda, attendance, quorum, resolutions and minutes |
| DB23 | Corporate Records Dashboard | Files/Documents foundation exists; formal dashboard/provider incomplete | Records register, document lifecycle, signatures, retention and legal hold |
| DB24 | Dividends & Share Capital Dashboard | Shareholder/Finance data foundations exist; dashboard not built | Capital, issuance, transfers, dividend declarations, payable and payment status |
| DB25 | HR & Workforce Dashboard | People directory and aggregate workforce provider exist; dedicated dashboard not built | Workforce, employee lifecycle, attendance, recruitment, leave and payroll interfaces |
| DB26 | Departmental Dashboard | Not built; Organization ownership remains unresolved | Department scorecards, budgets, staffing, workload, risks and approvals |
| DB27 | Project & Operations Dashboard | Task workspace and Admin task operations exist; project dashboard not built | Project portfolio, work orders, milestones, tasks, service delivery and SLAs |
| DB28 | Sales & Marketing Dashboard | Not built | Customer pipeline, sales, quotations, orders, campaigns and conversion |
| DB29 | Reports & Analytics Dashboard | Domain reports exist; enterprise BI not built | Certified report catalogue, semantic models, exports, schedules and lineage |
| DB30 | Calendar & Meetings Dashboard | Calendar/appointments and Governance meeting pages exist | Events, meetings, appointments, reservations, reminders and resource availability |

### DB status interpretation

- **Implemented surface** does not mean complete dashboard family.
- **Partial** means a real route, API or page exists but full family composition, data coverage or acceptance is incomplete.
- **Not built** means no verified operational dashboard on current main.
- Candidate PR code is not current-main implementation until it is reconciled, accepted and merged.

## 5. Business-domain D01–D30 and page catalogue

The Owner's recorded disposition is **D08 = Task & Work Management**. The older Organization & Structure assignment is superseded. Organization & Structure remains a separate unassigned capability; do not reassign it to D08 or another domain by inference.

| Domain | Domain name | Target dashboard and functional pages |
|---|---|---|
| D01 | Corporate Strategy & Enterprise Planning | Strategy overview; strategic objectives; initiatives; annual/long-range plans; milestones; strategy reviews; decision log |
| D02 | Enterprise Performance Management | Performance overview; KPI dictionary; targets; scorecards; periods; variance; corrective actions |
| D03 | Corporate Governance & Board Management | Governance overview; governing bodies; members/terms; authority/delegations; meetings; board papers; resolutions; decisions; proxies; elections |
| D04 | Enterprise Risk Management | Risk dashboard; risk register; assessments; heatmaps; control mapping; treatments; incidents; residual exposure |
| D05 | Compliance & Internal Control Management | Compliance overview; obligations; control library; control tests; attestations; findings; remediation; compliance calendar |
| D06 | Legal & Regulatory Affairs | Legal dashboard; matters; contracts; regulatory obligations; claims/disputes; legal opinions; deadlines and evidence |
| D07 | Project, Programme & Portfolio Management | Portfolio overview; business cases; projects; programmes; milestones; budgets; resources; benefits; stage gates |
| D08 | Task & Work Management | Work overview; task board; personal/team queues; task details; assignments; deadlines; dependencies; status history; workload and SLA |
| D09 | People & Human Capital Management | Workforce overview; people directory; profiles; employee records; contracts; attendance; leave; recruitment; learning; payroll interface |
| D10 | Shareholder & Ownership Management | Shareholder overview; register; profiles; holdings; share classes; certificates; transfers; imports/reviews; ownership history; own holdings |
| D11 | Finance & Accounting Management | Finance overview; entities; chart of accounts; journals; periods; trial balance; statements; dimensions; subledgers; mappings; close/reconciliation |
| D12 | Treasury & Cash Management | Treasury overview; cash position; bank accounts; mandates/signatories; transfers; liquidity forecasts; settlement; bank reconciliation |
| D13 | Loan & Credit Management | Loan portfolio; applications; products; underwriting; approvals; disbursements; schedules; repayments; collections; arrears; collateral; statements |
| D14 | Wallet & Digital Financial Services | Wallet overview; wallet registry; balances; entries; obligations; payments; allocations; reversals; settlement/reconciliation |
| D15 | Procurement & Supplier Management | Procurement overview; requisitions; sourcing; tenders; quotations; evaluations; purchase orders; suppliers; contracts; receipts |
| D16 | Inventory & Supply Chain Management | Inventory overview; item catalogue; warehouses; stock on hand; receipts; issues; transfers; reservations; counts; valuation |
| D17 | Sales, Marketing & Customer Relationship Management | Sales overview; customers; leads; opportunities; quotations; orders; invoices; campaigns; pipeline; conversion |
| D18 | Operations & Service Delivery Management | Operations overview; service requests; work orders; dispatch; fulfilment; SLAs; incidents; service quality; operational exceptions |
| D19 | Enterprise Asset & Facilities Management | Asset overview; asset register; locations; custody; maintenance; inspections; depreciation interface; disposal; facilities |
| D20 | Documents & Records Management | Records overview; register; document types; metadata; versions; workflows; signatures; retention; legal hold; archive |
| D21 | Communication & Stakeholder Engagement | Communication overview; inbox; announcements; recipient groups; delivery; correspondence; engagement; feedback; preferences |
| D22 | Calendar, Events & Scheduling Management | Calendar overview; calendars; events; attendees; appointments; reservations; reminders; resource booking; meeting links |
| D23 | Enterprise Reporting & Business Intelligence | BI overview; report catalogue; metric dictionary; semantic models; certified datasets; schedules; exports; lineage; data quality |
| D24 | Information Technology & Digital Systems Management | IT overview; applications; integrations; service health; incidents; access posture; change records; backups; queues; deployment status |
| D25 | Investment & Capital Management | Investment overview; proposals; capital allocations; valuations; approvals; returns; funding; portfolio performance |
| D26 | Business Development & Strategic Partnerships | Business development overview; partners; opportunities; agreements; pipeline; engagement; partnership outcomes |
| D27 | Corporate Development, Mergers & Acquisitions | Corporate development overview; target register; deal pipeline; due diligence; valuations; approvals; integration plans |
| D28 | Product, Service & Innovation Management | Innovation overview; product/service portfolio; ideas; roadmap; stage gates; pilots; releases; adoption and feedback |
| D29 | Grants, Funding & Financing Management | Funding overview; programmes; opportunities; applications; awards; milestones; disbursements; reporting and compliance |
| D30 | Enterprise Investment Asset Portfolio | Portfolio overview; asset register; valuations; performance; exposure; liquidity; risk; exit/realization plans |

**Domain page rule:** The list is a target catalogue. A page is not authorized for implementation until the A2 crosswalk confirms source ownership, model/table, migration, route, permission, resource policy, accountable owner and API contract. Domain pages may be split into submodules without inventing new Dxx identifiers.

## 6. Platform/application integration map

| Application surface | Existing current-main pages | Dashboard integration target |
|---|---|---|
| Workspace | Feature dashboard, launcher, Executive Overview, communications, announcements, files, shareholders, share classes, wallets, loans, loan products, people, governance, tasks, calendar, appointments, Finance workspace and account | Personal workspace overview and role-scoped domain dashboard directory |
| Shareholder Portal | Home, holdings, certificates, wallet, loans, candidacy, candidate cases, proxies, account | Shareholder self-service dashboard; own-record only |
| Administration | Platform overview, applications, domains, task operations, audit/security, elections, public content, corporate site, public layout and account | Platform control-plane dashboard; separate global platform metrics from tenant business metrics |
| Finance | Entities, accounts, periods, journals, trial balance, dimensions, source mappings and related panels | Dedicated Finance and Accounting dashboards |
| Public corporate site | Published homepage/content, legal pages and public layout experiences | Public analytics must remain private and permission-gated in Admin; no private dashboard exposure on public host |

The application launcher answers “which application may I access?” Workspace `/dashboard` answers “which workspace features may I use?” The Global dashboard answers “how is the enterprise performing?” These surfaces must remain distinct.

## 7. Shared widget and API contracts

Every widget contract must define:

- Stable widget ID and semantic contract/schema version.
- Owning domain and accountable data owner.
- Metric definition, formula, unit, currency and aggregation rule.
- Authoritative API/service/query source and source table lineage.
- Required entry audience and independent widget permission.
- Tenant, legal-entity, department, object and own-record scope.
- Sensitivity classification and allowed aggregation threshold.
- Generated time, source observation time, freshness/SLO and stale-data behavior.
- Completeness and partial-failure semantics.
- Cache policy and invalidation behavior.
- Drilldown route and its independent authorization.
- Tests for positive access, denial, revocation, cross-tenant/entity isolation and no hidden metadata.

### Required common dashboard controls

- Tenant/entity selector only where authorized.
- Date range and calendar preference.
- Search/filter and saved views where appropriate.
- KPI cards, charts, tables, trends and exception queues.
- Loading, empty, forbidden, unavailable and partial-data states.
- Drilldown links to authoritative domain pages.
- Export/report controls only with separate permissions.
- Responsive mobile/tablet/desktop layouts and keyboard accessibility.

## 8. Implementation waves

A3 starts only after A2 closure. Do not implement 30 disconnected dashboards.

| Wave | Families/domains | Deliverable and dependency |
|---|---|---|
| A3.0 | Shared foundation | Versioned registry, provider contracts, composition engine, audience resolver, permission matrix, tenant/entity context, widget renderer and error/freshness states |
| A3.1 | DB02 Executive + DB08 Administration | Complete current Executive providers; finish platform overview/application/domain/admin pages; separate tenant and platform scopes |
| A3.2 | DB04 Workspace + DB30 Calendar + DB27/D08 work operations | Personal work queue, tasks, calendar/appointments, task operations and departmental drilldown |
| A3.3 | DB14 Finance + DB15 Accounting + DB16 Budget + DB17 Treasury | Finance/GL source certification first; budget and treasury only after their own source and permissions exist |
| A3.4 | DB20 Shareholders + DB21 Elections + DB22 General Assembly + DB23 Records + DB24 Capital/Dividends | Shareholder and Governance authority boundaries; Finance owns dividend payable accounting; no ballot activation by dashboard code |
| A3.5 | DB25 Workforce + DB26 Departmental + DB18 Procurement + DB19 Inventory/Assets + DB28 Sales | Domain owner, steward, source, permissions and data-quality contracts before widgets |
| A3.6 | DB05 Governance + DB03 Board + DB06 Strategy + DB07 KPI | Board disclosure and strategy/KPI approvals; no unapproved metrics |
| A3.7 | DB09 Security + DB10 Audit/Compliance + DB11 Risk + DB12 System Health + DB13 Communications | Separate platform security/audit from tenant compliance and risk management |
| A3.8 | DB29 Reports/Analytics + DB01 Global | Certified semantic layer, reconciled metrics and freshness SLOs; Global activates last after providers pass |

The order is dependency-led, not a promise that all listed domains already have source data. If a domain fails A2 readiness, its family remains disabled and later waves continue only where dependencies permit.

## 9. A4 acceptance gates

A family is accepted only when all applicable evidence is recorded against its exact implementation SHA:

1. API schema/contract tests and provider unit tests.
2. Positive and negative audience/permission tests.
3. Tenant, legal-entity, department, object and own-record isolation.
4. Revocation, stale-cache and client state-clearing tests.
5. Source-to-widget calculation reconciliation and boundary cases.
6. No fabricated zeroes; partial/unavailable semantics verified.
7. Freshness timestamp and lineage assertions.
8. No hidden widget/family/permission metadata disclosure.
9. Frontend type-check and all relevant platform production builds.
10. Browser tests for loading, empty, error, filters, drilldowns and tenant switching.
11. Responsive and accessibility tests.
12. Exact-SHA GitHub Actions run IDs, full job logs, skipped-step review and artifact evidence.

A successful predecessor SHA is not evidence for a newer head. A PR being merged does not itself constitute A4 acceptance.

## 10. A5 release boundary

- A4 acceptance does not itself authorize merging or production deployment.
- Merge only after exact-head verification and explicit merge authorization.
- API dependencies must be integrated before dependent App changes.
- Preserve existing branch/PR history; do not merge stale divergent dashboard branches wholesale.
- Prepare production migration/seeding instructions only after schema and permissions are separately approved.
- Production deployment remains the Owner's separately controlled Plesk operation.
- No production role grants, migrations, seeders, provider mutations or deployment are part of this plan.

## 11. Immediate pre-A3 checklist

- [ ] Refresh full recursive API/App manifests at `e8e4c4a68b3e67c9f4bf2dfb4bfdde214cc39f2f` and `229e397e8a82814d8198c9226108b90e66b159ab`.
- [ ] Refresh D01–D30 source/route/model/table/migration/permission/owner crosswalk.
- [ ] Confirm D08 Task & Work Management; retain Organization & Structure as unassigned.
- [ ] Keep Workforce widget fail-closed absent approved grant.
- [ ] Reconcile API #305 and App #191 without importing duplicate routes or unreviewed integration migrations.
- [ ] Rebuild the registry/composition candidate on fresh current-main branches.
- [ ] Keep all unverified families disabled.
- [ ] Approve the first A3 vertical slice and exact test matrix before coding.

## 12. Governance and change control

This document establishes the planning baseline and does not authorize runtime implementation, permissions, migrations, merging or deployment. Any change to the frozen Executive audience, D08 ownership, cross-tenant aggregation, data classification or domain ownership requires explicit Owner disposition and an updated versioned record.
