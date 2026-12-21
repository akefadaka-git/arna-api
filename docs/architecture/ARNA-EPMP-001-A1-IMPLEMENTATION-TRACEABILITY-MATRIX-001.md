# ARNA Enterprise Implementation — A1 Evidence Reconciliation & Traceability Matrix

**Document ID:** ARNA-EPMP-001-A1-TM-001  
**Version:** 1.0.0  
**Status:** Frozen A1 repository evidence baseline  
**Assessment date:** 2026-12-21  
**Authority:** [ARNA Enterprise Implementation Master Plan & Architecture Constitution, ARNA-EPMP-001 v1.0.0](ARNA-ENTERPRISE-IMPLEMENTATION-MASTER-PLAN-001.md)  
**Scope:** `akefadaka-git/arna-api` and `akefadaka-git/arna-app`  
**Change class:** Documentation only. No application source, workflow, database, deployment or production changes are authorized by this record.

## 1. Purpose and interpretation

This matrix records the observable implementation state against ARNA-EPMP-001. It separates merged mainline implementation from unmerged branch work, static contracts from runtime proof, and repository evidence from production state.

Status meanings:

- **Foundation on main:** relevant implementation exists on the inspected main SHA; acceptance may still be incomplete.
- **Partial on main:** only a subset of the constitutional capability exists.
- **Unmerged candidate:** implementation exists on a branch or PR but is not part of main.
- **Gap / not evidenced:** no sufficient implementation evidence was found in the inspected mainline and active candidate inventory.
- **Verification blocker:** code exists, but required tests, migration, runtime or operational evidence is failing, pending or absent.

A directory, migration, route, PR or green isolated workflow does not alone establish a complete or production-ready capability.

## 2. Immutable assessment baseline

| Repository | Branch | Exact assessed SHA | Source |
|---|---|---|---|
| API | `main` | `e38eed4c519672b210c018cf1595791bf619afae` | [Commit](https://github.com/akefadaka-git/arna-api/commit/e38eed4c519672b210c018cf1595791bf619afae) |
| App | `main` | `a1bcafe76d179f5d13278017b9603952f97cc285` | [Commit](https://github.com/akefadaka-git/arna-app/commit/a1bcafe76d179f5d13278017b9603952f97cc285) |

The constitution itself remains at API main commit `e38eed4c519672b210c018cf1595791bf619afae`. This matrix does not amend, supersede or reinterpret that constitution.

## 3. Repository-wide branch inventory

All branch pages and all PR pages were enumerated at assessment time.

| Repository | Branch refs | PR records | Open PRs | Merged PRs | Closed, unmerged PRs | Branch refs not appearing as a PR head |
|---|---:|---:|---:|---:|---:|---:|
| API | 306 | 400 | 192 | 171 | 37 | 87 |
| App | 203 | 281 | 137 | 113 | 31 | 44 |
| **Total** | **509** | **681** | **329** | **284** | **68** | **131** |

Branch refs without a PR-head relationship are not automatically classified as obsolete or safe to delete. They are retained as unassociated work/history refs until their owner, purpose and retention disposition are established. No branch deletion or cleanup was performed.

### 3.1 High-impact branch comparisons against current main

| Branch / PR | Comparison with main | Finding |
|---|---|---|
| API PR [#404](https://github.com/akefadaka-git/arna-api/pull/404), `integration/arna-api-release-resolved-2026-12-20` | 38 ahead / 3 behind; 28 changed files | Current tenant-access and Communications integration candidate. Draft; not release-ready. |
| App PR [#284](https://github.com/akefadaka-git/arna-app/pull/284), `integration/arna-ui-release-resolved-2026-12-20` | 25 ahead / 0 behind; 41 changed files | Admin Identity, Communications and Organization UI integration candidate. Open and non-draft; browser SSO gate fails. |
| API PR [#49](https://github.com/akefadaka-git/arna-api/pull/49), `fix/organization-domain-production-gaps` | 132 ahead / 2,629 behind | Uses legacy `mases_core` paths. Stale and structurally divergent; do not merge or cherry-pick as a current-main implementation. |
| API `feat/a3-1-canonical-role-assignment-20261219` | 26 ahead / 6 behind | Unmerged role-assignment candidate; rebase and reconcile with Policy v2 before use. |
| API `feat/legal-content-a3-implementation` | 59 ahead / 3 behind | Modern but unmerged Legal Content implementation candidate. |
| API `feat/ga-a3-agenda-drafts` | 43 ahead / 2,474 behind | Legacy `mases_core` namespace; stale. |
| API `feat/governance-attendance-a3` | 46 ahead / 2,622 behind | Legacy `mases_core` namespace; stale. |
| API `feat/a3-calendar-current-main-integration` | 77 ahead / 2,455 behind | Legacy `mases_core` namespace; stale. |
| API `feat/a3-2-workforce-aggregate` | 20 ahead / 1,999 behind | Legacy `mases_core` namespace; stale. |
| API `feat/production-identity-shareholder-init` | 66 ahead / 771 behind | Diverged; requires current-main reconciliation before any use. |
| API `feature/a3-3-integration-center-api` | 0 ahead / 480 behind | No unique commits relative to main; stale ref. |
| API `feat/finance-gl-integrity-phase1` | 0 ahead / 2,482 behind | No unique commits relative to main; stale ref. |
| API `feat/admin-tenant-access-remediation-20261220` | 1 ahead / 3 behind; one changed workflow file | Does not contain the full tenant-access implementation. |
| API PR [#375](https://github.com/akefadaka-git/arna-api/pull/375) | Open draft | Policy v2 and temporal role-assignment foundation remains unmerged. |
| API PR [#395](https://github.com/akefadaka-git/arna-api/pull/395) | Open draft; 22 files | D01–D30 platform foundation remains unmerged; reconcile its 30-domain catalogue with the constitution's 24-domain model before adoption. |

The branch sweep is a repository-reference and PR-state assessment across all 509 refs. Detailed source-diff and exact-SHA CI review concentrated on mainline and the active/high-impact candidate workstreams listed here; this document does not claim a line-by-line audit of every file on every historical or unassociated branch.

## 4. Service-provider registration and module ownership

### 4.1 Executable provider list on API main

The active array in [`bootstrap/providers.php`](https://github.com/akefadaka-git/arna-api/blob/e38eed4c519672b210c018cf1595791bf619afae/bootstrap/providers.php) registers:

1. `AppServiceProvider`
2. `CoreServiceProvider`
3. `AuthServiceProvider`
4. `ShareholderServiceProvider`
5. `PolicyServiceProvider`
6. `WalletServiceProvider`
7. `LoanServiceProvider`
8. `GovernanceServiceProvider`
9. `FinanceServiceProvider`

The file describes a Localization Service Provider in its comments, but the executable provider array does not include `LocalizationServiceProvider::class`; a repository search found no other active registration reference. `ArnaCoreServiceProvider` is explicitly described as not registered.

[CoreServiceProvider.php](https://github.com/akefadaka-git/arna-api/blob/e38eed4c519672b210c018cf1595791bf619afae/arna_core/src/Providers/CoreServiceProvider.php) loads `arna_core/src/Migrations` and binds shared Core services. The five registered business-domain providers load their respective domain configuration, services/policies, migrations and API routes.

Organization, People, Documents, Calendar, Notifications and Communications have code and/or routes/migrations, but do not have dedicated business-domain providers in the active provider array. Much of their wiring remains in root `routes/api.php`, root `database/migrations` or Core bindings. This is functional evidence, but a domain-boundary and ownership gap against the constitution's modular architecture.

**Acceptance criteria**
- The executable provider list and provider-order documentation agree.
- Every domain has an explicit owner for routes, services, policies, events, migrations and translations.
- Provider boot tests prove every required binding, route and migration is registered exactly once.
- No duplicate or stale provider binding remains; boot order is covered by automated tests.

### 4.2 Migration inventory on API main

| Migration location | Files |
|---|---:|
| `database/migrations` | 66 |
| `arna_core/src/Migrations` | 4 |
| Finance domain | 27 |
| Governance domain | 25 |
| Loan domain | 9 |
| Shareholder domain | 7 |
| Wallet domain | 6 |
| Policy domain | 1 |
| **Production-path inventory subtotal** | **145** |
| Governance test-only migration path | 1 |
| **All discovered migration files** | **146** |

The 66 root migrations include platform identity/tenant foundations, People, Organization, public content, documents, notifications, announcements, tasks, appointments and integration infrastructure. Organization and People persistence therefore exists, but is not owned by a dedicated module migration/provider path.

This is a source-tree count only. It is not evidence that 145 migrations have been applied to a production database or that production schema state matches the repository.

**Acceptance criteria**
- Clean disposable MySQL 8.0.32 install completes from the exact candidate SHA.
- Migration names, order, foreign keys, indexes, triggers, rollback behavior and seed dependencies are validated.
- Domain migration ownership is explicit and duplicate loading is ruled out.
- Production schema reconciliation is performed read-only before any separately authorized migration.

## 5. Authorization and role-to-permission reconciliation

### 5.1 Current catalogue and grant implementation

Evidence:
- [RoleCatalogue.php](https://github.com/akefadaka-git/arna-api/blob/e38eed4c519672b210c018cf1595791bf619afae/database/seeders/Data/RoleCatalogue.php)
- [PermissionCatalogue.php](https://github.com/akefadaka-git/arna-api/blob/e38eed4c519672b210c018cf1595791bf619afae/database/seeders/Data/PermissionCatalogue.php)
- [RolePermissionGrants.php](https://github.com/akefadaka-git/arna-api/blob/e38eed4c519672b210c018cf1595791bf619afae/database/seeders/Data/RolePermissionGrants.php)
- [RolePermissionSeeder.php](https://github.com/akefadaka-git/arna-api/blob/e38eed4c519672b210c018cf1595791bf619afae/database/seeders/RolePermissionSeeder.php)

The canonical role catalogue contains 12 roles: `super_admin`, `platform_admin`, `tenant_admin`, `manager`, `finance_manager`, `cashier`, `hr_manager`, `shareholder`, `board`, `president`, `secretary` and `ceo`. Finance-owned role definitions are appended from `FinanceRoleCatalogue`.

The approved enterprise role requirements also include COO, CFO, auditor and employee. Those roles are not in the current main role catalogue.

### 5.2 Critical permission-seeder discrepancy

The RolePermissionSeeder documentation says it syncs the canonical grant set, but its executable call is `permissions()->syncWithoutDetaching($permissionIds)`. That adds missing grants without detaching grants removed from the canonical map. Re-running the seeder therefore does not enforce the documented exact grant set and can preserve stale privileges.

**Acceptance criteria**
- Canonical role seeding is idempotent in both directions: grants are added and removed to match the approved map.
- Tests prove that removing a permission from a role revokes it on the next approved seed run and invalidates authorization caches.
- Every role has explicit platform, tenant, application, department and project scopes.
- Effective permissions are explainable and auditable across direct, role, group, policy and delegated grants.
- Expired, revoked and suspended assignments are excluded.
- Segregation-of-duties rules prevent conflicting approval, posting, review and audit powers.

### 5.3 Application-entry mismatch against the constitution

[ApplicationController.php](https://github.com/akefadaka-git/arna-api/blob/e38eed4c519672b210c018cf1595791bf619afae/app/Http/Controllers/ApplicationController.php) derives an application's access permission as `app.{application_slug}.access`. The Workspace route parent in [routes-workspace.ts](https://github.com/akefadaka-git/arna-app/blob/a1bcafe76d179f5d13278017b9603952f97cc285/src/router/routes-workspace.ts) requires `app.app.access`.

In the current RolePermissionGrants map, `app.app.access` and `app.launcher.access` are explicitly granted to `platform_admin` and `tenant_admin`; `super_admin` receives them through its wildcard. They are not in the canonical grant lists for manager, finance_manager, hr_manager, shareholder, board, president, secretary, cashier or CEO.

This conflicts with the constitutional expectation that all roles have an authorized Launcher entry and that shareholders, Board and CEO have their approved Workspace access. It is a P0 access-matrix defect unless separately authorized direct grants exist; no live database grants were inspected in A1.

**Acceptance criteria**
- A role-by-application matrix explicitly tests all 12 current roles plus COO, CFO, auditor and employee.
- Every role receives the intended Launcher and Workspace entry; disabled applications remain unavailable.
- Shareholder, Board, CEO, CFO, COO, auditor and employee scopes match the approved owner matrix.
- Backend authorization remains authoritative; frontend route guards are UX only.
- Negative tests cover unauthorized app entry, cross-tenant access, privilege escalation and stale grants.

### 5.4 Authorization candidate work

- API [PR #375](https://github.com/akefadaka-git/arna-api/pull/375): Policy v2 and temporal role assignment; draft, not merged.
- API [PR #373](https://github.com/akefadaka-git/arna-api/pull/373): access-control management API specification; draft.
- App [PR #251](https://github.com/akefadaka-git/arna-app/pull/251) and [PR #246](https://github.com/akefadaka-git/arna-app/pull/246): frontend authorization alignment; draft.
- App [PR #284](https://github.com/akefadaka-git/arna-app/pull/284): Admin Identity UI integration candidate.

These are candidate work, not current mainline capability.

## 6. Frontend-to-API contract reconciliation

### 6.1 Existing mainline contract surface

App main contains typed API modules for Account, Auth, Appointments, Calendar, Communications announcements/notifications, Executive Overview, Files, Finance, Governance, Loans, Locale, Notifications, People, Public Content, Public Site, Shareholders, Tasks and Wallet.

API main has:
- Root routes in [routes/api.php](https://github.com/akefadaka-git/arna-api/blob/e38eed4c519672b210c018cf1595791bf619afae/routes/api.php).
- Domain route files for Finance, Governance, Loan, Shareholder and Wallet.
- A route surface for identity, public site/content, files, People, basic Organization units/assignments, tasks, Calendar/appointments, notifications, announcements, platform inventory and integrations.

### 6.2 Confirmed or material contract gaps

| Contract | API main | App main / candidate | Assessment |
|---|---|---|---|
| Tenant Access / Admin Identity | Tenant access routes and `TenantGroup` model are absent from main. | Admin Identity Access UI is in App PR #284. | Candidate pair exists; API PR #404 supplies missing backend work but is not passing all gates. |
| Direct/group Communications | Announcements and notifications exist; conversation endpoints and conversation persistence are absent from main. | Conversation API/UI is in App PR #284. | Unmerged pair; exact API acceptance still fails. |
| Organization Management | Main exposes `/organization/units` and assignment endpoints only. | App PR #284 adds a management API expecting `/organization/management/departments`, `employee-assignments`, `projects`, `executive-scopes`, transfers, leadership and project-team operations. | **Contract mismatch.** API PR #404 does not supply these management endpoints. |
| Welcome-first Launcher | Launcher API filters applications by `app.{slug}.access`; role grants are incomplete. | App PR #266 is draft; PR #285 is draft; PR #269 merged to an integration branch, not main. | Partial/unmerged. |
| Legal Content | No complete published-only Legal Content API is established on main. | App PRs #279 and #281 are draft and target integration/feature branches. | Unmerged cross-repository work. |
| Locale persistence | API `POST /locale` exists. | App `saveLocalePreference` is used by AppShell and Account Center; store comments still contain obsolete claims that the endpoint does not exist. | Function is wired; documentation/comment cleanup is required, not a missing endpoint. |
| Governance sequential forms | Governance API supports extensive election, candidate, proxy and meeting lifecycles. | Form 01/02/03 work is partly merged; Form 04 and browser/HTTP acceptance remain in draft/integration branches. | Partial; sequential 24-form completion is not proven. |

Organization evidence:
- API main [routes/api.php](https://github.com/akefadaka-git/arna-api/blob/e38eed4c519672b210c018cf1595791bf619afae/routes/api.php), Organization section.
- API main [OrganizationController.php](https://github.com/akefadaka-git/arna-api/blob/e38eed4c519672b210c018cf1595791bf619afae/arna_core/src/Domains/Organization/Http/Controllers/OrganizationController.php).
- App candidate [organization/api.ts on integration branch](https://github.com/akefadaka-git/arna-app/blob/integration/arna-ui-release-resolved-2026-12-20/src/features/organization/api.ts).
- API legacy Organization PR [#49](https://github.com/akefadaka-git/arna-api/pull/49) is 2,629 commits behind main and uses legacy `mases_core` paths; it is not a safe current-main contract source.

**Acceptance criteria**
- A generated route/API contract register lists every App request, HTTP method, path, request schema, response schema, permission and tenant scope.
- Every frontend call has a matching backend route on the exact paired SHAs.
- Contract tests run against the actual API, not only mocked/static fixtures.
- Organization Management has a current-main backend before its UI is considered integrated.
- No route, permission slug, request field or response field is invented by the frontend.

## 7. Failed API CI evidence and exact-SHA blockers

### 7.1 API main

Run [#50699972940](https://github.com/akefadaka-git/arna-api/actions/runs/50699972940), SHA `e38eed4c519672b210c018cf1595791bf619afae`:

- 2,487 tests; 10,646 assertions.
- 14 failures, 2 errors, 38 skips.
- All 16 failures/errors are in `Tests\\Feature\\AdminTenantAccessHttpTest`.
- Most HTTP assertions receive 404/405 where the tests expect tenant-access routes.
- Two errors report missing class `MaaleArna\\Arna\\Core\\Tenancy\\Models\\TenantGroup`.
- The 38 skips include MySQL concurrency, row-lock, trigger, clean-install and database-specific acceptance tests.

Artifact: [#17397430168](https://github.com/akefadaka-git/arna-api/actions/runs/50699972940)  
SHA-256: `efa00070141e8be2e08bbfe5fb0aa031cab4da2dffd74437b735dd45ea9eaf42`.

The clean-install MySQL workflow [#50699972926](https://github.com/akefadaka-git/arna-api/actions/runs/50699972926) was cancelled. Tenant-isolation, brand guard and Finance FIN-02 focused checks passed on their own exact SHAs; they do not replace the failed full suite.

### 7.2 API integration candidate PR #404

Candidate SHA: `8ed78edb3c55f4bf34e6bd2e9056476b3b76e9c9`.

Full PHPUnit run [#50700367777](https://github.com/akefadaka-git/arna-api/actions/runs/50700367777):

- 2,501 tests; 10,902 assertions.
- 1 failure; 38 skips.
- Remaining failure: `CommunicationAnnouncementsTest::test_announcement_lifecycle_publishes_only_to_explicit_active_recipients`.
- The exact authorization error is `Required permission "announcement.view" not granted.`

Artifact: [#17397527694](https://github.com/akefadaka-git/arna-api/actions/runs/50700367777)  
SHA-256: `fd145d7480beecb6c69748b3512b12d578ed45611a431fe02dce06cb11f38d5f`.

Other candidate evidence:
- [API exact-SHA verification #50700367596](https://github.com/akefadaka-git/arna-api/actions/runs/50700367596): failed; full PHPUnit and Laravel Pint steps failed. Its MySQL clean-install migration-regression job passed.
- [Communications exact-SHA #50700367814](https://github.com/akefadaka-git/arna-api/actions/runs/50700367814): failed announcement lifecycle/authorization regression.
- [Platform Directory exact-SHA #50700367817](https://github.com/akefadaka-git/arna-api/actions/runs/50700367817): failed container initialization and JUnit artifact upload.
- [Targeted regression #50700367705](https://github.com/akefadaka-git/arna-api/actions/runs/50700367705): failed exact Feature 4 skip-delegation verification.
- [Form 01 clean-install MySQL #50700367668](https://github.com/akefadaka-git/arna-api/actions/runs/50700367668): failed announcement security/lifecycle/atomicity tests.
- [A4.1 focused MySQL #50700367716](https://github.com/akefadaka-git/arna-api/actions/runs/50700367716): pending at last status read.
- [Clean-install MySQL #50700367784](https://github.com/akefadaka-git/arna-api/actions/runs/50700367784): in progress at last status read.

The API #404 candidate contains the missing TenantGroup model, tenant-access controller/service, migrations and routes. It has materially reduced the mainline tenant-access failure, but is not green.

### 7.3 App integration candidate PR #284

Candidate SHA: `be2cb8e7c250201db04479def5e570730c21d4ff`.

Passed exact-SHA checks include frontend verification, Admin Identity Access, Finance API integration, AppShell, account pair, role application matrix and Form 02 integration. The isolated MySQL browser SSO run [#50665635133](https://github.com/akefadaka-git/arna-app/actions/runs/50665635133) failed at the step verifying browser login, five-host builds, cross-platform SSO, authorization and revocation.

The App PR is open and non-draft while this required workflow is failing. No PR metadata was changed during A1.

## 8. Frozen implementation traceability matrix

| ID / work package | Mainline capability and evidence | Branch / PR evidence | State | Acceptance criteria for closure |
|---|---|---|---|---|
| A0 — immutable baseline and release control | Exact API/App main SHAs recorded above; API master plan is versioned on main. | API PR #404 is 3 commits behind main; App PR #284 is 25 ahead. | Verification blocker | Freeze exact paired SHAs; prove clean install, full regression and frontend verification on the same pair; retain draft PRs until all gates pass. No merge/deploy without owner approval. |
| P0 — Identity, authentication and tenant isolation | Sanctum auth, MFA, device sessions, tenant context/membership and isolation middleware/tests. | API PR #404 adds tenant access; API PR #375 adds Policy v2; App PR #284 adds Admin Identity UI. | Foundation / partial | Exact-SHA positive and negative tests for all authentication paths, tenant boundaries, revoked membership, cross-tenant object access and session revocation. |
| P0 — RBAC/ABAC/ReBAC and application entry | 12-role catalogue, permission catalogue, role grants, middleware and model policies. | API PR #375 and App PR #251/#246 remain draft. | Partial; P0 gap | Add COO/CFO/auditor/employee; correct seeder revocation semantics; approve all role-to-app/page/data scopes; all roles receive intended Launcher/Workspace entry; prove SoD, expiry, delegation and cross-tenant denials. |
| P1 — Organization Management | Organization units, hierarchy and assignments; root migrations and `/organization/units` routes. | App PR #284 adds departments, leadership, transfers, projects and project teams; API PR #49 is legacy/stale. | Partial; API/App contract mismatch | Current-main API for the approved 12 departments, heads/coordinators, employee transfers, project lifecycle, teams and scoped project permissions; exact API/App contract tests and MySQL hierarchy tests. |
| P1 — Governance, Board, GA and elections | Governance provider, bodies, positions, terms, appointments, memberships, meetings, attendance, election, candidate intake, objections/appeals, proxy and manual ballot components. | API PRs #368/#396/#397 and App PRs #264/#277/#278/#280 remain open/draft or integration-only. | Strong foundation / partial | Complete the approved sequential forms; enforce independent nomination, committee, review and approval authorities; verify evidence, immutable history, privacy and concurrent transitions on MySQL. |
| P1 — Shareholder register and portal | Shareholder provider, share classes, holders, holdings, entries, certificates, register evidence and portal APIs. | API PR #365/#381 and App PR #259 remain unmerged candidates; API branch `feat/production-identity-shareholder-init` is 771 commits behind. | Foundation / partial | Reconcile historical register from Sep 2016 E.C. using source evidence; verify ownership and transaction chronology, identity links, certificate lifecycle, eligibility-date logic and tenant isolation. No invented history. |
| P1 — Finance and General Ledger | Finance provider, 79 unique four-digit CoA accounts, journal/period/post/reversal, dimensions, trial balance, source mappings and settlement services. | API PR #405 documents seeder reconciliation; PR #359 adds historical/automatic dividend modes; Finance statements branches remain unmerged or stale. | Strong foundation / partial | Owner-approved CoA and seeder path; balanced double-entry, posting/reversal, close controls, source provenance, control-account reconciliation, statements, cash flow, tax, bank, AP/AR and asset acceptance. |
| P1 — Dividends and statutory reserve | Annual distribution/payable and governance settlement components; statutory reserve account exists in CoA. | API PR #359 adds manual historical and automatic per-share modes; not merged. | Partial | Verify 2016–2018 E.C. manual historical distributions, 2019 onward per-share calculation, approved eligibility date, tax/remittance, cancellation/reversal and reserve policy. Validate any 20% reserve target and 5% service payment against owner-approved legal/accounting policy. |
| P1 — People and HR | People profiles, identity links, employee records, person-tenant access and workforce foundations. | Workforce aggregate branch/PR work is unmerged or stale; App PR #284 adds Organization UI but not full HR. | Partial | Employee lifecycle, recruitment, contracts, transfers, attendance, payroll, benefits, training, performance and workforce reporting with tenant-scoped access and identity uniqueness. |
| P1 — Documents and records | Document registry/numbering, workflow aggregates, immutable evidence/signing and file management. | Mainline foundations exist; additional security and evidence PRs remain unmerged. | Foundation / verification required | Retention, classification, legal hold, immutable evidence, signature authority, permission-scoped shares, restore, audit and database/filesystem rollback acceptance. |
| P1 — Strategy, plans and performance | Executive overview and reporting foundations; platform strategy catalogue work is not fully established on main. | API PR #395 D01–D30 foundation and strategy documentation branches are draft. | Partial / unmerged | Reconcile D01–D30 against the constitution's 24 domains; implement strategy cascade, annual/department/team plans, KPI/OKR, Balanced Scorecard, owners, review cadence and audit trail. |
| P1 — Admin control plane and platform directory | Platform overview, application registry, domain inventory, integrations, audit and security-event routes. | API PR #404 and App PR #284 integrate directory and identity; exact-SHA failures remain. | Partial | Prove tenant/platform boundary, read-only inventory, role/permission administration, application activation, audit atomicity, provider health and exact API/App contract. |
| P1 — Legal and Compliance | No complete integrated Legal Content lifecycle on main. | API PR #403 published-only public read; API `feat/legal-content-a3-implementation`; App PR #279/#281. | Unmerged candidate | Controlled legal-content authoring, approval, published-only public reads, version history, authority binding, evidence, Amharic/English alignment and legal-review signoff. Preserve `/legal` and `/legal/:slug`. |
| P1 — Communications | Announcements, notifications and delivery foundations. | API PR #404 adds conversations; App PR #284 adds direct/group messaging. | Partial; CI blocker | Direct/group messaging, participants, read state, delivery, role/tenant isolation, announcement approval/publishing and permission matrix; fix `announcement.view` grant and pass exact-SHA acceptance. |
| P1 — Launcher and five-app experience | Five app build entry points; launcher API filters by app access. | App PR #266 Welcome-first journey and #285 enabled-application launcher are drafts; #269 merged only to an integration branch. | Partial / unmerged | Welcome-first landing, every authorized enabled app visible, correct icon/description, role-scoped destinations, denied-app behavior, responsive and bilingual acceptance. |
| P1 — Localization and Ethiopian calendar | Amharic/English, Accept-Language propagation, locale preference API and Ethiopian calendar foundations. | Calendar integration branches exist; several are stale. | Foundation / verification required | Persist locale consistently; reconcile provider registration comments; test Ethiopian calendar boundaries, date conversions, timezone and locale formatting across API/App. |
| P2 — Public corporate website and content | Public pages, content, media, layout lifecycle, inquiries and moderation routes. | Public website checks passed on App integration candidate. | Strong foundation / partial | Published-only access, editorial approval, media scanning, sitemap, inquiries, localized public routes and legal/public content integration. |
| P2 — Commerce and logistics | Public content types include business/service/advertisement/marketplace; no complete transactional order/inventory lifecycle evidenced. | No active integrated commerce implementation candidate established in the assessed mainline/PR set. | Gap | Product/service catalogue, price and tax policy, cart/order lifecycle, payment reconciliation, inventory, fulfilment, shipment, return and audit acceptance. |
| P2 — Social media and Telegram | Generic integration registry, provider adapters, webhook/delivery infrastructure. | No complete platform-specific publishing and account-management implementation evidenced. | Gap / foundation only | Provider OAuth/scopes, secret rotation, account ownership, approval workflow, rate-limit handling, scheduling, publishing, analytics, revocation and audit tests. |
| P2 — Iroka / ARNA AI | Finance AI proposals and domain intelligence foundations. | API PR #236 and A3.1–A3.7 AI branch chain; App PR #141/#231; unmerged. | Partial; constitutional agent boundary not on main | Iroka-owned ARNA agent, separate human/agent/tenant/tool identities, scoped grants, retrieval ACLs, policy engine, revocation, immutable audit and approval-gated actions. No private Iroka memory or credentials exposed to ARNA. |
| P2 — Calendar, tasks and work management | Calendar, appointments, reservations, reminders, task/dependency APIs and frontend modules. | Several calendar A3 branches are stale or integration-only. | Foundation / partial | Recurrence/timezone/E.C. correctness, task ownership, project integration, resource conflicts, reminders, delivery outbox and independent-session MySQL concurrency tests. |
| P2 — Observability, security and resilience | Audit logs, security events, monitoring, integration health, delivery records, backup/restore workflows. | A5 readiness and security branches exist; some are stale or unmerged. | Foundation / verification required | Measured RPO/RTO, tested restore, alert delivery, incident procedures, credential rotation, evidence retention, dependency scanning and production-preflight evidence. |
| A4 — CI and release evidence | App main frontend verification passed; API main full suite failed. | API #404 and App #284 exact-SHA workflows have failures/pending checks. | **Not release-ready** | Full PHPUnit and MySQL suites green; no unexplained skips; JUnit artifacts and SHA-256 checksums; frontend/browser tests green; exact paired SHA; all failed jobs root-caused. |

## 9. A1 findings requiring explicit owner decisions before implementation

1. **Application-entry policy:** the canonical grant map does not grant Workspace/Launcher access to most enterprise roles, despite the constitution requiring role-appropriate entry. Freeze the complete 12+ role matrix before changing grants.
2. **Role grant reconciliation:** decide whether the role seeder is the authoritative exact set and correct its detach/revocation semantics in a separately approved A3 work package.
3. **Organization backend ownership:** App PR #284 expects department/project management endpoints that API main and API PR #404 do not provide. The legacy API PR #49 is too far behind and uses an obsolete namespace.
4. **Domain catalogue version:** reconcile the constitution's 24 domains with the D01–D30 foundation candidate before adopting either catalogue as canonical.
5. **Provider registration:** resolve the LocalizationServiceProvider documentation/executable-array discrepancy and assign explicit module ownership for root-wired domains.
6. **Candidate integration gates:** API PR #404 and App PR #284 are not a passing exact-SHA pair. Preserve the draft/review boundary until all API, MySQL and browser SSO failures are resolved.
7. **Historical finance/shareholder data:** no production data or applied schema was inspected. Historical records, legal reserve calculations, dividend eligibility and service payments remain subject to source evidence and owner-approved policy.

## 10. A1 change boundary and closure conditions

- No application code, workflow, migration, seeder, route, frontend component or production data was changed by this assessment.
- No PR was merged, retargeted, approved or converted.
- No deployment, production migration, SSH or production database access occurred.
- The only durable output of this freeze is this documentation record.
- Any amendment to this matrix requires a new version and a recorded change reason; the constitution remains immutable unless separately authorized.

**A1 result:** repository and PR inventory established; mainline, module registration, migration ownership, authorization grants, frontend/API contracts, high-impact branch divergence and exact-SHA CI blockers recorded. A3 implementation remains blocked on P0 authorization/tenant-access remediation, Organization API/App contract reconciliation, and green exact-SHA MySQL/full-suite evidence.

**Immediate next phase:** prepare an owner-reviewable P0 implementation package from this matrix. Do not start broad domain implementation or merge/deploy until that package and its acceptance gates are explicitly authorized.
