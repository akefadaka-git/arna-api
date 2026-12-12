# ARNA Dashboard A2 — Current-Main Source Inventory and D01–D30 Crosswalk

**Record:** ARNA-DASH-A2-XW-001  
**Revision:** 1.0.0  
**Assessment date:** 2026-12-02  
**Disposition:** SOURCE INVENTORY COMPLETE; A2 OWNER DISPOSITION PENDING  
**Mode:** Read-only source reconciliation. No runtime or database changes.

## 1. Exact source baselines and complete recursive inventories

| Repository | Exact main commit | Root Git tree SHA | Recursive entries | Blob files | GitHub `truncated` |
|---|---|---|---:|---:|---|
| `akefadaka-git/arna-api` | `25aeec0733751de6f44b831661b77dfc0b5aca7e` | `fe5ed478b46296ff01d743530d237d18930c67ab` | 1,451 | 1,158 | `false` |
| `akefadaka-git/arna-app` | `d198bfbe90bc79f1a7d5d00142274782fcc6bf6b` | `5c47e6d96670974c81a140a7ea6e60efcf13bcfb` | 683 | 522 | `false` |

The complete path/mode/type/object-SHA manifest for every recursive entry in both repositories is committed at:

- `docs/dashboard/ARNA-DASHBOARD-A2-RECURSIVE-TREE-MANIFEST-001.json`
- Manifest blob SHA: `28027c75e59aaa287a770fa4a53a10bd171d5aa5`
- Manifest includes all tree and blob entries, not just dashboard-related files.
- It records the two exact commit SHAs, root tree SHAs, recursive entry counts and non-truncated responses.

The immutable GitHub API tree endpoints are:
- API: `https://api.github.com/repos/akefadaka-git/arna-api/git/trees/fe5ed478b46296ff01d743530d237d18930c67ab?recursive=1`
- App: `https://api.github.com/repos/akefadaka-git/arna-app/git/trees/5c47e6d96670974c81a140a7ea6e60efcf13bcfb?recursive=1`

### 1.1 Inventory totals

| Source class | API count | App count / note |
|---|---:|---|
| All files | 1,158 | 522 |
| API Eloquent model files | 108 | App model layer is not an authoritative API data owner |
| API migration files | 119 | App has no database migration ownership |
| API route files | 6 (central `routes/api.php` plus five domain route files) | — |
| Registered domain service providers | 5 | — |
| App router source files | — | 6 (`index.ts`, `guards.ts`, and four route modules) |
| Named API `Domains` folders | 11 | App is feature/route organized, not a mirror of all 30 business domains |

The 119 API migration files comprise the 55 root `database/migrations` files, 59 domain migrations across Finance, Governance, Loan, Shareholder and Wallet, and five Core Calendar/policy migration files. The complete manifest is the authoritative enumeration and SHA index.

### 1.2 API route/provider registration

API registration evidence:
- `bootstrap/providers.php` — blob `fbcc14fbcef9813fa0b1e97284f63c9a3d3a6ef7`
- `routes/api.php` — blob `08bd4b12f43ae1569f1f64e8b78b31f2bf86ea20`

The five domain providers registered in `bootstrap/providers.php` are Finance, Governance, Loan, Shareholder and Wallet. Each loads its domain route file and migrations under its configured route prefix and middleware. The six API route files are:

1. `routes/api.php`
2. `arna_core/src/Domains/Finance/Routes/api.php`
3. `arna_core/src/Domains/Governance/Routes/api.php`
4. `arna_core/src/Domains/Loan/Routes/api.php`
5. `arna_core/src/Domains/Shareholder/Routes/api.php`
6. `arna_core/src/Domains/Wallet/Routes/api.php`

The other source-backed API capabilities (Organization, People, Task, Files, Notifications, Announcements, Calendar, Admin Audit/Security and Executive Overview) are registered through central routes and/or Core services, not through additional domain route providers.

### 1.3 App router/composition inventory

All six App router files are pinned in the JSON manifest. The main route sources are:
- `src/router/index.ts` — blob `3a0ac39b5e01e484f9ee53576d4a7d73b90f32fb`
- `src/router/guards.ts` — blob `b82b69a0cb3c267737c8c7fa9a065ce711ac97e9`
- `src/router/routes-workspace.ts` — blob `a0f67505102b8a8180e4a39a412f898d674249a0`
- `src/router/routes-portal.ts` — blob `b094469f5bb4577a8194fefb0b91b9a5b77b92c5`
- `src/router/routes-admin.ts` — blob `473ac39c43ba4354d1b3a3a2fb3e17e6e5d7ebf3`
- `src/router/routes-base.ts` — blob `10d19cef224f913c53f875a38d238f7e7385273b`

The App Dashboard component is `src/features/dashboard/DashboardView.vue`, blob `dc5238b4ff13978252a899fab93aded55a6308aa`. It is a six-tile feature launcher (Loans, Loan Products, Shareholders, Share Classes, Wallets and Files), not a 30-domain dashboard or an enterprise composition engine. Executive Overview is a separate route/view.

## 2. Frozen domain catalogue authority and source conflict

The 30-domain names and boundaries used in this matrix are from the Owner-approved reconstructed successor `ARNA-ESPPM-A1-SPEC-002 v1.2.0`:
- Commit: `631b7a0eb7f027c17751b7af39bbc826fd70124e`
- File blob: `e9cd1f4a087a3d7f285ccda7786149d64db6a4bc`
- Archive PR: [#212](https://github.com/akefadaka-git/arna-api/pull/212), open/draft/unmerged in the inspected record.
- The document explicitly qualifies v1.2.0 as a reconstructed successor, not a verbatim restoration of missing historical catalogue wording.

The earlier A2 closure report and A3.1 KPI register also use D08 = Organization:
- A2 closure report PR #219, blob `67a7b5272cee27aeb30461bcc2d43e4cd58cf387`, says D08 Organization & Structure is SUPPORTED.
- A3.1 KPI register PR #220, blob `f3a8237d6c014aa4cc75506626ef1cf4d2f061f8`, uses D08 Organization & Structure.

**Conflicting current-main records:** the current API main contains:
- `docs/calendar/ARNA_CALENDAR_A1_FREEZE_RECORD.md`, blob `8129fb2db18d44836c148777b41cc509109be59e`, which states D08 = Task & Work Management.
- `docs/calendar/ARNA_TASK_APPOINTMENT_A3_VERIFIED_CLOSURE.md`, blob `f23fc3dfb51c421bdd82ebdc9df9b0fc12eff711`, which also states D08 = Task & Work Management and records a verified Task/Apt-01 implementation.
- `routes/api.php` labels the Task route group D08; the migration is named `2026_11_25_000001_create_d08_task_management_tables.php`.

This is not safely resolvable by source-folder naming. Under the frozen v1.2.0 catalogue D08 is Organization; under the current-main Calendar freeze/closure records D08 is Task. Both Organization and Task code exist. The matrix therefore records both technical surfaces but does not silently reassign either one. This is the sole outstanding Owner disposition preventing A2 governance closure.

## 3. D01–D30 route/model/table/migration/permission matrix

**Status vocabulary:** SUPPORTED = a domain-owned contract and material current-main source foundation are evidenced; PARTIAL = relevant source exists but material domain scope/authorization/acceptance remains incomplete; UNVERIFIED = source evidence is insufficient to establish a domain implementation; MISSING = no dedicated domain source/contract was located in the complete recursive inventory. A domain can have a technical feature without that feature proving the complete domain.

| ID / frozen domain | Current-main API route/provider evidence | Models → tables and migration evidence | Effective permission / grant evidence | Current disposition |
|---|---|---|---|---|
| D01 Corporate Strategy & Enterprise Planning | No D01-owned API route or provider in the complete route/provider inventory. | No strategy/planning Eloquent model, strategy table or D01 migration found. | No D01 strategy permission catalogue or default grant found. | UNVERIFIED. A1 strategy specification is not a runtime provider. |
| D02 Enterprise Performance Management | `GET /api/dashboard/v1/overview` is Executive Overview, not an enterprise objectives/KPI system. | No KPI dictionary, target-version, scorecard, performance-period or corrective-action model/table/migration found. | `dashboard.executive.view` is an audience-entry permission, not a D02 KPI permission. No D02-specific permission family found. | PARTIAL adjacency only. No KPI is approved by the A2 source inventory. |
| D03 Corporate Governance & Board Management | Registered `GovernanceServiceProvider` loads `/api/governance`; route source blob `59a0b2f9bb924e76527e39551fc4dc362032b02f`; provider blob `9cfa24551fb9b45345bb6b0760315c3597d9bd83`. | 26 Eloquent models: `GovernanceActingAssignment`→`governance_acting_assignments`; `GovernanceAppointment`→`governance_appointments`; `GovernanceAuthorityGrant`→`governance_authority_grants`; `GovernanceBody`→`governance_bodies`; `GovernanceElection`→`governance_elections`; `GovernanceElectionAuthorityEvidence`→`governance_election_authority_evidence`; `GovernanceElectionCandidate`→`governance_election_candidates`; `GovernanceElectionCandidateDecision`→`governance_election_candidate_decisions`; `GovernanceElectionCandidateEvent`→`governance_election_candidate_events`; `GovernanceElectionCandidateEvidence`→`governance_election_candidate_evidence`; `GovernanceElectionCommitteeMember`→`governance_election_committee_members`; `GovernanceElectionLifecycleTransition`→`governance_election_lifecycle_transitions`; `GovernanceElectionNominationEvent`→`governance_election_nomination_events`; `GovernanceElectionNominationSubmission`→`governance_election_nomination_submissions`; `GovernanceElectionNominationWindow`→`governance_election_nomination_windows`; `GovernanceElectionSourceSnapshot`→`governance_election_source_snapshots`; `GovernanceElectionSourceSnapshotEntry`→`governance_election_source_snapshot_entries`; `GovernanceElectionSourceSnapshotHolder`→`governance_election_source_snapshot_holders`; `GovernanceElectionSourceSnapshotHolding`→`governance_election_source_snapshot_holdings`; `GovernanceElectionSourceSnapshotReconciliation`→`governance_election_source_snapshot_reconciliations`; `GovernanceMeeting`→`governance_meetings`; `GovernanceMembership`→`governance_memberships`; `GovernancePosition`→`governance_positions`; `GovernanceSeat`→`governance_seats`; `GovernanceSeatOccupancy`→`governance_seat_occupancies`; `GovernanceTerm`→`governance_terms`. The 22 Governance migrations are all pinned in the manifest. Additional migration-owned tables without a matching Eloquent model in the current tree include meeting attendance/proxies/penalties/settlements/activity, attendance corrections, penalty disputes, election committee admins/conflicts/security events, candidate declaration events, proxy authorization/documents/events and election entitlement claims/events. | Governance permission catalogue and `GovernanceRolesSeeder` provide role-specific body, meeting and election permissions. Body/position/term/appointment/membership actions also use object policies and active Governance authority evidence. Proxy and election-committee permission definitions are separately seeded but excluded from wildcard grants and are not default role grants. Electronic voting and ARNA integration feature flags remain disabled; election nomination/entitlement evidence is not proof of electronic ballot/vote execution. | PARTIAL. Strong Governance/Board/election foundation; full legal/decision/resolution and authority acceptance remains incomplete. |
| D04 Enterprise Risk Management | No D04 route/provider. | No risk-register, risk-assessment, risk-treatment or control-risk model/table/migration found. | No D04 permission family or default grant found. | UNVERIFIED. |
| D05 Compliance & Internal Control Management | No dedicated Compliance/Internal Control route/provider. Shared Admin audit/security routes are not a compliance-management API. | No compliance-obligation/control-catalogue/test/attestation/finding/remediation model or migration found. `audit_logs` and `security_events` are shared platform evidence, not D05-owned control records. | `audit.view` and `security-event.*` protect platform audit/security functions; they do not establish D05 compliance permissions. | UNVERIFIED. |
| D06 Legal & Regulatory Affairs | No dedicated Legal/Regulatory API route/provider. | No legal-matter, contract-review, regulatory-obligation, claims/dispute or legal-opinion model/table/migration found. Finance `LegalEntity` is D11 entity master data, not D06. | No D06 legal permission family found. | PARTIAL evidence-only adjacency; no Legal domain service. |
| D07 Project, Programme & Portfolio Management | No project/programme/portfolio route/provider found. The Task API is separately labelled D08 by current-main Calendar records and is held in the ownership-conflict register below. | No Project, Programme, Portfolio, business-case, milestone or benefits model/table/migration found. | No D07-specific permission family found. | UNVERIFIED. Do not claim the Task subsystem completes D07. |
| D08 Organization & Structure Management | Central `/api/organization/units` and assignment routes use `OrganizationController`; no separate Organization service provider or App Organization workspace route. | `OrganizationUnit`→`organization_units`; `OrganizationAssignment`→`organization_assignments`; `OrganizationAuditEvent`→`organization_audit_events`. Migration `database/migrations/2026_10_28_000002_create_organization_units_table.php` creates all three tables. | `OrganizationUnitPolicy` checks `organization.unit.view/manage`; `OrganizationAssignmentPolicy` checks `organization.assignment.view/manage`. These four slugs are absent from `PermissionCatalogue::ROWS`; no Organization permission seeder or role grants exist in the complete tree. Tests create permission rows directly, which is not fresh-install seed evidence. Tenant ID checks are fail-closed. | SUPPORTED structural contract/foundation per A2 PR #219, but effective authorization seeding is a concrete implementation gap. |
| D09 People & Human Capital Management | Central `/api/people/*` routes use `PersonController`; no separate People route provider. | `EmployeeRecord`→`employees`; `Person`→`people`; `PersonDocumentLink`→`person_document_links`; `PersonTenantAccess`→`person_tenant_accesses`. Root migrations: `2026_10_22_000001_create_employees_table.php`, `2026_10_27_000001_create_people_table.php`, `2026_10_27_000002_add_person_id_to_people_domains.php`, `2026_10_27_000003_create_person_tenant_accesses_table.php`, `2026_10_28_000001_create_person_document_links_table.php`. | Profile reads use active tenant membership and `PersonTenantAccess` visibility; `people.manage` gates management operations; global `people.account-link.manage` and `people.tenant-access.manage` gate cross-account/tenant administration. Executive Workforce provider separately requires `people.workforce.view`; that slug is in the catalogue but is excluded from wildcard grants and has no default role grant. | PARTIAL. Canonical person/employee foundation exists; full workforce lifecycle incomplete; Workforce widget remains disabled absent explicit grant. |
| D10 Shareholder & Ownership Management | Registered `ShareholderServiceProvider` loads `/api/shareholders`; route blob `b1d5a2d3fb97fd6ec0084c87dadc504730772b57`; provider blob `8786ab8802528de2ee551ad90f7f080938010068`. | `Shareholder`→`shareholders`; `ShareClass`→`share_classes`; `ShareHolding`→`share_holdings`; `ShareHoldingEntry`→`share_holding_entries`; `ShareCertificate`→`share_certificates`; `ShareholderImportSubmission`→`shareholder_import_submissions`; `ShareholderImportDecision`→`shareholder_import_decisions`. Canonical Shareholder migrations create the five register tables; root migrations add shareholder number sequences/reservations/legacy aliases, Person linkage, and import review tables. | Shareholder permission seeder/role seeder provide broad and own-record access: `shareholder.view`, `shareholder.view_own`, `shareholder.create/update`, `share_class.view/manage`, `share_holding.view/view_own/create/update`, `certificate.view/view_own/issue/cancel`. Import permissions exist in the catalogue, but no import-review endpoint was found in the Shareholder route file. | PARTIAL. Share register foundation exists; dividend, General Assembly, proxy, voting, resolution history and consolidated portfolio are not provided by the Shareholder API. Governance owns election/proxy authority; Finance owns dividend payable accounting. |
| D11 Finance & Accounting Management | Registered `FinanceServiceProvider` loads `/api/finance`; route blob `af8d2cdfc2f4a170ca4390d084dc420e485d30f7`; provider blob `6f51e62fbb54673e5165397ecef0a557828c0d97`. Executive Overview reads a tenant/entity-scoped Trial Balance provider. | 20 models/tables: `AccountingPeriod`→`accounting_periods`; `FinanceAiProposal`→`finance_ai_proposals`; `FinanceAuditEntry`→`finance_audit_entries`; `FinanceConsolidationAccountMapping`→`finance_consolidation_account_mappings`; `FinanceDimension`→`finance_dimensions`; `FinanceDimensionValue`→`finance_dimension_values`; `FinanceDocumentLink`→`finance_document_links`; `FinanceEntityProfile`→`finance_entity_profiles`; `FinanceExchangeRate`→`finance_exchange_rates`; `FinanceInboxEvent`→`finance_inbox_events`; `FinanceOutboxMessage`→`finance_outbox_messages`; `GovernanceSettlementAccountMapping`→`governance_settlement_account_mappings`; `JournalEntry`→`journal_entries`; `JournalLine`→`journal_lines`; `JournalLineDimension`→`journal_line_dimensions`; `JournalOpeningBalanceProvenance`→`journal_opening_balance_provenance`; `JournalSourceEntityMapping`→`journal_source_entity_mappings`; `LedgerAccount`→`ledger_accounts`; `LegalEntity`→`legal_entities`; `ShareholderDividendPayable`→`shareholder_dividend_payables`. The 16 Finance migrations are all pinned in the manifest, including the canonical ledger foundation, FX/consolidation mappings, governance settlement tables, outbox/AI/inbox, document links, accounting dimensions, opening-balance provenance and FIN-01 entity profiles. | Finance catalogue includes `finance.entity.view/manage`, `finance.account.view/manage`, `finance.period.view/manage`, `finance.journal.view/create/cancel/post/reverse`, `finance.report.view`, `finance.document.view`, `finance.dimension.view/manage`, `finance.governance_settlement.*`, `finance.ai.*`, `finance.subledger.*` and `finance.integration.view`. Trial Balance separately checks `finance.report.view`, `finance.entity.view`, tenant context and Finance entity policy. Finance manager and tenant/platform administrators receive relevant seeded permissions; CEO/President have Executive Overview entry but do not receive Finance report/entity permissions by default. | PARTIAL. Strong GL/ledger foundation and Trial Balance provider; complete financial statements, approved accounting policy and cross-domain source adapters/consolidation acceptance remain incomplete. |
| D12 Treasury & Cash Management | No Treasury route/provider. Finance phase-01 integration registry lists `treasury` as a candidate source domain only; this is not an active Treasury adapter. | No Treasury-owned bank account, mandate, signatory, liquidity, forecast, bank reconciliation or cash-position model/table/migration found. Finance governance settlement mappings are not a Treasury domain. | No Treasury permission family/default grants found. | MISSING. |
| D13 Loan & Credit Management | Registered `LoanServiceProvider` loads configured loans route prefix; route blob `09f75ec7e83521a5de83dc98ec73df0fe5eca973`; provider blob `d58856db9a92c426d3515046f0fd4beb2d8fdad3`. | 9 models/tables: `Loan`→`loans`; `LoanCollateral`→`loan_collaterals`; `LoanInstallment`→`loan_installments`; `LoanInterestAccrual`→`loan_interest_accruals`; `LoanPenaltyAccrual`→`loan_penalty_accruals`; `LoanProduct`→`loan_products`; `LoanRestructuring`→`loan_restructurings`; `LoanStatusHistory`→`loan_status_histories`; `LoanWriteOff`→`loan_write_offs`. Nine domain migrations create the loan product/core/lifecycle tables; root migration adds repayment idempotency. | Loan permission seeder and role seeder define broad and own-record access: `loan.view/view_own`, `loan.apply`, `loan.approve/reject`, `loan.disburse`, `loan.repay`, `loan.restructure`, `loan.writeoff`, `loan.schedule.view`, `loan.statement.view/view_own`, `loan.collateral.view/manage/release`. `LoanProductPolicy` uses `loan.view`. App route `/loan-products` also uses `loan.view`, but the Dashboard tile asks for `loan_product.view`, which is not in the permission catalogue. | PARTIAL. Loan subledger and lifecycle foundation exist; credit policy, underwriting authority, collections, impairment/provisioning and D11 posting acceptance remain incomplete. Dashboard tile permission mismatch must be corrected in A3. |
| D14 Wallet & Digital Financial Services | Registered `WalletServiceProvider` loads configured wallet route prefix; route blob `80fd02ba1c54c154fa6b7d00e747ce400d244ba9`; provider blob `7074460b718e95e301a1c5ffbbc5f2fe19d762fc`. | 6 models/tables: `Obligation`→`obligations`; `Payment`→`payments`; `PaymentAllocation`→`payment_allocations`; `PaymentAllocationReversal`→`payment_allocation_reversals`; `Wallet`→`wallets`; `WalletEntry`→`wallet_entries`. Six domain migrations create these tables; root migration also creates `wallet_account_identifiers` without a matching Eloquent model. | Wallet permissions include `wallet.view/view_own`, `wallet.statement.view/view_own`, `wallet.open`, `wallet.adjust`, `wallet.obligation.create`, `wallet.payment.record`, `wallet.allocation.create/reverse`. WalletPolicy and resource ownership enforce own-vs-broad access. | PARTIAL. Wallet/payment ledger exists; external bank/mobile-money rails, custody, settlement, reconciliation and Treasury boundary are not established. |
| D15 Procurement & Supplier Management | No Procurement route/provider. | No supplier, requisition, sourcing, tender, evaluation, purchase-order or procurement-contract model/table/migration found. | No Procurement permission family found. | MISSING. |
| D16 Inventory & Supply Chain Management | No Inventory route/provider. | No stock item, warehouse, receipt, issue, transfer, reservation, count or valuation model/table/migration found. | No Inventory permission family found. | MISSING. |
| D17 Sales, Marketing & Customer Relationship Management | No Sales/CRM route/provider. | No customer, lead, opportunity, campaign, quotation, order or CRM model/table/migration found. | No Sales/CRM permission family found. | MISSING. |
| D18 Operations & Service Delivery Management | No dedicated operations/service-delivery route/provider. Task API ownership is separately disputed and does not establish D18. | No service request/order, fulfilment, SLA, work allocation, operational incident or service completion model/table/migration found. | No D18 permission family found. | UNVERIFIED. |
| D19 Enterprise Asset & Facilities Management | No Asset/Facilities route/provider. | No operational asset, facilities, custody, maintenance, inspection or disposal model/table/migration found. Loan collateral and Finance ledger accounts are not the D19 asset register. | No D19 permission family found. | MISSING. |
| D20 Documents & Records Management | No Documents service provider or formal `/api/documents` route file found. Central `/api/files` is binary file management, not formal record authority. | 4 models/tables: `Document`→`documents`; `DocumentLifecycleEvent`→`document_lifecycle_events`; `DocumentWorkflowAggregate`→`document_workflow_aggregates`; `DocumentWorkflowEvent`→`document_workflow_events`. Root migrations create document type catalogue, numbering, entity/department code assignments, counters, workflow aggregate/events, file versions, signing keys/revocations, signature evidence and evidence-capture intents/events; some migrations extend shared `files` and `organization_units` tables. | `DocumentsPermissionCatalogue` is included in the canonical permission catalogue; `DocumentsRolePermissionGrants` gives role-specific document workflow rights. No HTTP API route/provider was found to exercise these permissions directly. | PARTIAL. Formal record data/services and permissions exist, but user-facing API/provider registration and full retention/legal-hold/archival controls are incomplete. |
| D21 Communication & Stakeholder Engagement | Central `/api/notifications/*` and `/api/announcements/*` routes use Notification and CommunicationAnnouncement controllers; no separate Communication provider. | `PlatformNotification`→`platform_notifications`. Announcement tables `communication_announcements` and `communication_announcement_recipients` are created by `2026_11_01_000001_create_communication_announcements_tables.php`; no announcement Eloquent model is present, and controller queries the tables directly. PublicContent CMS is adjacent publication infrastructure, not a full stakeholder-engagement domain. | `announcement.view/manage/approve/publish` are tenant-scoped permissions. Notification reads are recipient/tenant scoped. Editorial CMS uses global `public-content.review`; that is not a substitute for stakeholder-engagement permissions. | PARTIAL. Announcements/notifications exist; correspondence, conversation, engagement, feedback, consent and communication accountability remain incomplete. |
| D22 Calendar, Events & Scheduling Management | Core CalendarController routes are registered centrally under `/api/calendar`; App has Calendar and appointment routes. | 5 models: `Calendar`→`calendar_calendars`; `CalendarEvent`→`calendar_events`; `CalendarAttendee`→`calendar_attendees`; `CalendarEventLink`→`calendar_event_links`; `CalendarAppointment`→`calendar_appointments`. Core migrations create `calendar_calendars`, `calendar_resources`, `calendar_events`, `calendar_attendees`, `calendar_event_links`, `calendar_reservations`, `calendar_audit_entries`, `calendar_recurrence_exceptions`, `calendar_reminder_outbox`; root migrations create appointments, reschedule proposals and appointment notification outbox. Several persistence tables have no dedicated Eloquent model. | Tenant-scoped `calendar.view/create/update/reserve`; route/controller policies and resource ownership remain authoritative. Task links do not transfer Task record ownership. Governance formal meeting/appointment records remain Governance-owned. | SUPPORTED Calendar foundation. A1/A3 records separately close Task/Apt-01 implementation scope; broader reminder, reschedule, AI and corporate scheduling acceptance remains partial. |
| D23 Enterprise Reporting & Business Intelligence | Executive Overview is the only verified cross-domain dashboard aggregation endpoint in this source inventory. It exposes Finance Trial Balance and People Active Workforce candidate providers. | No enterprise semantic dataset, KPI registry, certified analytical model or D23-owned migration found. Finance ledger and People employee tables remain source-domain records. | Entry requires `dashboard.executive.view`, restricted by active tenant role and role allowlist `ceo`, `president`, `finance_manager`. Finance widget independently checks `finance.report.view` and `finance.entity.view`; Workforce independently checks `people.workforce.view`. No default role grant exists for the Workforce permission. | PARTIAL. Executive Overview is not an enterprise BI semantic layer. A3.1 register identifies `finance.trial_balance` and `people.workforce.active` as candidate source keys only; approved KPI count remains zero. |
| D24 Information Technology & Digital Systems Management | Public health endpoint and Admin audit/security routes exist. Admin audit/security route requires `app.admin.access` plus `audit.view` or `security-event.view`; resolve action requires `security-event.resolve`. | Shared `AuditLog`→`audit_logs` and `SecurityEvent`→`security_events` models/tables and root audit/security migrations. No service catalogue, CMDB, application portfolio, incident/problem/change or IT asset model/migration found. | `app.admin.access`, `audit.view`, `security-event.view`, `security-event.resolve`; tenant scope and Admin parent access apply. Public health endpoint carries no tenant business-data authorization. | UNVERIFIED as D24 ITSM. These are shared platform operations/security controls, not a complete IT management domain. |
| D25 Investment & Capital Management | No D25 route/provider. | No investment appraisal, capital proposal, allocation, commitment or investment decision model/table/migration found. | No D25 permission family found. | MISSING. |
| D26 Business Development & Strategic Partnerships | No D26 route/provider. | No partnership pipeline, partner evaluation, relationship or collaboration agreement model/table/migration found. | No D26 permission family found. | MISSING. |
| D27 Corporate Development, Mergers & Acquisitions | No D27 route/provider. | No M&A transaction, due diligence, valuation, integration or divestiture model/table/migration found. | No D27 permission family found. | MISSING. |
| D28 Product, Service & Innovation Management | Public corporate-site content types are not product/service lifecycle routes. No D28 route/provider. | No product/service concept, requirements, roadmap, innovation pipeline or release-decision model/table/migration found. | No D28 permission family found. | MISSING. |
| D29 Grants, Funding & Financing Management | No D29 route/provider. Loan/Finance routes are adjacent, not grants/funding management. | No grant opportunity, application, agreement, restricted-fund condition, milestone or funder-reporting model/table/migration found. | No D29 permission family found. | MISSING. |
| D30 Enterprise Investment Asset Portfolio | No D30 route/provider. | No investment holding, valuation, portfolio performance, risk/return or exit/disposal model/table/migration found. Operational assets are D19, not D30. | No D30 permission family found. | MISSING. |

## 4. Task/Organization ownership exception (A2-EXC-001)

The current-main Task source is positively verified:
- Route group: `/api/tasks` in `routes/api.php`, under `auth:sanctum` and `tenant.membership`.
- Model: `Task` → `tasks`.
- Migrations: `database/migrations/2026_11_25_000001_create_d08_task_management_tables.php` creates `tasks` and `task_audit_entries`; `2026_11_25_000002_create_task_dependencies_table.php` creates `task_dependencies`.
- Permissions: `task.view`, `task.view_all`, `task.create`, `task.update`, `task.assign`; role grants are in the canonical role map.
- Current main labels this D08 in route comments and migration filename; current-main Calendar A1/A3 records also call it D08 Task & Work Management.

The current-main Organization source is independently verified:
- Routes: `/api/organization/units` and organization assignment endpoints in `routes/api.php`.
- Models/tables: OrganizationUnit/organization_units, OrganizationAssignment/organization_assignments, OrganizationAuditEvent/organization_audit_events.
- Migration: `database/migrations/2026_10_28_000002_create_organization_units_table.php`.
- Policies require `organization.unit.view/manage` and `organization.assignment.view/manage`; those permission slugs are absent from the complete current PermissionCatalogue and no Organization permission seeder or role grants exist.

### Recorded Owner disposition — 2026-11-25 (08:18 EAT)

The Owner explicitly selected **D08 = Task & Work Management** in the project chat. This later, explicit disposition controls the dashboard implementation crosswalk. The earlier global v1.2.0 catalogue and A2/A3.1 ECC records that label D08 as Organization & Structure remain preserved as historical evidence; they are not silently rewritten or treated as current ownership authority.

Implementation consequences:
- The /api/tasks source, Task models/tables and Task permissions belong to D08 — Task & Work Management.
- Calendar may link to and display authorized tasks, but Calendar remains a supporting view and does not own Task lifecycle records.
- Organization units, assignments and audit records remain a distinct, currently unassigned Organization & Structure capability. No Dxx owner is inferred in this reconciliation.
- Do not register Organization as a D08 provider or expose it in the new dashboard registry until its Dxx ownership, canonical permission vocabulary and grants are explicitly approved. Its current API remains fail-closed because the required Organization permission slugs are not seeded.

The D08 ownership conflict is therefore **RESOLVED BY OWNER DISPOSITION**. The Organization ownership/authorization gap remains an explicit disabled capability, not a reason to misclassify it as Task or silently assign it to another domain.

## 5. Effective permission and App composition findings

### 5.1 Canonical permission seeding and grant flow

Exact core sources:
- `database/seeders/Data/PermissionCatalogue.php` — blob `5b15c1511c62bbfd5a53367ee4ce5216719aabeb`
- `database/seeders/Data/RolePermissionGrants.php` — blob `1dc2dc6b4d3816fe44f9b73d4a38db52ba8e2e28`
- `database/seeders/PermissionSeeder.php` — blob `b93a8b89278df4da035bb62a2ff28d15208c96ef`
- `database/seeders/RolePermissionSeeder.php` — blob `5b3f062e97a107652a9dc856a4b35386a5946afe`

The canonical permission catalogue composes core permissions with Finance and Documents catalogues. Role grants include explicit role maps and scope-based tenant/global grants. Wildcard exclusions are intentional: `people.workforce.view`, Governance proxy permissions and election-committee permissions are not inherited by broad wildcard roles. Governance, Shareholder, Loan and Wallet domain role seeders add their own bounded grants. Direct user grants are possible in the RBAC schema but are not established by source seeding; no production database state was inspected.

### 5.2 Dashboard-specific effective access

| Surface/provider | Entry permission | Additional effective permission | Default grant finding |
|---|---|---|---|
| Executive Overview | `dashboard.executive.view` plus active tenant role and allowlist `ceo`, `president`, `finance_manager` | Provider-specific checks below | Entry is seeded only to the three intended roles and rechecked by API policy. |
| Finance Trial Balance widget | Executive entry | `finance.report.view`, `finance.entity.view`, Finance entity policy and tenant/entity scope | Among the three Executive Overview audience roles, Finance Manager has the Finance-specific grants by default; CEO/President do not. Tenant/platform administrators have separate scoped access but are not in the Executive Overview audience allowlist. |
| People Active Workforce widget | Executive entry | `people.workforce.view`, tenant scope and active People role/grant | No default role grant; wildcard-excluded. Widget must remain omitted unless an explicit approved grant is made. |
| Task workspace | `task.view` | `task.view_all`, `task.create`, `task.update`, `task.assign` as applicable | Seeded role grants exist, but Task domain ownership remains in A2-EXC-001. |
| Organization workspace/API | No App route | Policies require `organization.unit.view/manage`, `organization.assignment.view/manage` | Permission rows and default grants are absent; fail-closed. |
| Shareholder | `shareholder.view` or own-record permission | `share_class.view`, `share_holding.view/view_own`, `certificate.view/view_own` | Shareholder role seeder grants bounded broad/self-service permissions; object/tenant scope still applies. |
| Finance | `app.finance.access` for App entry | Specific `finance.*` permissions and entity policy | Role- and scope-specific; App access alone does not grant financial data access. |
| Loan Products | App route uses `loan.view`; Dashboard tile uses `loan_product.view` | Backend `LoanProductPolicy` uses `loan.view` | `loan_product.view` is not in the permission catalogue. Dashboard tile gating is inconsistent with route/API and will not appear for normal seeded roles. |
| Wallet | `wallet.view` or `wallet.view_own` | Statement own/broad permissions and WalletPolicy | Role seeder grants bounded own/broad access. |
| Governance proxy / election committee | `governance.proxy.*` / `governance.election.committee.*` | Active authority and object policy | Definitions exist but are excluded from wildcard grants and not default-granted; fail-closed. |
| Documents | `documents.*` | Workflow authority, review/sign/issue controls | Permission catalogue and role grants exist, but no formal Documents HTTP API route/provider exists. |
| Announcements | `announcement.view/manage/approve/publish` | Action-specific controller policy and approval separation | Tenant-scoped role grants; notifications remain recipient-scoped. |
| Calendar | `calendar.view/create/update/reserve` | Resource/tenant ownership and action-specific policy | Tenant-scoped role grants; Calendar links do not confer access to linked domain records. |
| Admin Audit/Security | `app.admin.access` | `audit.view` or `security-event.view`; resolve requires `security-event.resolve` | Admin parent and data permissions are independent; a CEO/President Admin entry grant does not imply audit/security visibility. |

### 5.3 App route contract findings

- `/dashboard` is a six-tile feature launcher, not a Global Dashboard.
- `/executive-overview` is separate and role/permission gated.
- Workspace includes Finance, Governance, People, Shareholder, Loan, Wallet, Calendar, Task, Files and Communications feature routes; it does not implement 30 domain dashboards.
- Admin root is an authenticated landing route; its audit/security and public-content child surfaces have their own permission gates.
- People route metadata does not replace backend `PersonPolicy`, active tenant membership and PersonTenantAccess checks.
- Governance proxy routes require proxy permissions that are not default-granted.
- Documents has no formal App Documents route/provider; Files is not the formal records system.
- The Loan Products tile uses the nonexistent `loan_product.view` slug while its route and backend use `loan.view`.

## 6. A3 registry/composition implementation plan (not started)

A3 should use this completed source inventory as its implementation boundary:

1. Create a versioned 30-domain registry with one row per frozen D01–D30 domain, explicit owner/source, route/provider, model/table/migration references, permission contract, audience, tenant/entity scope, freshness, read-only status and implementation state.
2. Register only verified domain providers. Mark missing/unverified domains `unavailable` or `disabled`; do not fabricate endpoints, models, KPI definitions or data.
3. Implement a typed, read-only provider contract with tenant context, authorized audience, scoped filters, freshness metadata, completeness/error state and source lineage.
4. Compose the Executive, Board, Finance, Shareholder, People, Governance, Calendar, Admin and other views from registered providers without bypassing domain authorization.
5. Keep D02 KPI definitions/targets separate from D23 semantic reporting; candidate source keys `finance.trial_balance` and `people.workforce.active` remain unapproved KPI candidates.
6. Carry the confirmed Organization permission gap, Loan Products tile slug mismatch, missing Documents API, ungranted Workforce widget and D08 ownership exception as explicit A3 work items. Do not widen permissions or grant roles implicitly.
7. Test cross-tenant denial, entity isolation, role/permission denial, object policy enforcement, missing provider, stale provider, partial provider, no-write behavior and deterministic composition at exact SHAs.

## 7. A2 closure determination

**Recursive source inventory: COMPLETE.** Both complete current-main trees were retrieved, verified non-truncated and preserved in the JSON manifest.

**D01–D30 technical crosswalk: COMPLETE.** All 30 frozen domain rows now have a route/provider disposition, model/table/migration disposition and effective permission disposition. Positive and negative findings are tied to the pinned trees and source files.

**D08 governance disposition: RESOLVED.** The Owner's 2026-11-25 instruction selects D08 = Task & Work Management. The earlier Organization assignment is retained as historical evidence. Organization & Structure remains unassigned to a Dxx domain and disabled from dashboard registration pending its own approved ownership and permission disposition.

**A2 technical inventory: COMPLETE WITH EXPLICIT OPEN GAPS.** The recursive source inventories and D01–D30 technical crosswalk are complete. Remaining gaps (including Organization permission seeding/ownership, workforce grant disposition, Loan Products permission slug mismatch, Documents API/provider absence and incomplete source-provider acceptance) remain tracked as disabled or partial work. They must not be hidden by marking affected providers available.

This disposition authorizes A3 work on the verified registry/composition foundation and already-authorized providers. It does not authorize new grants, migrations, domain writes, merge, deployment or activation of an unverified provider.
