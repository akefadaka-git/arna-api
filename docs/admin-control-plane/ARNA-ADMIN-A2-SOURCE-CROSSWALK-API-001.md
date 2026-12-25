# ARNA Universal Admin — A2 Current-Main Source Crosswalk

**Document ID:** ARNA-ADMIN-A2-XWALK-API-001  
**Status:** A2 source inventory closed for captured API tree; catalogue/provider ownership exceptions explicitly carried forward  
**Date:** 2026-12-22 EAT  
**Repository:** `akefadaka-git/arna-api`  
**Exact source baseline:** `ba07789ab147ea3101a1be9f7351f6715b151602`  
**Tree:** 1,689 entries; recursive tree response was not truncated.

## 1. Closure scope and rules

This crosswalk maps current API source ownership that the Universal Dashboard Management Engine (UDME) may read or link to. It does not claim every domain exposes an Admin API. The API remains authoritative for business data, authorization and mutations. UDME providers are read-only projections; mutations stay in the owning domain's command/service endpoints.

Owner-directed hierarchy:

`Global (DB01) → Executive (DB02) → Platform (DB08) → Application → Domain → Department / functional view`.

DB family identifiers and business-domain identifiers are distinct catalogues. The 24-domain constitution vs D01–D30 foundation discrepancy is unresolved in current-main evidence. W0 must consume a versioned authoritative domain catalogue reference; it must not assume D01–D30 or silently adopt the unmerged D01–D30 proposal. Parentage, application ownership, audience and permission must be explicit registry metadata.

## 2. API control-plane source map

| Capability | Current-main source of truth | Current disposition / W0-W1 use |
|---|---|---|
| Platform overview | `app/Http/Controllers/Admin/PlatformOverviewController.php`; `GET /api/admin/platform/overview` | Existing aggregate read endpoint; adapter candidate after permission/scope review. |
| Application registry | `app/Http/Controllers/Admin/PlatformApplicationsController.php`; `arna_core/src/Authorization/Models/PlatformApplication.php`; `GET /api/admin/platform/applications` | Existing registry; normalize canonical application identity into UDME nodes. |
| Domain inventory | `app/Http/Controllers/Admin/PlatformDomainInventoryController.php`; `GET /api/admin/platform/domains` | Existing projection is derived from application and tenant records; controller explicitly reports `persistent_domain_registry=false`. It is not the canonical D-domain catalogue. |
| Integration inventory / registry | `PlatformIntegrationInventoryController.php`, `PlatformIntegrationRegistryController.php`, `PlatformIntegrationOperationsController.php`; `app/Services/Admin/*Integration*Recorder.php` | Existing integration surface; preserve lifecycle ownership. |
| Provider adapters | `PlatformProviderAdapterController.php`; `.github/workflows/admin-provider-adapters-health-a4.yml` | Existing provider-adapter health surface; not a universal UDME provider registry. |
| Monitoring | `MonitoringOperationsController.php`; `app/Services/AdminMonitoringService.php`; `app/Services/Monitoring/DatabaseConnectivityProbe.php`; `MonitoringExecutor.php` | Existing monitoring operations; bounded read-only projections only. Monitoring configuration updates remain governed mutations, not dashboard provider calls. |
| Audit/security | `AdminAuditSecurityController.php`; `arna_core/src/Audit/{Models,Services,Traits,Listeners}` | Existing audit/security operations; preserve immutable evidence and explicit resolution commands. |
| Identity / authorization | `arna_core/src/Authorization/{Models,Middleware,Services,Events}` | Authoritative permissions, roles, direct grants and application access. UDME consumes; it never grants or replaces. |
| Tenancy | `arna_core/src/Tenancy/**`; tenant-context and membership middleware in `routes/api.php` | Authoritative tenant membership and scope. Carry tenant/legal-entity/resource context and revalidate server-side. |
| Public content | `arna_core/src/Domains/PublicContent/**`; `app/Http/Controllers/PublicContentController.php`; Corporate Site controllers/routes | Published public projection only; editorial/admin data stays private. |
| Documents / files | `arna_core/src/Domains/Documents/**`; `arna_core/src/Domains/FileManagement/**` | Document lifecycle/evidence and tenant file service remain domain-owned. Documents has code but no dedicated business-domain provider in the active provider array. |
| Finance | `arna_core/src/Domains/Finance/**`; `FinanceServiceProvider.php` | Finance owns ledger, reports, dividends, dimensions, policies, migrations and permissions; read-only dashboard projections. |
| Governance | `arna_core/src/Domains/Governance/**`; `GovernanceServiceProvider.php` | Governance owns meetings, bodies, terms, elections, lifecycle, policies, routes and tests. |
| Shareholder | `arna_core/src/Domains/Shareholder/**`; `ShareholderServiceProvider.php` | Shareholder register, holdings, certificates, evidence and permissions remain domain-owned. |
| Loan | `arna_core/src/Domains/Loan/**`; `LoanServiceProvider.php` | Loan products, servicing, repayment, reconciliation and policies remain domain-owned. |
| Wallet | `arna_core/src/Domains/Wallet/**`; `WalletServiceProvider.php` | Wallet, obligations, payments, allocations, reversals and policies remain domain-owned. |
| Organization | `arna_core/src/Domains/Organization/**`; root routes/migrations | Organization units, assignments, audit events and hierarchy policies exist, but no dedicated Organization provider is in the active provider array. |
| People | `arna_core/src/Domains/People/**`; root routes/migrations | Person/employee, tenant-access and workforce aggregate code exists; no dedicated People provider is active. Sensitive fields need field-level projection. |
| Tasks | `arna_core/src/Domains/Task/**`; root routes/migrations | Task model/controller/service/policy exists; no dedicated Task provider is active. |
| PublicContent | `arna_core/src/Domains/PublicContent/**`; root controllers/routes | Content models and public/editorial routes exist; no dedicated PublicContent provider is active. |
| API routing / middleware | `routes/api.php`; `app/Http/Middleware/**`; `arna_core/src/Authorization/Middleware/**`; `arna_core/src/Tenancy/Middleware/**` | Canonical endpoint and enforcement boundary; do not create shadow routes or weaken middleware. |
| Schema / persistence | `database/migrations/**`; `arna_core/src/Domains/*/Database/Migrations/**`; domain models/repositories | Reuse current schema. W0/W1 adds no business tables or migrations. Any registry persistence needs a separate design and owner approval. |
| Tests / quality gates | `tests/**`; domain `Tests/**`; `.github/workflows/admin-*-a4.yml`; `.github/workflows/arna-admin-audit-security.yml` | Existing tests are domain-specific; add focused contract/authorization/provider tests. |

## 3. Domain module and provider inventory

Recursive tree contains 11 domain roots:

| Domain root | Path entries | Current-main ownership evidence |
|---|---:|---|
| Documents | 25 | Models, lifecycle events, type registry, evidence capture, signing verification and workflow authorization |
| FileManagement | 4 | File model and tenant file service |
| Finance | 207 | Models, migrations, policies, services, repositories, API controllers/routes, permission catalogues and tests |
| Governance | 199 | Models, migrations, election/meeting services, policies, routes, seeders and tests |
| Loan | 138 | Models, migrations, controllers, policies, services and permission/role seeders |
| Organization | 11 | Organization units, assignments, audit events and hierarchy policies |
| People | 10 | Person, employee, tenant-access models, policies and workforce aggregate provider |
| PublicContent | 7 | Public content, corporate pages/entries/inquiries/layouts and layout revisions |
| Shareholder | 99 | Shareholders, share classes/holdings, certificates, import decisions, register evidence, controllers, migrations and permissions |
| Task | 9 | Task model, controller, service and policy |
| Wallet | 90 | Wallet, obligation, payment/allocation/reversal models, migrations, controllers, policies, services and permissions |

The active business-domain provider files in this captured tree are:
- `arna_core/src/Domains/Finance/Providers/FinanceServiceProvider.php`
- `arna_core/src/Domains/Governance/Providers/GovernanceServiceProvider.php`
- `arna_core/src/Domains/Loan/Providers/LoanServiceProvider.php`
- `arna_core/src/Domains/Shareholder/Providers/ShareholderServiceProvider.php`
- `arna_core/src/Domains/Wallet/Providers/WalletServiceProvider.php`

`arna_core/src/Providers/CoreServiceProvider.php` binds shared Core services (including authorization, audit, tenancy, documents, files and calendar adapters) and loads Core migrations. It does not register dedicated providers for Documents, FileManagement, Organization, People, PublicContent or Task. Calendar, Notifications and Communications have root/Core wiring rather than dedicated business-domain providers in the active provider array. Do not equate directory presence with modular provider registration.

These are source-root counts, not endpoint counts or completion percentages. This is the complete set of 11 `arna_core/src/Domains/*` roots in the captured tree.

## 4. Domain catalogue decision and D01–D30 disposition

The current-main architecture traceability record explicitly says the constitution's 24-domain model and the unmerged D01–D30 foundation candidate require reconciliation. API PR #395 is not current-main source. Therefore:
- Do not treat D01–D30 as an approved canonical catalogue in W0.
- Do not discard the 24-domain constitution model.
- Keep `domain_catalogue_id` and `domain_catalogue_version` explicit in the v2 contract.
- Populate domain nodes only from an owner-approved catalogue and explicit mapping to application, routes, services, policies, tables and permissions.
- Mark unmatched rows `unmapped`, `partial` or `not_implemented`; do not infer ownership from labels.

This is an owner decision gate before W0 registry population, not a reason to weaken the v2 contract.

## 5. Current route and security boundary findings

- Public corporate content read routes are separate from authenticated administration routes.
- Corporate Site page/layout/editorial administration uses Sanctum, password-change enforcement and `public-content.review`.
- Platform registry endpoints are under `/admin/platform`, with application access and specific read/manage permissions.
- Tenant-bound routes require membership plus domain permissions.
- Admin audit/security endpoints are tenant-bound and require `app.admin.access` plus specific audit/security permissions.
- Executive overview is tenant-scoped and separately checks `dashboard.executive.view`.
- Platform-scoped aggregate registry metadata is distinct from tenant-scoped business data.

**A2 finding:** route authorization exists, but UDME needs separate node-entry, per-widget permission and data-scope evaluation. Frontend route visibility is not authorization.

## 6. Current API gaps against UDME

1. No current-main universal node registry with stable parent-child identities.
2. No current-main v2 discovery/composition API.
3. No universal provider-key registry with contract version, lineage, freshness and status.
4. No common composition state contract for partial, stale, unavailable, forbidden and timed-out providers.
5. Domain catalogue and application ownership mapping are not approved/reconciled.
6. Some code modules lack dedicated provider registration; root-wired modules need ownership/boot-registration reconciliation before adapter creation.
7. Traffic/visitor analytics and page-level usage are not established as a unified telemetry provider.
8. Public projection allowlisting must be separate from private Global/Executive/Platform payloads.

## 7. A2 exit decision

**A2 source inventory is closed for the captured API current-main tree.** The platform controllers, routes, authorization/tenancy/audit foundations, all 11 domain roots, active provider registrations and ownership exceptions are mapped. A2 does not certify D01–D30 as the canonical catalogue, nor does it claim every domain is fully implemented. Domain catalogue reconciliation and missing provider ownership are explicit W0 prerequisites.

**Guardrails:** no new business tables, no migrations, no direct domain writes, no permission grants, no public exposure of private data, no wholesale stale-donor cherry-picks, no merge or deployment.

## 8. Source evidence

- API main: https://github.com/akefadaka-git/arna-api/commit/ba07789ab147ea3101a1be9f7351f6715b151602
- Recursive tree: https://api.github.com/repos/akefadaka-git/arna-api/git/trees/ba07789ab147ea3101a1be9f7351f6715b151602?recursive=1
- API routes: https://github.com/akefadaka-git/arna-api/blob/ba07789ab147ea3101a1be9f7351f6715b151602/routes/api.php
- Core provider: https://github.com/akefadaka-git/arna-api/blob/ba07789ab147ea3101a1be9f7351f6715b151602/arna_core/src/Providers/CoreServiceProvider.php
- Architecture traceability: https://github.com/akefadaka-git/arna-api/blob/ba07789ab147ea3101a1be9f7351f6715b151602/docs/architecture/ARNA-EPMP-001-A1-IMPLEMENTATION-TRACEABILITY-MATRIX-001.md
