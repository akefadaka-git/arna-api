# ARNA Universal Admin — A2 Current-Main Source Crosswalk

**Document ID:** ARNA-ADMIN-A2-XWALK-API-001  
**Status:** A2 evidence baseline closed for the captured source trees; implementation not authorized by this document  
**Date:** 2026-12-22 EAT  
**Repository:** `akefadaka-git/arna-api`  
**Exact source baseline:** `ba07789ab147ea3101a1be9f7351f6715b151602`  
**Tree:** 1,689 entries; recursive tree response was not truncated.

## 1. Closure scope and rules

This crosswalk maps the current API source ownership that the Universal Dashboard Management Engine (UDME) may read or link to. It is not a claim that every domain already exposes an Admin dashboard API. The API remains the authority for business data, authorization and domain mutations. UDME providers are read-only projections; all mutations remain on the owning domain's command/service endpoints.

The owner-directed logical hierarchy is:

`Global (DB01) → Executive (DB02) → Platform (DB08) → Application → Domain (D01–D30) → Department / functional view`.

DB family identifiers and D-domain identifiers remain separate catalogues. Parentage, application ownership, audience and permission must be explicit registry metadata; never infer them from labels or numeric IDs.

## 2. API control-plane source map

| Capability | Current-main source of truth | Current disposition / W0-W1 use |
|---|---|---|
| Platform overview | `app/Http/Controllers/Admin/PlatformOverviewController.php`; route `GET /api/admin/platform/overview` | Existing aggregate read endpoint; adapter candidate after permission/scope review. |
| Application registry | `app/Http/Controllers/Admin/PlatformApplicationsController.php`; `arna_core/src/Authorization/Models/PlatformApplication.php`; `GET /api/admin/platform/applications` | Existing registry; canonical app identity must be normalized into UDME nodes. |
| Domain inventory | `app/Http/Controllers/Admin/PlatformDomainInventoryController.php`; `GET /api/admin/platform/domains` | Existing inventory; D01–D30 ownership crosswalk still needs explicit verified mapping, not inferred from names. |
| Integration inventory / registry | `PlatformIntegrationInventoryController.php`, `PlatformIntegrationRegistryController.php`, `PlatformIntegrationOperationsController.php`; `app/Services/Admin/*Integration*Recorder.php` | Existing integration surface; registry and health adapters should preserve lifecycle ownership. |
| Provider adapters | `PlatformProviderAdapterController.php`; workflow `.github/workflows/admin-provider-adapters-health-a4.yml` | Existing provider-adapter health surface; not yet a universal UDME provider registry. |
| Monitoring | `MonitoringOperationsController.php`; `app/Services/AdminMonitoringService.php`; `app/Services/Monitoring/DatabaseConnectivityProbe.php`; `MonitoringExecutor.php` | Existing monitoring operations; expose bounded, read-only health projections. |
| Audit/security | `AdminAuditSecurityController.php`; `arna_core/src/Audit/{Models,Services,Traits,Listeners}` | Existing audit and security-event operations; keep immutable evidence and explicit resolution commands. |
| Identity / authorization | `arna_core/src/Authorization/{Models,Middleware,Services,Events}` | Authoritative permission, role, user grant and application access foundation. UDME must consume, never replace or grant. |
| Tenancy | `arna_core/src/Tenancy/**`; tenant-context middleware and membership enforcement in `routes/api.php` | Authoritative tenant membership and scope. Dashboard context must carry tenant/legal-entity/resource scope. |
| Public content | `arna_core/src/Domains/PublicContent/**`; `app/Http/Controllers/PublicContentController.php`; Corporate Site controllers/routes | Published public projection only. Private admin and editorial data must never leak to public endpoints. |
| Documents / files | `arna_core/src/Domains/Documents/**`; `arna_core/src/Domains/FileManagement/**` | Domain-owned document lifecycle, immutable binary store and tenant-scoped file service. |
| Finance | `arna_core/src/Domains/Finance/**` | Finance owns ledger, reports, dividends, accounting dimensions and finance permissions; dashboard provider is read-only. |
| Governance | `arna_core/src/Domains/Governance/**` | Governance owns meetings, bodies, terms, elections, candidate lifecycle and governance permissions. |
| Shareholder | `arna_core/src/Domains/Shareholder/**` | Shareholder register, holdings, certificates, evidence and role/permission grants remain domain-owned. |
| Loan | `arna_core/src/Domains/Loan/**` | Loan products, servicing, repayment, reconciliation and policies remain domain-owned. |
| Wallet | `arna_core/src/Domains/Wallet/**` | Wallet, obligations, payments, allocations, reversals and policies remain domain-owned. |
| Organization | `arna_core/src/Domains/Organization/**` | Organization units, assignments, hierarchy policies and audit events; candidate organizational tree provider. |
| People | `arna_core/src/Domains/People/**` | Person/employee records, tenant access and workforce aggregate provider; sensitive fields require field-level projection. |
| Tasks | `arna_core/src/Domains/Task/**` | Task controller/service/model/policy; operational work queues are domain-owned. |
| API routing / middleware | `routes/api.php`; `app/Http/Middleware/**`; `arna_core/src/Authorization/Middleware/**`; `arna_core/src/Tenancy/Middleware/**` | Canonical endpoint and enforcement boundary. Do not create shadow routes or weaken middleware. |
| Schema / persistence | `database/migrations/**`; `arna_core/src/Domains/*/Database/Migrations/**`; domain models/repositories | Reuse existing schema. W0/W1 must not introduce new business tables or run migrations. Any future registry persistence requires a separate design and owner approval. |
| Tests / quality gates | `tests/**`; domain `Tests/**`; `.github/workflows/admin-*-a4.yml`; `.github/workflows/arna-admin-audit-security.yml` | Existing tests are domain-specific; add focused contract/authorization/provider tests without broad workflow duplication. |

## 3. Domain inventory (recursive tree confirmed)

The current source tree contains these domain roots. Counts are path entries under each root, not counts of implemented endpoints or completed business workflows.

| Domain root | Path entries | Observed ownership anchors |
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

This is a complete list of the 11 `arna_core/src/Domains/*` roots in the captured tree. It does not assert that D01–D30 are all represented by these 11 roots; the D01–D30-to-domain/application/route mapping remains an explicit follow-on source audit and must preserve unimplemented/unmapped states.

## 4. Current route and security boundary findings

- Public corporate content read routes are separate from authenticated administration routes.
- Corporate Site page/layout/editorial administration is protected by `auth:sanctum`, password-change enforcement and `public-content.review`.
- Platform registry endpoints are under `/admin/platform`, protected by authenticated platform access and specific read/manage permissions.
- Tenant-bound routes require tenant membership and additional domain permission checks.
- Admin audit/security endpoints are tenant-bound and require `app.admin.access` plus specific audit/security permissions.
- Executive overview is a tenant-scoped route and separately checks `dashboard.executive.view`.
- The route file explicitly distinguishes platform-scoped aggregate registry metadata from tenant-scoped business data.

**A2 finding:** route-level authorization exists, but UDME still needs a separate entry permission, widget permission and data-scope evaluation. Frontend route visibility is never an authorization boundary.

## 5. Current API gaps against UDME

1. No current-main universal dashboard node registry with stable parent-child identities.
2. No current-main v2 node/manifest discovery and composition API.
3. No universal provider-key registry with contract version, lineage, freshness and status metadata.
4. No common dashboard composition status contract for partial, stale, unavailable, forbidden and timed-out providers.
5. No complete authoritative D01–D30 → application → route/controller/service/table/permission crosswalk.
6. Traffic/visitor analytics and page-level usage are not established as a unified telemetry provider in this source map.
7. Public projection allowlisting must be explicit and separate from private Global/Executive/Platform payloads.

## 6. A2 exit decision

**Closed with bounded disposition.** The API source tree and major ownership boundaries are inventoried and mapped. The 11 domain roots, platform controllers, authorization/tenancy/audit systems, route groups and public-content boundary are identified. A2 does not certify all D01–D30 workflows as implemented; unmapped catalogue rows must be explicitly marked `unmapped`, `partial` or `not implemented` in the follow-on domain crosswalk.

**Implementation guardrails:** no new business tables, no migrations, no direct writes to domain data, no new permission grants, no public projection of private data, no broad cherry-pick from stale donors, no merge or deployment.

## 7. Source evidence

- API main commit: https://github.com/akefadaka-git/arna-api/commit/ba07789ab147ea3101a1be9f7351f6715b151602
- Recursive tree: https://api.github.com/repos/akefadaka-git/arna-api/git/trees/ba07789ab147ea3101a1be9f7351f6715b151602?recursive=1
- API routes: https://github.com/akefadaka-git/arna-api/blob/ba07789ab147ea3101a1be9f7351f6715b151602/routes/api.php
- Platform overview controller: https://github.com/akefadaka-git/arna-api/blob/ba07789ab147ea3101a1be9f7351f6715b151602/app/Http/Controllers/Admin/PlatformOverviewController.php
