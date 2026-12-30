# ARNA P0 — Evidence-Backed Reconstruction and Scope Freeze

- **Document:** ARNA-P0-RECON-001
- **Assessment date:** 2026-12-30 (Africa/Addis_Ababa)
- **Status:** P0 reconstruction and destination-scope baseline ACCEPTED BY OWNER on 2026-12-30; legacy-source equivalence remains explicitly unresolved
- **Phase:** P0 — Discovery, reconstruction and scope freeze
- **Repositories:** `akefadaka-git/arna-api`, `akefadaka-git/arna-app`
- **API baseline:** `7f0c4293b2377a800b9187e86d3244d1e9bb5787`
- **App baseline:** `749bb1dae400635160b8dd0811f1e3a998ed6da7`
- **Change class:** documentation only; no application code, schema, migrations, seeders, workflows, repository settings, production data, database or deployment changes
- **Next phase:** P1 is NOT STARTED and must not begin until P0 acceptance is recorded.

## 1. Decision summary

This document consolidates the current destination-repository evidence into one P0 reconstruction and scope baseline. It freezes the **known ARNA destination scope** and the rules for preserving and extending existing capability. It does not assert that every legacy MASES behavior has been independently reconstructed.

The two canonical destination repositories do not contain a standalone legacy MASES source tree or the original MASES specification corpus. However, current App source files retain historical MASES specification references, and current ARNA documentation records the identity migration, historical branch dispositions, domain reconciliations and approved five-host architecture. Those are usable evidence of selected historical UI/contract intent, not a substitute for the original legacy backend, database, business rules or production records.

**P0 disposition: ACCEPTED BY OWNER on 2026-12-30.** The Owner accepted the evidence-backed destination scope freeze in chat. The historical MASES source/schema and business-equivalence limitations remain explicitly recorded as unresolved evidence limits, not hidden assumptions. P1 may now begin sequentially at P1.0a. This acceptance does not authorize merge, production changes, or deployment.

The Owner accepted this P0 baseline on 2026-12-30. P1 may proceed sequentially, beginning with P1.0a read-only integration reconciliation. This P0 document remains a scope/evidence record; it does not authorize PR merge, code implementation beyond separately approved P1 gates, production changes or deployment.

## 2. Evidence method and limits

### 2.1 Inspected snapshots

| Repository | Branch | Exact SHA | Evidence |
|---|---|---|---|
| API | `main` | `7f0c4293b2377a800b9187e86d3244d1e9bb5787` | [API main commit](https://github.com/akefadaka-git/arna-api/commit/7f0c4293b2377a800b9187e86d3244d1e9bb5787) |
| App | `main` | `749bb1dae400635160b8dd0811f1e3a998ed6da7` | [App main commit](https://github.com/akefadaka-git/arna-app/commit/749bb1dae400635160b8dd0811f1e3a998ed6da7) |

The API recursive tree contained 1,758 entries; the App tree contained 883 entries at inspection time. These counts describe repository tree entries, not feature completion.

### 2.2 Source inventory inspected

- API domain roots: `Documents`, `FileManagement`, `Finance`, `Governance`, `Loan`, `Organization`, `People`, `PublicContent`, `Shareholder`, `Task`, `Wallet` under `arna_core/src/Domains/`.
- App feature roots: `account`, `admin-dashboard`, `appointments`, `auth`, `calendar`, `communications`, `dashboard`, `executive-overview`, `files`, `finance`, `governance`, `launcher`, `loans`, `locale`, `notifications`, `organization`, `people`, `portal`, `public-content`, `public-site`, `shareholders`, `tasks`, `wallet`.
- App entry roots: `workspace-entry/`, `portal-entry/`, `admin-entry/`, `finance-entry/`, `public-entry/`.
- API platform namespace/autoload: `MaaleArna\\Arna\\Core\\` → `arna_core/src/` in [composer.json](https://github.com/akefadaka-git/arna-api/blob/7f0c4293b2377a800b9187e86d3244d1e9bb5787/composer.json).
- API framework requirements observed: PHP `^8.3`, Laravel `^12.77.0` in the current manifest.
- App manifest specifies Node `>=20`, npm `>=10`, Vue/Vite package and five static builds. Exact dependency versions remain governed by the lockfile.

### 2.3 Evidence classes

- **PRESENT:** source/configuration exists on the inspected exact `main` snapshot.
- **PARTIAL:** a reusable foundation exists, but end-to-end workflow or cross-repository acceptance is incomplete.
- **PR-ONLY:** candidate exists on an unmerged branch/PR; not part of current main.
- **HISTORICAL:** older specification, branch, PR or workflow evidence; not current-main proof.
- **UNVERIFIED:** source presence does not prove runtime behavior or current acceptance.
- **MISSING:** not found in the inspected current-main source.
- **UNKNOWN:** cannot be determined from accessible evidence.

This was a repository-source and documentation reconstruction. It was not a production database inspection, MASES source checkout, live environment inspection, penetration test, legal review, or new test execution.

## 3. Product and platform identity freeze

The canonical product is **Maale Arna Smart System (ARNA)**, short brand **ዓርና**, owned by **Maale Arna Share Company**. The platform promise is **“One platform · One design language · All experiences.”**

The product is Amharic-first and Ethiopian-calendar-first, with Gregorian support and the target timezone Africa/Addis_Ababa. Product identity and brand terms must not revert to MASES/ማሴስ as the active product identity. Historical MASES names may appear only when describing source provenance, legacy identifiers or migration evidence.

Identity/namespace migration evidence:
- API canonical code root and namespace are `arna_core/` and `MaaleArna\\Arna\\Core`.
- The App identity-migration implementation record describes migration of active CSS tokens to `--arna-*`, removal of retired browser-storage fallback keys and stale MASES identifiers. That record is on the App main tree as documentation, but its recorded implementation SHA was an isolated historical branch head; it is not proof that every legacy backend path was migrated or that all A4 checks passed.
- Historical API PR/branch evidence identifies old `mases_core` paths and `MaaleArna\\MASES` namespace on stale, unmerged candidates. These are not approved transplant sources.

References:
- [App identity migration record](https://github.com/akefadaka-git/arna-app/blob/749bb1dae400635160b8dd0811f1e3a998ed6da7/docs/architecture/identity-migration/a3-app-implementation-record.md)
- [API governance election A2 reconciliation](https://github.com/akefadaka-git/arna-api/blob/7f0c4293b2377a800b9187e86d3244d1e9bb5787/docs/governance/elections/A2-RECONCILIATION.md)
- [API P2.4 current-main remediation specification](https://github.com/akefadaka-git/arna-api/blob/7f0c4293b2377a800b9187e86d3244d1e9bb5787/docs/governance/P2.4-current-main-remediation-spec.md)

## 4. MASES-to-ARNA reconstruction

### 4.1 What is verifiable

Current App source contains legacy provenance comments referring to frozen MASES Phase 2 UI architecture, design-system and component-catalogue documents. Examples include dashboard, shareholder portal, wallet, loans, legal and reusable component sources. This demonstrates that parts of the current frontend were designed against earlier MASES specifications and that historical UI behavior is embedded in source comments and implementation structure.

Current ARNA documentation also records:
- identity migration from MASES identifiers to canonical ARNA identifiers;
- explicit decisions not to restore wholesale legacy `mases_core` implementation branches;
- current-main domain reconciliations for Shareholder and Governance;
- a five-host ARNA integration freeze;
- App localization and route inventories.

### 4.2 What is not available

The inspected canonical repositories do not contain:
- a complete legacy MASES backend source tree;
- the full original MASES Phase 2 architecture/design-system/component-catalogue documents as standalone files;
- an authoritative legacy MASES database schema/data dictionary and migration history;
- a complete original MASES API route/permission inventory;
- verified production behavior or data mapping from the legacy MASES runtime.

Therefore, a line-by-line MASES backend-to-ARNA equivalence matrix cannot be truthfully marked complete from these repositories alone. The scope below is a **destination ARNA scope freeze**, not certification of complete legacy parity.

### 4.3 Preservation and reuse rule

Current ARNA `main` is the destination source of truth. Reuse current canonical domain models, routes, migrations, services, policies and tests. Historical MASES branches may be inspected as provenance only; no wholesale cherry-pick, restoration, migration transplant or schema recreation is authorized by this P0 record. Every candidate must be reconciled against current main and accepted on its exact candidate SHA.

## 5. Destination capability inventory and disposition

| Capability | API evidence on current main | App evidence on current main | P0 disposition |
|---|---|---|---|
| Identity/authentication, session and SSO | Laravel auth/Sanctum, canonical User/provider and tenant/security infrastructure; route contract in `routes/api.php` | Auth feature, shared authenticated bootstrap and host entries | PRESENT foundation; full cross-host/security acceptance remains separately gated |
| Tenant membership and authorization | Tenant context, membership middleware, AuthorizationService, policies and application/permission route middleware | Permission-aware navigation/route guards and app-specific route scopes | PRESENT/PARTIAL; do not equate UI hiding with backend enforcement |
| Workspace/dashboard/launcher | Dashboard/registry and authorization APIs; UDME candidates remain PR-only where not merged | Workspace, dashboard, executive overview, launcher | PARTIAL; PR-only candidates do not count as current-main implementation |
| Shareholders/register/holdings/certificates | Canonical Shareholder domain, share classes, holdings/ledger entries, certificates and import review | Shareholders, portal holdings/certificates and related routes | PARTIAL; statutory register, transfers, certificate lifecycle and portal breadth have documented gaps |
| Wallet | Canonical Wallet domain and services | Wallet feature and shareholder wallet statement page | PRESENT/PARTIAL; posting, reconciliation and historical settlement gates remain separate |
| Loans | Canonical Loan domain and services | Loans, loan detail/schedule/statements, portal loans | PRESENT/PARTIAL; concurrent MySQL repayment/idempotency evidence remains required |
| Governance/elections | Canonical Governance domain; meeting, attendance, election, candidate and voter-register work | Governance, meetings, attendance, proxies, bodies, people and portal candidacy routes | PARTIAL; API/App parity and statutory/legal authority acceptance remain required |
| People/workforce | Canonical People domain | People directory/profile and related workforce UI | PRESENT/PARTIAL; employee lifecycle and identity linkage need explicit contract verification |
| Organization/committees | Canonical Organization domain | Organization and governance organization surfaces | PARTIAL; appointment/delegation/authority rules must not be inferred |
| Finance/accounting | Canonical Finance domain; chart/journal/period/reporting/consolidation services and migrations | Finance entry and finance feature | PARTIAL; complete double-entry, reconciliation, reporting and release acceptance remain gated |
| Documents/file management | Documents and FileManagement domains | Files feature and file browser | PRESENT/PARTIAL; versioning, privacy, retention and end-to-end access need verification |
| Public corporate content/site | PublicContent domain and publication controls | Separate public entry, public-site and public-content features | PRESENT/PARTIAL; public/authenticated trust boundary must remain isolated |
| Communications/notifications | Task and supporting notification/communication APIs where present | Communications and notifications features | PARTIAL; exact delivery, tenant, retention and authorization contracts need acceptance |
| Calendar/appointments/tasks | Task domain and relevant API contracts | Calendar, appointments and tasks features | PRESENT/PARTIAL; Ethiopian-calendar behavior and cross-domain workflow semantics need acceptance |
| ARNA AI / IROKA integration | AI-related candidates and governed API work are separate from the baseline domain inventory | No basis here to infer unrestricted AI access or production activation | GATED; only separately approved, permission-filtered, auditable interfaces may be used |

### 5.1 Five-host destination architecture

The frozen five-host responsibility map is:
1. `app.maalearna.com.et` — Workspace, employee dashboard, launcher and operational work.
2. `admin.maalearna.com.et` — privileged administration and platform configuration.
3. `finance.maalearna.com.et` — finance-specific landing and authorized financial workflows.
4. `portal.maalearna.com.et` — shareholder self-service and shareholder-specific landing.
5. `www.maalearna.com.et` — public corporate information, without authenticated employee shell/session privilege.

The App repository currently has five independent Vite entry points/build outputs. Public remains a separate information architecture; it must not inherit authenticated shell/session state. Authenticated hosts share the shell and one API identity/authorization authority.

Authoritative design/integration sources:
- [Unified Enterprise Platform A1](https://github.com/akefadaka-git/arna-app/blob/749bb1dae400635160b8dd0811f1e3a998ed6da7/docs/ARNA_UNIFIED_ENTERPRISE_PLATFORM_A1_v1.0.md)
- [Unified Five-Host Integration A2](https://github.com/akefadaka-git/arna-app/blob/749bb1dae400635160b8dd0811f1e3a998ed6da7/docs/ARNA_UNIFIED_FIVE_HOST_INTEGRATION_A2.md)
- [Localization A1 route inventory](https://github.com/akefadaka-git/arna-app/blob/749bb1dae400635160b8dd0811f1e3a998ed6da7/docs/ARNA_PLATFORM_LOCALIZATION_A1_INVENTORY.md)

## 6. Cross-repository contract and dependency rules

1. API is authoritative for identity, tenant scope, application eligibility, permissions, policy enforcement and audit.
2. App route guards, launcher visibility and hidden UI are presentation controls, never a substitute for API authorization.
3. Workspace, Admin, Finance and Portal are authenticated SSO hosts; Public is not a trusted stateful SPA host.
4. The five frontend outputs remain independently addressable/deployable; one shared package and shell do not collapse their trust boundaries.
5. Shareholder holdings/ownership evidence is the source for dependent governance electorate and shareholder-facing financial calculations. No inferred shareholder number, holding, vote weight or dividend entitlement is permitted.
6. Wallet is not a replacement for the accounting ledger. Financial postings must preserve traceability and approved accounting invariants.
7. Calendar, communications, files and tasks are shared capabilities only where their domain ownership, access and data contracts are explicit.
8. ARNA AI/IROKA interfaces cannot bypass identity, tenant isolation, authorization, provenance, audit or human-approval boundaries.
9. Existing route, migration and provider ownership must be verified before any new domain/provider is introduced. Directory absence alone does not prove a capability is missing.

## 7. Prioritized release scope baseline

This is a planning order, not a claim of implementation completion.

| Priority | Scope | Entry dependencies | Acceptance evidence required before release |
|---|---|---|---|
| R0 | Identity, tenant isolation, authorization, session/SSO, audit and clean-install baseline | Current canonical API/App main; security and migration contracts | Exact-SHA auth, negative tenant isolation, authorization, abuse controls, audit and clean-install evidence |
| R1 | Workspace shell, application registry/launcher and People foundation | R0; frozen five-host and shared-shell contracts | API/App contract pair, role/permission truth table, accessible responsive shell, exact-SHA integration tests |
| R1 | Shareholder register/holdings/certificates and portal read workflows | R0; shareholder source and legal evidence | Reconciled register/ledger, privacy/tenant controls, API/App exact-SHA tests |
| R1 | Core Finance/Wallet/Loan integrity slices | R0; approved financial policies and source records | Double-entry/ledger invariants, concurrency/idempotency, MySQL clean-install and regression evidence |
| R2 | Governance, Organization, meetings/elections and approval lifecycles | R0; authoritative shareholder snapshot; legal/bylaw decisions | Authority matrix, source snapshots, immutable/auditable state transitions and App/API acceptance |
| R2 | Documents, Communications, Calendar, Tasks and operational workflows | R0; domain owner/access/retention decisions | End-to-end authorization, version/retention, delivery/retry, calendar and cross-domain integration tests |
| R2 | Public corporate site/content governance and Admin Console expansion | R0; approved publication/administration authority | Public isolation, publish-only reads, privileged action controls and host-specific build tests |
| R3 | Reporting, analytics and governed AI integrations | Stable source domains, permissions, provenance and audit | Metric lineage, tenant filtering, provenance, action approval and capability-specific tests |

No financial, statutory, election, tax, dividend, voting, delegation or legal policy is created by this priority table. Where approved policy is absent, the related workflow remains blocked or read-only.

## 8. Existing repository risks carried into the scope freeze

- API current main contains 11 domain roots; App current main has a wider set of feature surfaces. A directory or screen does not establish a complete vertical workflow.
- API/App candidates for UDME W0, identity/RBAC, shareholder, Finance, governance and public content remain independently governed PRs. Their PR presence is not merged capability.
- The API roadmap states P0–P2 establish verified scope, platform foundation, identity, security and governance. This P0 package does not close those later gates.
- The API P0–P7 gate register dated 2026-10-29 is historical. Its older baseline SHAs and run results must not be copied as current acceptance. Re-evaluate its technical gates against current exact SHAs.
- Existing current-main/PR CI evidence is tracked in the daily report; the A4.1 MySQL `loan-3` timeout and API PR #438 exact-SHA PHPUnit failure remain separate current blockers from the P0 documentation scope.
- API PR #438 is materially behind current main and cannot be used as the baseline for this freeze.
- No migration, seeder, shareholder import, dividend posting, Wallet transaction, financial backfill, production database inspection or deployment is included.

## 9. P0 work-package acceptance matrix

| P0 deliverable | Evidence produced | Status |
|---|---|---|
| Exact destination repository baseline | Exact API/App main SHAs and recursive-tree counts in §2 | VERIFIED |
| API and App architecture inventory | Current domain roots, feature roots, entry roots and manifests in §2 | VERIFIED |
| Product identity and target host scope | A1/A2 platform documents and current package/Vite configuration | VERIFIED |
| MASES historical provenance reconstruction | Legacy MASES references in current source and identity-migration record; original corpus absent | PARTIAL |
| Capability inventory | API domain/App feature crosswalk in §5 | VERIFIED as destination-source inventory; end-to-end completeness is not claimed |
| Cross-repository dependency/authority rules | §6 and linked A2 contracts | VERIFIED as documented contract |
| Prioritized scope and acceptance evidence | §7 | VERIFIED as proposed release-scope baseline |
| Risk, assumption and unresolved decision register | §§4, 8 and 11 | VERIFIED |
| A1 review and A2 read-only reconciliation | Prior audits exist; this package updates the consolidated evidence baseline, but Owner acceptance is still required | PENDING OWNER ACCEPTANCE |
| Legacy MASES business/data equivalence | Original MASES backend/schema/spec corpus unavailable in the inspected canonical repositories | BLOCKED / UNKNOWN |
| P0 exit gate | Roadmap requires reviewed A1 plus A2 reconciliation | NOT CLEARED |

No aggregate percentage is reported: the roadmap does not provide a complete numeric acceptance denominator for P0, and two critical scope items remain unresolved.

## 10. Scope freeze decisions

The following destination scope is frozen for subsequent planning:

- Product identity and five-host responsibility map in §3 and §5.1.
- One canonical API and identity/authorization authority.
- One shared authenticated App Shell/design system across Workspace, Admin, Finance and Portal; distinct public information architecture.
- Existing domain ownership and source-of-truth boundaries in §5 and §6.
- Amharic-first/Ethiopian-calendar-first behavior with Gregorian support.
- Reuse-before-replacement; no duplicate models, migrations, permission catalogues or business rules.
- Vertical-slice delivery with API, persistence, authorization, audit, UI and exact-SHA tests for each release capability.
- Security, tenant isolation and data-integrity gates precede exposing consequential workflows.
- P0 scope freeze does not authorize implementation in P1, schema changes, migration execution, seeding, backfills, financial postings, PR merges or deployment.

Any new capability, policy, legal rule, data transformation or change to these boundaries requires an explicit Owner decision and a traceable change to the requirements register.

## 11. Unresolved items preventing P0 acceptance

1. **Legacy MASES source package:** no standalone MASES backend repository/source export or original specification corpus was accessible in the inspected canonical repositories. The historical UI references provide partial provenance only.
2. **Legacy data/schema mapping:** no authoritative MASES database schema, migration history, data dictionary, sample export or field-level mapping was available. No legacy-to-ARNA data migration plan can be approved from assumptions.
3. **Business-rule equivalence:** historical UI labels/components do not prove legacy calculation, eligibility, approval, accounting, voting or legal rules. These require original authoritative specifications or Owner-approved current policy.
4. **P0 technical gate refresh:** the 2026-10-29 Phase 0 gate register records failures on much older SHAs. Its security, clean-install, login abuse, audit and exact-head gates need a dedicated current-main acceptance refresh; the present P0 reconstruction is not a substitute.
5. **Owner acceptance:** this document is a candidate scope baseline. The roadmap's P0 exit gate requires A1 review and A2 read-only reconciliation; explicit acceptance of this package and disposition of the source gaps must be recorded before P1 begins.

## 12. P0 exit decision

**P0: NOT ACCEPTED / NOT CLEARED.**

The destination repository reconstruction and bounded scope freeze are documented. P0 cannot be declared fully accepted while legacy MASES source/data equivalence and the refreshed technical baseline gates remain unresolved. This is an evidence boundary, not a request to recreate MASES or to block known ARNA engineering indefinitely.

**P1: NOT STARTED.** No P1 source implementation, schema work, migrations or CI workflow changes are included in this candidate.

### Required acceptance record

P0 can be accepted when the Owner records one of these explicit dispositions for each unresolved item in §11:
- provide/identify authoritative legacy source evidence and complete the applicable mapping; or
- explicitly declare the corresponding legacy equivalence/data mapping out of scope for ARNA's next release, with the affected capabilities marked as new/unknown rather than parity-verified;
- accept the current P0 technical gate baseline as a separate remediation programme or require its exact-main refresh before P1;
- approve this destination scope baseline and its change-control rules.

No missing business or legal rule is inferred by this document.

## 13. Immediate next step

Obtain the Owner's explicit P0 acceptance/disposition for §11 and §12. Until then, preserve the P0 candidate unchanged and do not begin P1.
