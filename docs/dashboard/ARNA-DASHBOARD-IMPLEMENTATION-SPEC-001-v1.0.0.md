# ARNA Dashboard Implementation Specification and A2 Inventory

**Document ID:** ARNA-DASHBOARD-IMPLEMENTATION-SPEC-001  
**Version:** 1.0.0  
**Status:** Current-main reconciliation baseline; implementation contract for A3 after A2 disposition  
**Reconciliation date:** 2026-12-02  
**Authority:** ARNA Owner-approved governance and security decisions; frozen Executive Overview audience policy  
**Canonical location:** API repository, `docs/dashboard/ARNA-DASHBOARD-IMPLEMENTATION-SPEC-001-v1.0.0.md`

## 1. Purpose and precedence

This document is the single authoritative specification for the ARNA dashboard catalogue, dashboard registry, provider contracts, permission boundaries, source ownership and implementation sequence.

It supersedes the divergent historical dashboard/P0 drafts as the implementation reference, while preserving their still-valid decisions and evidence. It does not claim that 30 dashboard families are implemented. It does not authorize new production grants, database mutations, merge to `main`, deployment, or changes to the frozen Executive Overview audience.

The 30 dashboard families are a presentation catalogue. They are not a replacement for the frozen D01–D30 business-domain catalogue and are not a one-to-one mapping to those domains. A dashboard consumes authorized projections from domain-owned sources; it never becomes a second system of record.

### 1.1 Current-main source baselines

| Repository | Current `main` SHA | Evidence |
|---|---|---|
| `akefadaka-git/arna-api` | `25aeec0733751de6f44b831661b77dfc0b5aca7e` | API route, controller, provider, policy, model and seeder files inspected at this head |
| `akefadaka-git/arna-app` | `d198bfbe90bc79f1a7d5d00142274782fcc6bf6b` | Workspace route tree, route guards, dashboard components and executive API contract inspected at this head |

This revision was created from API `main`, not from the stale `docs/p0-enterprise-integration-baseline-001` branch. The P0 baseline branch is historical input only. Previously inspected divergence: 5 commits ahead / 733 behind API `main`. The prior admin integration branches are also divergent and are not source-of-truth implementation bases.

## 2. Architecture decisions

1. One shared dashboard registry and composition architecture serves all dashboard families.
2. Domain APIs, models, policies, services and event contracts remain authoritative for business data and rules.
3. Dashboards use read-only providers and read models. A dashboard provider must not post journals, approve transactions, mutate shareholder records, or perform domain commands.
4. A dashboard entry permission is not permission to read every widget. Each provider independently enforces its domain permission, tenant scope, legal-entity scope and resource policy.
5. The server derives tenant context from authenticated trusted context. A browser-supplied tenant or entity identifier is never sufficient authorization.
6. Cross-tenant and cross-entity aggregation is denied by default. Any future consolidation needs explicit domain policy, approved audience, source reconciliation and audit evidence.
7. The registry contains metadata and contracts, not copied business facts.
8. Unknown or unverified permission, model/table owner, migration, route contract or data scope means the provider remains disabled and its widget is omitted.
9. Existing Executive Overview routes, audience and security behavior are compatibility constraints; do not widen them as part of registry implementation.
10. One dashboard family may compose multiple domain providers; one domain may serve multiple dashboard families.

## 3. Canonical dashboard family catalogue

| ID | Family | Principal use | Initial delivery status |
|---|---|---|---|
| DB01 | Global Dashboard | Authorized enterprise overview | Proposed; no verified implementation |
| DB02 | Executive Dashboard | CEO and executive oversight | Existing Executive Overview is the first partial vertical slice |
| DB03 | Board Dashboard | Board oversight and decisions | Proposed; no verified unified dashboard |
| DB04 | Workspace Dashboard | Individual tasks, responsibilities and work | Existing workspace launcher is not a metrics dashboard |
| DB05 | Governance Dashboard | Authority, delegations, resolutions and meetings | Domain UI/API surfaces exist; unified dashboard not verified |
| DB06 | Strategy & Planning Dashboard | Strategy, priorities and plans | Proposed |
| DB07 | Performance & KPI Dashboard | Targets, KPIs and results | Proposed |
| DB08 | Admin Dashboard | Platform and tenant administration | Admin APIs/features exist in part; unified dashboard not verified |
| DB09 | Security & Access Dashboard | Identity, authorization and security controls | Admin/security route foundations exist; unified dashboard not verified |
| DB10 | Audit & Compliance Dashboard | Audit trail, controls and compliance exceptions | Audit/security APIs exist in part; unified dashboard not verified |
| DB11 | Risk Management Dashboard | Risk exposure and treatment | Proposed |
| DB12 | System Health Dashboard | API, database and service health | Health endpoint exists; unified health dashboard not verified |
| DB13 | Notifications & Communication Dashboard | Inbox, delivery and communication status | Notifications and announcements API surfaces exist |
| DB14 | Finance Dashboard | Financial position and control | Finance workspace and Executive trial-balance provider exist |
| DB15 | Accounting Dashboard | Journals, ledgers and periods | Finance models/services exist; dashboard not verified |
| DB16 | Budget Dashboard | Budget allocation and variance | Proposed; source/provider contract not verified |
| DB17 | Treasury & Cash Dashboard | Cash, banks, settlement and liquidity | Proposed; source/provider contract not verified |
| DB18 | Procurement Dashboard | Requisitions, suppliers and purchase orders | Proposed; source/provider contract not verified |
| DB19 | Inventory & Asset Dashboard | Stock and asset lifecycle | Proposed; source/provider contract not verified |
| DB20 | Shareholders Dashboard | Register, holdings and ownership | Shareholder UI/API surfaces exist; dashboard not verified |
| DB21 | Election Dashboard | Eligibility, nominations, voting and certification | Proposed; unified dashboard not verified |
| DB22 | General Assembly Dashboard | Notices, attendance, resolutions and minutes | Governance routes exist; unified dashboard not verified |
| DB23 | Corporate Records Dashboard | Corporate instruments and records | Files/Documents surfaces exist; unified dashboard not verified |
| DB24 | Dividends & Share Capital Dashboard | Capital and distributions | Finance integration references exist; dashboard not verified |
| DB25 | HR & Workforce Dashboard | Workforce and people operations | People directory and a read-only aggregate provider exist; dashboard not verified |
| DB26 | Departmental Dashboard | Department plans and performance | Proposed |
| DB27 | Project & Operations Dashboard | Projects, milestones and delivery | Task routes exist; unified dashboard not verified |
| DB28 | Sales & Marketing Dashboard | Pipeline, customers and campaigns | Proposed |
| DB29 | Reports & Analytics Dashboard | Certified reporting and analytics | Reporting services exist in domains; unified enterprise dashboard not verified |
| DB30 | Calendar & Meetings Dashboard | Calendar, appointments and meetings | Calendar/appointment routes and App views exist |

Status is a source-evidence classification, not a product maturity score. A route or feature module is not by itself proof of an operational dashboard.

## 4. Current-main route and UI inventory relevant to dashboards

### 4.1 API central route surface

At API `main`, `routes/api.php` is the central route declaration. It defines public, authenticated, diagnostic and tenant-scoped trust tiers. The dashboard-relevant current route declarations include:

| API route | Source/owner | Auth boundary | Dashboard relevance |
|---|---|---|---|
| `GET /api/dashboard/v1/overview` | `ExecutiveOverviewController@show` | `auth:sanctum`, `tenant.membership`, `auth.permission:dashboard.executive.view`, throttle 60/min | Existing Executive Overview endpoint |
| `GET /api/launcher` | `ApplicationController@index` | Authenticated tenant-scoped route; row-level application permission filtering | Application launcher, not a dashboard data provider |
| `/api/finance/*` | `FinanceServiceProvider` + `Domains/Finance/Routes/api.php` | Configured `/api/finance` prefix; Sanctum + tenant membership; granular finance permissions | Entities, accounts, periods, journals, trial balance, dimensions, source mappings, subledger inbox and integration health; provider contracts must remain read-only |
| `/api/wallets/*` | `WalletServiceProvider` + `Domains/Wallet/Routes/api.php` | Configured wallet prefix and middleware; broad vs own-record access is resolved by policies | Wallet and statement widgets; never infer account-level visibility from route reachability |
| `/api/loans/*` | `LoanServiceProvider` + `Domains/Loan/Routes/api.php` | Configured loans prefix with API/auth/tenant middleware; own-record endpoints and resource policies | Loan portfolio, schedule, statement and reconciliation widgets; approval/disbursement/repayment routes are commands, not dashboard providers |
| `GET /api/notifications`, `/unread-count` | `NotificationController` | Authenticated tenant membership; recipient and tenant scoping in service | Notifications widgets candidate |
| `GET /api/announcements` | `CommunicationAnnouncementController` | Authenticated tenant membership; controller applies action-specific policy | Communication widgets candidate |
| `GET /api/people`, `/api/people/{publicId}` | `PersonController` | Tenant membership; explicit PersonTenantAccess visibility; manage permission for mutations/relationships | People directory/profile; not the workforce aggregate contract |\n| `/api/shareholders/*` | `ShareholderServiceProvider` + `Domains/Shareholder/Routes/api.php` | Provider applies configured `/api/shareholders` prefix and tenant/auth middleware; route/policy-specific shareholder, holding and certificate authorization | Shareholder register, own-shareholder identity, holdings and certificates; dividend/GA dashboard data not implied |\n| `/api/governance/*` | `GovernanceServiceProvider` + `Domains/Governance/Routes/api.php` | Provider applies configured `/api/governance` prefix and tenant/auth middleware; route-level Governance permissions and object policies | Bodies, positions, terms, appointments, memberships, meetings, proxies, penalties and elections; each widget needs exact scope/policy |
| `GET /api/files`, `/api/files/{id}`, download | `FileController` | Tenant-scoped route; file-specific access behavior | Corporate records/document widgets candidate |
| `/api/tasks/*` | Task controller | Tenant membership plus `task.view` and action permissions | Workspace/project operations candidate |
| `/api/calendars/*`, `/api/events/*`, `/api/appointments/*`, `/api/resources/*` | Calendar/appointment controllers | Tenant membership plus `calendar.view/create/update/reserve` | Calendar and meetings candidate |
| Admin audit/security routes | Admin/security controllers | `app.admin.access` parent gate; audit/security-event permissions on relevant routes | Admin, audit and security widgets candidate |

The API central route file also has public corporate-site and public-content endpoints. Those are not authorized dashboard data providers and must not be treated as internal dashboard APIs.

Domain service providers register additional route groups outside the central route file. Current-main provider/route files positively inspected for this revision include Finance, Wallet, Loan, Shareholder and Governance. The Finance route group is mounted under the configured `/api/finance` prefix; Wallet and Loan use their configured prefixes/middleware; Shareholder and Governance providers load their own route files and migration directories. Other domain providers and route groups still require exact enumeration before their widgets can be enabled.

### 4.2 App current route tree

The App composes `routes-base.ts` with scoped authenticated route trees. The current workspace tree is `src/router/routes-workspace.ts`; `src/router/guards.ts` provides UX navigation guards and is not a backend security boundary.

Current dashboard-relevant workspace routes:

| App route | Route permission / role gate | Source status |
|---|---|---|
| `/dashboard` | Authenticated workspace route; no dashboard-specific permission metadata | Feature launcher only |
| `/executive-overview` | `dashboard.executive.view` and required roles `ceo`, `president`, `finance_manager` | Separate read-only Executive Overview |
| `/files`, `/files/:id` | `file.view` | File UI |
| `/shareholders` | `shareholder.view` | Shareholder list |
| `/shareholders/new` | `shareholder.create` | Shareholder form |
| `/shareholders/classes` | `share_class.view` | Share classes |
| `/shareholders/:id` | `shareholder.view` OR `shareholder.view_own` | Shareholder detail |
| `/shareholders/:id/edit` | `shareholder.update` | Shareholder edit |
| `/wallets`, detail and statement | Wallet view / own-view permissions | Wallet UI |
| `/loans`, detail, schedule, statement, products | Loan view / own-view permissions | Loan UI |
| `/people`, `/people/:publicId` | No explicit route meta permission; backend PersonTenantAccess is authoritative | People UI |
| `/governance`, bodies, meetings, attendance, proxies and related routes | Governance body/meeting/proxy permissions; attendance-finance uses `finance.account.view` | Governance UI |
| `/appointments`, `/calendar` | `calendar.view` | Calendar UI |
| `/tasks` | `task.view` | Task workspace |
| `/finance` | `finance.entity.view` | Finance workspace |

The existing `/dashboard` route must remain distinct from `/executive-overview`. The feature launcher must not be relabeled as a Global Dashboard or treated as a data aggregation layer.

## 5. Current provider, model and migration inventory

This section is the verified source inventory for the two current Executive Overview providers and their direct dependencies. It is not a claim that every D01–D30 domain model and migration has been exhaustively enumerated. Unknown items are explicitly recorded rather than inferred.

### 5.1 Finance Trial Balance provider

| Layer | Current-main source | Responsibility |
|---|---|---|
| API controller | `app/Http/Controllers/ExecutiveOverviewController.php` | Builds the Finance widget only after fresh `finance.report.view` and `finance.entity.view` checks and per-entity policy checks |
| Contract | `arna_core/src/Domains/Finance/Contracts/FinancialReportContract.php` | `trialBalance(tenantId, legalEntityId, asOf)` |
| Adapter/service | `arna_core/src/Domains/Finance/Services/FinancialReportService.php` | Read-only report composition and exact aggregate arithmetic |
| Ledger query | `arna_core/src/Domains/Finance/Services/TrialBalanceService.php` | Tenant + legal entity scoped ledger query; joins ledger accounts, journal lines and posted/reversed journal entries |
| Models | `LegalEntity`, `LedgerAccount`, `JournalEntry`, `JournalLine`, `AccountingPeriod` | Finance-owned records; `LegalEntity` exposes relations to accounts, periods and journals |
| Tables observed in model/query source | `legal_entities`, `ledger_accounts`, `journal_entries`, `journal_lines` | Finance-owned source tables |
| Canonical migration | `arna_core/src/Domains/Finance/Database/Migrations/2026_10_28_000003_create_financial_ledger_foundation.php` | Creates `legal_entities`, `ledger_accounts`, `accounting_periods`, `journal_entries`, `journal_lines` and `finance_audit_entries`; tenant/entity composite foreign keys and immutable posted-journal/audit controls are defined here |\n| Finance entity profile migration | `arna_core/src/Domains/Finance/Database/Migrations/2026_11_29_160000_create_finance_entity_profiles.php` | Creates one-to-one tenant/legal-entity profile with setup-required/pending defaults and preflight; canonical FIN-01 implementation |

The Finance controller returns per-legal-entity results. No cross-entity or cross-currency consolidation is implemented. Client-side accounting calculations are prohibited. The existing report calculation and source lineage remain in Finance.

### 5.2 People workforce aggregate provider

| Layer | Current-main source | Responsibility |
|---|---|---|
| Provider | `arna_core/src/Domains/People/Services/WorkforceAggregateProvider.php` | Read-only active employee count |
| Source table | `employees` | Filters `tenant_id`, `is_active = true`, `deleted_at IS NULL` |\n| People model | `arna_core/src/Domains/People/Models/EmployeeRecord.php` | Maps to `employees`; `Person` has a one-to-many `employees()` relation. Employee lifecycle writes remain outside the Person identity model |
| Migration | `database/migrations/2026_10_22_000001_create_employees_table.php` | Creates `employees`, tenant FK, employee number, optional user FK, active flag, timestamps and soft deletes |
| Data minimization | Aggregate count only | No employee names, employee numbers, person IDs or row-level employee data in the widget |

The workforce provider queries the `employees` table directly and is not a substitute for the People directory or person-identity model. The metric is a count of active, non-deleted employee rows in exactly one validated tenant.

### 5.3 Shareholder and Governance source ownership

| Domain | Current-main route/provider source | Model/table and migration evidence | Dashboard constraint |
|---|---|---|---|
| Shareholder | `arna_core/src/Domains/Shareholder/Providers/ShareholderServiceProvider.php` loads `Routes/api.php` under `/api/shareholders` | `Shareholder`, `ShareClass`, holdings/holding-entry and certificate models; canonical migrations include `2026_09_11_000001_create_share_classes_table.php`, `000002_create_shareholders_table.php`, `000003_create_share_holdings_table.php`, `000004_create_share_holding_entries_table.php`, `000005_create_share_certificates_table.php` | Register/holdings/certificate providers may consume only the domain's current policies. The portal has limited own-record routes. No dividend dashboard route or approved dividend-view permission is established by this route set. |
| Governance | `arna_core/src/Domains/Governance/Providers/GovernanceServiceProvider.php` loads `Routes/api.php` under `/api/governance` | Models include GovernanceBody, Position, Term, Appointment, Membership, Meeting and Election/committee/source-evidence records. Core migrations include `2026_09_18_100000_create_governance_bodies_table.php`, `110000_create_governance_positions_table.php`, `120000_create_governance_terms_table.php`, `130000_create_governance_appointments_table.php`, `140000_create_governance_memberships_table.php`; later governance lifecycle/election migrations are domain-owned | Board/GA/election widgets must use the Governance authority, meeting, proxy, election and source-snapshot permissions. A body-view permission is not blanket permission to see all governance/election records. |

Shareholder route source includes `/me`, classes, holdings, certificates and register operations. Several routes rely on object-level Gate/policy checks rather than a single route-level permission. The A2 Shareholder reconciliation identifies missing dividend, GA, proxy, voting, resolution-history and consolidated-portfolio portal/dashboard routes and missing dedicated permissions for several statutory actions. These remain disabled until their domain contracts and approval authorities are resolved.

Governance routes include authority grants, seats/occupancies/acting assignments, bodies, positions, terms, appointments, memberships, meetings, attendance, proxies, penalties, disputes and election/committee/authority evidence. They are not a single flat permission surface; the registry must bind each widget to its specific canonical permission and object policy.

### 5.4 Finance integration registry boundary

`arna_core/src/Domains/Finance/Config/phase01_domain_integrations.php` is a Finance source-domain integration contract used by Finance document/source traceability. It identifies source domains and posting invariants. It is **not** a dashboard registry, does not define widget contracts, and its presence does not activate source posting adapters. Do not repurpose it as the global dashboard registry.

Finance migration ownership is now confirmed from current `main`: the canonical entity profile migration is `2026_11_29_160000_create_finance_entity_profiles.php` (FIN-01). The earlier PR #248 profile migration is superseded; PR #250 is the merged canonical profile implementation. Do not revive or cherry-pick the obsolete duplicate migration. The separate 2026-11-28 Finance document-link and accounting-dimension migrations must be reconciled against the current schema contract before extending those integrations.

### 5.5 Current inventory gaps

The following cannot be marked complete from the evidence retrieved for this revision:

- Full service-provider route registration across every domain beyond the positively inspected Finance, Wallet, Loan, Shareholder and Governance providers; remaining D01–D30 route registration still needs exact enumeration.
- Complete D01–D30 controller/route/API ownership map.
- Complete model-to-table and table-to-canonical-migration matrix for all domains.
- Complete migration-to-model coverage for every Finance table beyond the identified ledger foundation and FIN-01 profile; this remains an inventory item, not a missing base migration.
- Current-main source ownership and schema mapping for budget, treasury, procurement, inventory, assets, sales, elections, dividends and enterprise analytics providers.
- A universal read-model/event registry. No such dashboard registry is verified on current `main`.

These are A2 closure items, not permission to invent mappings or introduce duplicate tables.

## 6. Provider contract — normative

Every dashboard data provider must implement a versioned, read-only contract with the following logical fields:

| Field | Required | Meaning |
|---|---:|---|
| `provider_id` | Yes | Stable namespaced provider key, e.g. `finance.trial_balance` |
| `provider_version` | Yes | Semantic contract version |
| `owner_domain` | Yes | Canonical domain that owns source data and business rules |
| `metric_key` | Yes | Stable measure/report identifier |
| `tenant_scope` | Yes | Server-resolved tenant ID; never trusted from client input |
| `entity_scope` | Conditional | Authorized legal entity/resource scope |
| `period` / `as_of` | Conditional | Explicit period or observation cut-off |
| `value` | Yes | Typed, domain-calculated result; no browser-side authoritative calculation |
| `unit` / `currency` | Conditional | Explicit unit/currency; never combine incompatible units |
| `source_refs` | Yes | Non-sensitive source record/table or report lineage identifiers |
| `calculation_version` | Yes | Version of the domain calculation |
| `observed_at` | Yes | Timestamp when source data was observed |
| `freshness_state` | Yes | Fresh, stale, delayed or unavailable under provider-specific policy |
| `authorization_scope` | Yes | Server-side authorization decision context; do not disclose hidden scopes to client |
| `status` | Yes | `complete`, `partial` or `unavailable` for this provider only |
| `error_code` | Conditional | Safe public error classification; detailed denial reasons remain server-side |

Provider invariants:

- Read-only by contract and by implementation.
- Domain-owned policy is evaluated on every request or by a proven revocation-safe authorization mechanism.
- Tenant and entity scoping are enforced in the source query, not merely in the UI.
- No silent zero values for missing/unconfigured source ledgers.
- No aggregation across currencies or legal entities without an approved conversion and consolidation contract.
- Provider failure is isolated; one failed provider must not falsely mark all dashboard data complete.
- Duplicate event delivery must not duplicate a metric or source fact.
- Cache keys, if caching is later approved, include tenant, principal/authorization scope, entity, period, metric and contract version; sensitive responses are private and non-shared.
- The provider must expose enough lineage and freshness metadata for audit and reconciliation without leaking hidden resources or authorization details.

### 6.1 Existing provider compatibility adapters

| Existing widget | Provider ID | Existing source | Required domain permission | Current activation |
|---|---|---|---|---|
| Finance Trial Balance | `finance.trial_balance` | `FinancialReportContract::trialBalance` → `FinancialReportService` → `TrialBalanceService` | `finance.report.view` and `finance.entity.view`, plus LegalEntityPolicy | Existing in Executive Overview; per-entity only |
| Active Workforce | `people.workforce.active` | `WorkforceAggregateProvider::activeEmployeeCount` | `people.workforce.view` | Provider exists; no default grants; widget remains omitted unless a separately authorized active tenant-scoped grant exists |

The current Executive Overview response is `status: complete|partial`, `contract_version`, `generated_at`, and a discriminated `widgets` array. App types currently define `finance.trial_balance` and `people.workforce.active`. This response is a compatibility adapter, not the final registry contract. Future provider metadata must be added through a versioned, backward-compatible API contract.

## 7. Permission matrix — frozen and verified boundaries

### 7.1 Executive entry permission

| Control | Required value |
|---|---|
| Entry permission | `dashboard.executive.view` |
| Permission scope | Tenant |
| Approved roles | `ceo`, `president`, `finance_manager` only |
| CEO / President role scope | Tenant-bound |
| Finance Manager role scope | Application role bound to Finance and current tenant |
| Grant source | Approved role's `role_has_permissions` pivot |
| Direct user grant as substitute | Prohibited |
| Platform/super-admin bypass | Prohibited |
| Wildcard inheritance | Explicitly excluded for every role outside the three-role allowlist |
| Tenant resolution | Trusted server-resolved tenant |
| Frontend gate | UX only; backend policy remains authoritative |

The role seeder filters `dashboard.executive.view` after wildcard/scope grant resolution for roles outside the frozen allowlist. The App route and navigation gate the same three role slugs. Organizational titles such as CFO/CTO do not imply a role slug or grant.

### 7.2 Per-widget permissions

| Provider | Required domain permission(s) | Additional scope | Grant status |
|---|---|---|---|
| Finance Trial Balance | `finance.report.view` AND `finance.entity.view` | Finance application role/current tenant; each legal entity checked by LegalEntityPolicy | finance_manager has canonical Finance grants; CEO and President do not receive these grants by virtue of Executive Overview access |
| Active Workforce | `people.workforce.view` | Active tenant-scoped direct grant or eligible tenant/People role grant; aggregate only | Owner-approved permission definition; no default role/direct grants; wildcard excluded; provider must remain omitted absent a separately approved grant |
| Governance widgets | Exact canonical permission and domain policy for each widget | Tenant/body/resource scope | Not yet reconciled for dashboard registry; fail closed |
| Shareholder widgets | Exact shareholder permission and domain policy | Shareholder own/authorized portfolio scope | Not yet reconciled for dashboard registry; fail closed |
| Calendar widgets | `calendar.view` plus resource-level domain checks | Tenant/resource scope | Existing API/App route permission; widget contract not yet approved |
| Task widgets | `task.view` plus task ownership/assignment policy | Tenant and task resource scope | Existing API/App route permission; widget contract not yet approved |
| Files/documents widgets | `file.view` plus document visibility policy | Tenant/document scope | Existing route permission; widget contract not yet approved |
| Notifications widgets | Recipient + tenant scoping in Notification service | Authenticated recipient only | API route exists; widget contract not yet approved |
| Admin/audit/security widgets | `app.admin.access` plus the specific `audit.view` / `security-event.view` permission | Tenant/admin resource scope | API foundations exist; no universal admin-dashboard grant |
| All other families | No permission is inferred | Domain-specific | Disabled until canonical permission, policy, owner and route/source are verified |

No dashboard role is created or granted by this specification. No broad role sync, direct-user grant, wildcard grant, cross-entity access or platform-administration bypass is authorized.

### 7.3 App route permissions are not backend authority

The App route guard reads `meta.permission` and optional `requiredRoles` for navigation UX. The backend must independently enforce all permissions and resource policies. A route without a frontend permission meta field (for example People directory routes) does not mean the API is public or unprotected.

## 8. Registry design

The shared registry must define dashboard families and widgets separately.

### 8.1 Dashboard family definition

Required metadata:

- `dashboard_id`, stable display key and semantic version;
- owner domain or explicitly designated aggregation owner;
- intended audience and required entry permission;
- supported tenant/entity/resource scope;
- allowed layout types and default layout;
- enabled/disabled lifecycle state;
- localization keys, including Amharic-first labels;
- audit classification and data sensitivity.

### 8.2 Widget definition

Required metadata:

- `widget_id`, `dashboard_id`, `provider_id`, contract version;
- owning domain and source-of-truth reference;
- required permission set and policy identifier;
- role/audience constraints where explicitly approved;
- scope resolver (tenant, legal entity, resource, self/own);
- refresh/freshness policy and timeout;
- layout constraints and supported presentation types;
- data classification, cache policy and audit policy;
- lifecycle state and feature flag.

### 8.3 Composition rules

1. Authenticate principal.
2. Resolve trusted tenant and effective membership.
3. Evaluate dashboard audience and entry permission.
4. Load only active registry definitions applicable to that audience.
5. Evaluate each provider's domain permission and resource policy independently.
6. Invoke only authorized providers with server-resolved scope.
7. Return authorized widgets only; do not reveal omitted widget keys, hidden domains, permission names, counts or denial reasons.
8. Return per-provider status, lineage, calculation version and freshness.
9. Record protected audit/security evidence for denied or failed provider access.
10. Never return cached data across principals, tenants, legal entities or changed authorization scopes.

The registry is not a permission grant engine. It references canonical permission identifiers and domain policies; it cannot create or grant permissions.

## 9. Integration levels and maturity

Integration and implementation maturity are separate classifications.

**Integration:** I0 no verified connection; I1 one source; I2 multiple partial sources; I3 operational end-to-end; I4 enterprise-wide governed integration.

**Maturity:** M0 proposed; M1 structural UI/API; M2 functional with limited verified data; M3 operationally domain-integrated; M4 governed cross-domain automation; M5 mature intelligence with predictive capabilities and operational controls.

A score requires source evidence, tests and acceptance. No family receives I3/I4 or M3–M5 merely because a route, component, model or migration exists.

## 10. Implementation plan

A3 begins with shared infrastructure and one vertical slice; it does not begin by creating 30 disconnected dashboards.

| Order | Work package | Deliverable | Required acceptance evidence |
|---:|---|---|---|
| A3.1 | Close source inventory | Complete API service-provider route, controller, model/table and canonical migration ownership matrices for every proposed provider | Exact paths, model/table owners, migration ancestry and route permission map; unresolved rows remain disabled |
| A3.2 | Define registry contracts | Versioned dashboard-family and widget/provider schema | Schema validation, duplicate-ID rejection, lifecycle and owner-domain tests |
| A3.3 | Backend composition | Registry loader, audience gate, provider dispatcher and per-widget policy enforcement | Positive/negative role, tenant, entity, own-record, revocation and no-hidden-metadata tests |
| A3.4 | Provider adapter layer | Finance and People adapters behind the common provider interface | Existing calculations preserved; source lineage/freshness; finance entity scope; workforce aggregate-only |
| A3.5 | Executive vertical slice | Executive Overview composed from registry rather than controller-hardcoded provider assembly | API contract tests; App compatibility tests; no widening of frozen audience |
| A3.6 | App composition | Reusable dashboard shell, widget renderer, role-personalized layout and empty/error states | Type-check/build; permission-gated route tests; tenant-switch clearing |
| A3.7 | Workspace and departmental views | Workspace dashboard distinct from feature launcher; department composition | Task/Calendar provider policy tests and ownership checks |
| A3.8 | Governance, finance and shareholder views | Approved views assembled from domain-owned providers | Board/shareholder disclosure and Finance entity/ledger reconciliation tests |
| A3.9 | Remaining families | Incremental enablement by source readiness | Per-family contract, authorization, freshness and data-quality acceptance |
| A3.10 | Enterprise analytics | Certified cross-domain read models, lineage and reconciliation | Reconciled control totals, freshness SLOs, tenant/entity isolation and audit trail |

### 10.1 A3 implementation constraints

- Reuse existing API and App architecture; do not introduce a second source of truth.
- Preserve domain boundaries and existing migrations. No schema migration until model/table ownership and migration ancestry are reconciled.
- No new external paid service or top-up is required or assumed.
- No Plesk configuration, deployment automation or production environment mutation.
- Do not merge implementation PRs or deploy as part of A3/A4.
- Exact-SHA CI and integration tests are required before declaring A4.
- Independent review remains reserved for immediately before deployment under A5, not during A2/A3/A4.

## 11. A2 closure register

| ID | Item | Current finding | Closure evidence required | State |
|---|---|---|---|---|
| A2-DASH-01 | API dashboard endpoint | One Executive Overview endpoint in central route file | Exact route/middleware test and route registration inventory | Partial |
| A2-DASH-02 | App route inventory | Workspace tree includes dashboard, executive overview and domain UI routes | Portal tree and route-to-API contract reconciliation | Partial |
| A2-DASH-03 | Finance provider ownership | Contract/service/query and four source tables identified | Exact model-to-table and canonical migration-to-table paths | Open |
| A2-DASH-04 | People provider ownership | Workforce provider reads `employees`; `EmployeeRecord` model and root employee migration identified | Reconcile Person/EmployeeRecord/employee lifecycle contracts and full migration discovery/test coverage | Partial |
| A2-DASH-05 | Workforce permission | Permission definition approved; wildcard exclusion implemented; no default grants | Confirm no grant path bypasses owner decision; keep provider dormant until explicit grant disposition | Open |
| A2-DASH-06 | Domain route registration | Central routes plus Finance, Wallet, Loan, Shareholder and Governance service-provider route groups inspected | Remaining domain service providers and route registration sources mapped | Partial |
| A2-DASH-07 | D01–D30 provider ownership | No universal registry verified | Domain-by-domain source, model/table, migration, route, permission and owner matrix | Open |
| A2-DASH-08 | Registry and provider contract | Current controller assembles two providers directly | Owner disposition of this specification, then A3 schema and contract tests | Specified; A2 disposition pending |
| A2-DASH-09 | Dashboard permission matrix | Executive, Finance and Workforce gates identified; Shareholder/Governance route-level permission and object-policy boundaries inventoried | Canonical permission/grant/policy matrix for every future widget, including route-to-policy discrepancies | Partial |
| A2-DASH-10 | Exact-SHA verification | No tests run as part of this documentation reconciliation | Run the defined tests on the resulting implementation SHA | Not run |

A2 is not closed by this document alone. The unknowns above must be resolved with exact current-main evidence before the affected providers are enabled.

## 12. Required verification suite

At minimum, implementation CI must prove:

- Only approved roles with the active tenant-bound `dashboard.executive.view` role pivot can enter Executive Overview.
- A direct user grant, platform role, super-admin wildcard or mismatched tenant cannot substitute for the approved Executive role grant.
- Finance widget requires current Finance report and entity permissions and the domain's LegalEntityPolicy.
- CEO/President do not gain Finance report/entity permission from Executive Overview access.
- Workforce widget requires the separately authorized `people.workforce.view` permission; no wildcard/scope grant inherits it.
- Workforce returns only the count of active, non-deleted employees for the resolved tenant.
- Cross-tenant and unauthorized legal-entity data are never returned.
- Missing/unconfigured source records are not represented as fabricated zero values.
- Unauthorized/omitted widget metadata is not returned to the client.
- Revocation and tenant switching clear sensitive client state and prevent stale data display.
- Provider partial failure is accurately represented.
- Every displayed value has source lineage, calculation version, observation timestamp and freshness state.
- The dashboard layer performs no domain writes.
- Amharic-first labels and Ethiopian-calendar-first display remain consistent with ARNA localization.

## 13. Evidence references

All links below point to current `main` unless otherwise stated.

### API
- [Central API routes](https://github.com/akefadaka-git/arna-api/blob/25aeec0733751de6f44b831661b77dfc0b5aca7e/routes/api.php)
- [ExecutiveOverviewController](https://github.com/akefadaka-git/arna-api/blob/25aeec0733751de6f44b831661b77dfc0b5aca7e/app/Http/Controllers/ExecutiveOverviewController.php)
- [ExecutiveOverviewAccessPolicy](https://github.com/akefadaka-git/arna-api/blob/25aeec0733751de6f44b831661b77dfc0b5aca7e/arna_core/src/Authorization/ExecutiveOverviewAccessPolicy.php)
- [RolePermissionGrants](https://github.com/akefadaka-git/arna-api/blob/25aeec0733751de6f44b831661b77dfc0b5aca7e/database/seeders/Data/RolePermissionGrants.php)
- [RolePermissionSeeder](https://github.com/akefadaka-git/arna-api/blob/25aeec0733751de6f44b831661b77dfc0b5aca7e/database/seeders/RolePermissionSeeder.php)
- [PermissionCatalogue](https://github.com/akefadaka-git/arna-api/blob/25aeec0733751de6f44b831661b77dfc0b5aca7e/database/seeders/Data/PermissionCatalogue.php)
- [Finance source integration contract](https://github.com/akefadaka-git/arna-api/blob/25aeec0733751de6f44b831661b77dfc0b5aca7e/arna_core/src/Domains/Finance/Config/phase01_domain_integrations.php)
- [Finance report contract](https://github.com/akefadaka-git/arna-api/blob/25aeec0733751de6f44b831661b77dfc0b5aca7e/arna_core/src/Domains/Finance/Contracts/FinancialReportContract.php)
- [Finance report service](https://github.com/akefadaka-git/arna-api/blob/25aeec0733751de6f44b831661b77dfc0b5aca7e/arna_core/src/Domains/Finance/Services/FinancialReportService.php)
- [TrialBalanceService](https://github.com/akefadaka-git/arna-api/blob/25aeec0733751de6f44b831661b77dfc0b5aca7e/arna_core/src/Domains/Finance/Services/TrialBalanceService.php)
- [WorkforceAggregateProvider](https://github.com/akefadaka-git/arna-api/blob/25aeec0733751de6f44b831661b77dfc0b5aca7e/arna_core/src/Domains/People/Services/WorkforceAggregateProvider.php)
- [Employees migration](https://github.com/akefadaka-git/arna-api/blob/25aeec0733751de6f44b831661b77dfc0b5aca7e/database/migrations/2026_10_22_000001_create_employees_table.php)
- [Workforce permission proposal](https://github.com/akefadaka-git/arna-api/blob/25aeec0733751de6f44b831661b77dfc0b5aca7e/docs/dashboard/ARNA-EXECUTIVE-COMMAND-CENTRE-A3.2-WORKFORCE-PERMISSION-PROPOSAL.md)
- [Executive authorization tests](https://github.com/akefadaka-git/arna-api/blob/25aeec0733751de6f44b831661b77dfc0b5aca7e/tests/Feature/ExecutiveOverviewAuthorizationTest.php)

### App
- [Workspace routes](https://github.com/akefadaka-git/arna-app/blob/d198bfbe90bc79f1a7d5d00142274782fcc6bf6b/src/router/routes-workspace.ts)
- [Route guards](https://github.com/akefadaka-git/arna-app/blob/d198bfbe90bc79f1a7d5d00142274782fcc6bf6b/src/router/guards.ts)
- [Executive Overview API contract](https://github.com/akefadaka-git/arna-app/blob/d198bfbe90bc79f1a7d5d00142274782fcc6bf6b/src/features/executive-overview/api.ts)
- [Executive Overview audience policy](https://github.com/akefadaka-git/arna-app/blob/d198bfbe90bc79f1a7d5d00142274782fcc6bf6b/docs/dashboard/ARNA-DASHBOARD-A3-AUDIENCE-PERMISSION-POLICY-2026-11-09.md)
- [Executive Overview policy reconciliation](https://github.com/akefadaka-git/arna-app/blob/d198bfbe90bc79f1a7d5d00142274782fcc6bf6b/docs/dashboard/ARNA-DASHBOARD-A3-POLICY-IMPLEMENTATION-RECONCILIATION-2026-11-09.md)

## 14. Change control

Changes to the 30-family catalogue, source ownership, audience, permission matrix, cross-tenant/entity aggregation, calculation definitions, data classification or registry lifecycle require a versioned specification update and auditable Owner disposition where authority or disclosure is affected.

This document is the authoritative implementation specification. Existing dashboard documents remain historical evidence or subordinate policy records. If a subordinate document conflicts with this specification, the frozen Owner-approved policy and current domain authorization contract prevail; the conflict must be recorded and resolved rather than silently choosing one.

**Current disposition:** specification recorded on a current-main-based documentation branch. A2 inventory remains partially open as identified in Section 11. No runtime source, database, workflow, production environment or `main` branch was changed by this documentation revision.


## 12. D01–D30 current-main source reconciliation matrix (A2)

**Immutable source baselines for every row below**
- API: `main` = `25aeec0733751de6f44b831661b77dfc0b5aca7e`
- App: `main` = `d198bfbe90bc79f1a7d5d00142274782fcc6bf6b`

The matrix distinguishes a domain-owned implementation from adjacent functionality. A central route, a dashboard audience gate, a finance integration-registry entry, or an App navigation tile does not establish a domain provider. `NOT LOCATED` means no positive current-main source evidence was found in the inspected route/provider/model/migration/permission search; it is not a claim that a full repository filesystem enumeration has proven nonexistence.

| Domain | API route / service evidence | Model / table / migration evidence | Permission evidence | A2 disposition |
|---|---|---|---|---|
| D01 Corporate Strategy & Enterprise Planning | No D01-owned route/provider positively located. | No D01-owned model/table/migration positively located. | No D01 strategy permission positively located. | NOT LOCATED; strategy provider and source ownership remain open. |
| D02 Enterprise Performance Management | `GET /api/dashboard/v1/overview` is Executive Overview, not a D02 KPI/target system. | No D02-owned KPI/target model or migration positively located. | `dashboard.executive.view` is an audience gate only; it is not a D02 permission. | PARTIAL ADJACENCY ONLY; do not infer an EPM domain implementation. |
| D03 Corporate Governance & Board Management | `GovernanceServiceProvider.php` loads `Domains/Governance/Routes/api.php` under `/api/governance`. | GovernanceBody, GovernancePosition, GovernanceTerm, GovernanceAppointment and GovernanceMembership source; migrations `2026_09_18_100000_create_governance_bodies_table.php`, `110000_create_governance_positions_table.php`, `120000_create_governance_terms_table.php`, `130000_create_governance_appointments_table.php`, `140000_create_governance_memberships_table.php`. | Route-specific Governance permissions and object policies; no blanket body-view permission for all election/authority/meeting data. | PARTIAL DOMAIN FOUNDATION VERIFIED; full per-route permission-to-widget mapping remains required. |
| D04 Enterprise Risk Management | No D04-owned route/provider positively located. | No D04-owned risk register/model/migration positively located. | No D04 risk permission positively located. | NOT LOCATED; risk dashboard/provider disabled. |
| D05 Compliance & Internal Control Management | Admin audit/security routes exist; these are audit/security controls, not a verified D05 compliance-management API. | No D05-owned compliance-control model/migration positively located. | `app.admin.access`, `audit.view`, `security-event.view`, `security-event.resolve` protect the Admin audit/security surface; they do not establish D05 compliance permissions. | ADJACENT CONTROL SURFACE ONLY; D05 remains unverified. |
| D06 Legal & Regulatory Affairs | No D06-owned legal/regulatory route positively located. Finance `LegalEntity` is an entity master, not a Legal Affairs domain. | Finance `legal_entities` belongs to D11 Finance; no D06-owned legal case/obligation model or migration positively located. | No D06 legal/regulatory permission positively located. | NOT LOCATED; do not misclassify Finance LegalEntity as D06. |
| D07 Project, Programme & Portfolio Management | Central `/api/tasks/*` routes use `TaskController`; task lifecycle is not proof of a project/portfolio API. | Task-domain source exists; project/programme/portfolio-specific model and migration not positively located in this pass. | `task.view`, `task.create`, `task.update`, `task.assign`. | TASK SUBSYSTEM VERIFIED; project/portfolio scope remains unverified. |
| D08 Organization & Structure Management | Central `/api/organization/units` and assignments routes use `OrganizationController`. | `OrganizationUnit`, `OrganizationAssignment`, `OrganizationAuditEvent`; migration `database/migrations/2026_10_28_000002_create_organization_units_table.php`. | `OrganizationUnitPolicy`, `OrganizationHierarchyPolicy`, `OrganizationAssignmentPolicy`; exact route-to-policy ability map must be transcribed before widgets are enabled. | DOMAIN FOUNDATION VERIFIED; exact permission matrix still open. |
| D09 People & Human Capital Management | Central `/api/people/*` routes use `PersonController`; workforce aggregate provider is read-only. | `Person`, `EmployeeRecord`, `PersonTenantAccess`, `PersonDocumentLink`; migrations `2026_10_27_000001_create_people_table.php`, `2026_10_27_000002_add_person_id_to_people_domains.php`, and `2026_10_22_000001_create_employees_table.php`. | `people.manage` on management/relationship/document operations; PersonTenantAccess governs person visibility. `people.workforce.view` is catalogued but excluded from wildcard grants and has no default role grant. | DOMAIN FOUNDATION VERIFIED; workforce widget MUST remain omitted unless separately authorized. |
| D10 Shareholder & Ownership Management | `ShareholderServiceProvider.php` loads `Domains/Shareholder/Routes/api.php` under `/api/shareholders`. | Shareholder, ShareClass, ShareHolding, ShareHoldingEntry and ShareCertificate models; canonical migrations `2026_09_11_000001_create_share_classes_table.php` through `000005_create_share_certificates_table.php`; later import-review migrations are separate. | `shareholder.view`, `shareholder.view_own`, `share_class.view` plus object policies for holdings/certificates. Dividend, GA, proxy and consolidated-portfolio permissions/data are not implied by register access. | DOMAIN FOUNDATION VERIFIED; shareholder dashboard remains partial; missing capabilities stay disabled. |
| D11 Finance & Accounting Management | `FinanceServiceProvider.php` loads `Domains/Finance/Routes/api.php` under `/api/finance`; Executive Overview uses Finance Trial Balance read-only provider. | LegalEntity, LedgerAccount, AccountingPeriod, JournalEntry, JournalLine; canonical migration `2026_10_28_000003_create_financial_ledger_foundation.php`; FIN-01 profile migration `2026_11_29_160000_create_finance_entity_profiles.php`. | `finance.entity.view`, `finance.report.view` and granular finance route permissions; legal-entity scope and FinancePolicy checks remain mandatory. | DOMAIN FOUNDATION VERIFIED; per-entity reporting only, no cross-entity/currency consolidation. |
| D12 Treasury & Cash Management | No Treasury-owned route/provider positively located. Finance phase-01 integration registry names treasury as a source domain but is explicitly a contract registry, not an active adapter. | No Treasury-owned model/table/migration positively located. | No Treasury-specific permission set positively located. | NOT IMPLEMENTED/UNVERIFIED; Finance registry mention is not Treasury integration evidence. |
| D13 Loan & Credit Management | `LoanServiceProvider.php` loads `Domains/Loan/Routes/api.php` under configured loans prefix. | Loan, LoanProduct, LoanInstallment, LoanCollateral, LoanInterestAccrual, LoanPenaltyAccrual, LoanRestructuring and LoanWriteOff models; domain migrations include loan core and lifecycle tables. | `loan.view`, `loan.view_own` and granular loan permissions; LoanPolicy/resource ownership checks required. | DOMAIN FOUNDATION VERIFIED; dashboard providers must be read-only and policy-scoped. |
| D14 Wallet & Digital Financial Services | `WalletServiceProvider.php` loads `Domains/Wallet/Routes/api.php` under configured wallet prefix. | Wallet, WalletEntry, Payment, Obligation, PaymentAllocation and PaymentAllocationReversal; domain migrations include wallet payments, obligations and entries. | `wallet.view`, `wallet.view_own` and granular wallet permissions; WalletPolicy and resource ownership checks required. | DOMAIN FOUNDATION VERIFIED; dashboard providers must be read-only and policy-scoped. |
| D15 Procurement & Supplier Management | No Procurement-owned route/provider positively located. Finance phase-01 registry lists procurement as a possible source domain only. | No Procurement-owned model/table/migration positively located. | No Procurement permission set positively located. | NOT IMPLEMENTED/UNVERIFIED; registry mention is not an adapter. |
| D16 Inventory & Supply Chain Management | No Inventory-owned route/provider positively located. Finance phase-01 registry lists inventory as a possible source domain only. | No Inventory-owned model/table/migration positively located. | No Inventory permission set positively located. | NOT IMPLEMENTED/UNVERIFIED. |
| D17 Sales, Marketing & Customer Relationship Management | No Sales/CRM-owned route/provider positively located. Finance phase-01 registry lists sales as a possible source domain only. | No Sales/CRM-owned model/table/migration positively located. | No Sales/CRM permission set positively located. | NOT IMPLEMENTED/UNVERIFIED. |
| D18 Operations & Service Delivery Management | No D18-owned route/provider positively located. | No D18-owned service-delivery model/table/migration positively located. | No D18 permission set positively located. | NOT LOCATED; dashboard/provider disabled. |
| D19 Enterprise Asset & Facilities Management | No D19-owned route/provider positively located. Finance phase-01 registry lists assets as a possible source domain only. | No D19-owned asset/facilities model/table/migration positively located. LoanCollateral and Finance ledger accounts are not an asset-management system. | No D19 permission set positively located. | NOT IMPLEMENTED/UNVERIFIED. |
| D20 Documents & Records Management | Documents domain services/models exist; central `/api/files/*` routes are File Management and must not be treated as the formal Documents registry API. | Document, DocumentWorkflowEvent, DocumentLifecycleEvent, DocumentWorkflowAggregate; migration `database/migrations/2026_11_18_000001_create_documents_registry_and_numbering_tables.php`. | `DocumentsPermissionCatalogue` and `DocumentsRolePermissionGrants`; workflow operations require document-specific permissions and active Governance authority evidence. | DOMAIN FOUNDATION VERIFIED; formal Documents HTTP route/provider registration not positively established. |
| D21 Communication & Stakeholder Engagement | Central `/api/notifications/*` and `/api/announcements/*` routes; `NotificationController` and `CommunicationAnnouncementController`. | Announcement migration `database/migrations/2026_11_01_000001_create_communication_announcements_tables.php`; notification storage/provider ownership requires separate source mapping. | Announcement controller uses action-specific policy; Admin corporate/public editorial routes use `public-content.review`; notifications are recipient/tenant scoped. | PARTIAL DOMAIN FOUNDATION VERIFIED; stakeholder engagement/communications dashboard not verified. |
| D22 Calendar, Events & Scheduling Management | Central `/api/calendar/*` routes use Core CalendarController for calendars, events, occurrences, appointments, resources and reservations. | Core Calendar source is under `arna_core/src/Calendar`; exact complete model/table/migration inventory was not established in this pass. | `calendar.view`, `calendar.create`, `calendar.update`, `calendar.reserve`. | ROUTE/PERMISSION FOUNDATION VERIFIED; model/migration matrix remains open. |
| D23 Enterprise Reporting & Business Intelligence | Executive Overview is the only positively verified dashboard aggregation endpoint in this reconciliation; Finance Trial Balance is one provider, Workforce is a second provider with a closed permission gate. | Finance-owned ledger models support Trial Balance; no enterprise KPI/semantic/BI model and migration positively located. | `dashboard.executive.view` is restricted to the frozen `ceo`, `president`, `finance_manager` audience; widget-specific Finance/People authorization remains independent. | PARTIAL REPORTING ONLY; no enterprise BI platform or general reporting permission established. |
| D24 Information Technology & Digital Systems Management | Public `GET /api/health` plus Admin audit/security routes; neither is a complete IT service/configuration-management API. | No D24-owned IT asset/configuration/service model and migration positively located. | Admin parent `app.admin.access`; `audit.view`, `security-event.view`, `security-event.resolve`; health is public and contains no tenant business data. | PARTIAL OPERATIONS SIGNALS ONLY; D24 management dashboard unverified. |
| D25 Investment & Capital Management | No D25-owned route/provider positively located. | No D25-owned investment/capital model/table/migration positively located. | No D25 permission set positively located. | NOT LOCATED; disabled. |
| D26 Business Development & Strategic Partnerships | No D26-owned route/provider positively located. | No D26-owned partnership/pipeline model/table/migration positively located. | No D26 permission set positively located. | NOT LOCATED; disabled. |
| D27 Corporate Development, Mergers & Acquisitions | No D27-owned route/provider positively located. | No D27-owned M&A model/table/migration positively located. | No D27 permission set positively located. | NOT LOCATED; disabled. |
| D28 Product, Service & Innovation Management | Public corporate-site content types and marketing entries are not proof of a product/service lifecycle domain. No D28-owned route/provider positively located. | No D28-owned product/service/innovation model/table/migration positively located. | No D28 product/innovation permission set positively located. | NOT LOCATED; disabled. |
| D29 Grants, Funding & Financing Management | No D29-owned route/provider positively located. Loan/Finance APIs are adjacent domains, not Grants management. | No D29-owned grant/funding model/table/migration positively located. | No D29 permission set positively located. | NOT LOCATED; disabled. |
| D30 Enterprise Investment Asset Portfolio | No D30-owned route/provider positively located. | No D30-owned portfolio model/table/migration positively located. | No D30 permission set positively located. | NOT LOCATED; disabled. |

### 12.1 Exact App composition and permission evidence

At App `d198bfbe90bc79f1a7d5d00142274782fcc6bf6b`:
- `src/router/routes-workspace.ts` registers the feature launcher and the separate Executive Overview. The latter is gated by `dashboard.executive.view` and roles `ceo`, `president`, `finance_manager`.
- `src/features/dashboard/DashboardView.vue` contains a static six-tile catalogue for Loans, Loan Products, Shareholders, Share Classes, Wallets and Files. It is a route launcher, not a data dashboard or cross-domain composition engine.
- `src/features/executive-overview/api.ts` defines Finance Trial Balance and People Active Workforce response contracts; its existence does not override backend authorization.
- `src/router/routes-admin.ts` defines an authenticated Admin landing route with no `meta.permission`; the documented landing page makes no data fetch and no Admin domain dashboard is established.

### 12.2 A2 closure determination

**A2 status: NOT CLOSED — source-evidence completion is blocked.**

This pass has produced a 30-row domain disposition matrix and has positively established the major implemented route/provider/model/migration/permission surfaces. It has not established a complete, exhaustive route/model/table/migration/permission inventory for every D01–D30 domain. In particular, exact migration/model inventories remain open for D03, D07, D08, D12, D13, D14, D20, D21 and D22; complete per-route policy/permission maps remain open for D03, D08, D10, D20 and D21; and the absence of D01, D04–D06, D12, D15–D19 and D25–D30 implementations cannot be elevated from indexed search findings to an exhaustive repository-tree finding without a complete current-main tree scan.

**A2 exit criteria still outstanding**
1. Enumerate the complete recursive file tree for both exact main SHAs, including all API route declarations, service providers, controllers, policies, models, migration files and permission catalogues.
2. Reconcile every model to its actual table and owning migration (including migration registration/loading and any SQL-first exceptions).
3. Extract every effective route middleware and controller/policy authorization path; map permissions to each proposed provider and dashboard audience.
4. Record exact source path and immutable blob/commit evidence for each D01–D30 row, including explicit negative evidence from the complete tree.
5. Reconcile the App route/component/provider contract against the same API source owners and permissions.

No A3 registry or composition runtime work may begin until these criteria are satisfied and A2 is explicitly closed. Existing widgets remain fail-closed; no permission grants are implied or added.
