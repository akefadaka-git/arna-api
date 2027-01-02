# ARNA Finance & Accounting — Contract Reconciliation and Schema Elaboration

- **Document ID:** ARNA-FIN-ADR-001
- **Status:** Companion A1 design proposal; not a replacement for the canonical Finance contract.
- **Canonical contract:** [`arna_core/src/Domains/Finance/Documentation/finance-accounting-domain-contract.md`](https://github.com/akefadaka-git/arna-api/blob/main/arna_core/src/Domains/Finance/Documentation/finance-accounting-domain-contract.md) (main blob `a28040d3926973004675aaf5bbe0760cd5b4565a`; rechecked against main `3fb1db139ab368d80639bb7ee364cee27d0025aa`)
- **Original A1 evidence baseline:** `main` at `e853874ee41130d47be07d2ffc097a41ecb69a9b` (historical; superseded by the reconciliation in §11)
- **Branch:** `docs/finance-accounting-domain-contract`
- **Purpose:** Reconcile the existing contract with current source-subledger evidence and elaborate the logical schema, integration guarantees, and unresolved implementation decisions.
- **Explicit exclusions:** No application code, migrations, seed data, opening balances, production database changes, deployment, or merge.

> The canonical Finance contract already defines the main GL boundary and logical tables. This companion does not create a second Finance specification. Where table names differ, the canonical contract names below are preferred: `finance_periods`, `finance_posting_sources`, and optional `finance_journal_approvals`. Reuse a verified shared legal-entity/currency catalogue rather than creating duplicate registries.

## 1. Contract summary

Finance & Accounting owns the authoritative **posted general ledger (GL)** and accounting-period controls. It does not replace operational domain records.

- **Wallet** remains authoritative for wallet obligations, payments, allocations, reversals, and wallet statements.
- **Loan** remains authoritative for loan lifecycle events, disbursements, instalments, accruals, repayments, and write-offs.
- **Shareholder** remains authoritative for shareholder registry, share classes, holdings, holding entries, and certificates.
- **Finance** consumes approved, uniquely identified business events from those domains and posts balanced accounting journals according to approved accounting mappings.
- A subledger balance is not itself a GL balance. No domain may write directly into another domain's tables to simulate a posting.
- Each legal entity has its own books and accounting periods. Consolidation is a reporting layer over approved entity books; it must not merge or mutate source books.
- Base/reporting currency default: **ETB**, subject to Owner confirmation of the reporting policy. Currency minor-unit and rounding rules must be explicit; do not infer them from PHP floats or database defaults.
- **Opening balances remain prohibited** until verified against approved source records and explicitly authorized.

## 2. Evidence-based current assessment

At the original A1 evidence baseline, the GL runtime was recorded as missing/not yet verified. That statement is a historical snapshot only and is superseded by the current-main implementation reconciliation in §11. The canonical architecture contract remains authoritative; this companion records supporting analysis and must not be treated as a second Finance specification.

The existing Governance delegation package is deliberately non-financial: its documented action catalogue covers appointment and membership management. It does not authorize financial posting or approval thresholds.

Before implementation, inventory and map actual tables, migration order, source event identities, reversal semantics, amount/currency precision, and tenant/legal-entity relationships for each subledger. Do not infer accounting meaning from similarly named fields.

## 3. Domain boundaries and invariants

1. **Tenant and legal-entity isolation:** every account, journal, period, mapping, reconciliation, and report query is scoped to a validated tenant and a legal entity. A legal entity must belong to that tenant. Missing, inactive, or conflicting context fails closed.
2. **Exact decimal arithmetic:** use decimal strings / decimal-capable value objects end-to-end; never use binary floating point for money, rates, rounding, or balance comparisons.
3. **Balanced journal:** a journal cannot be posted unless total base-currency debits equal total base-currency credits exactly at the defined ledger scale, each line is valid, and all referenced accounts are postable for the date/entity.
4. **Draft vs posted:** drafts may be edited under permission. A posted journal is immutable. Correction is by a linked reversing journal and, if needed, a replacement journal—not by changing or deleting posted lines.
5. **Atomic posting:** journal header, lines, source-event claim, posting timestamp, and audit record commit in one transaction. Concurrent retries must not create duplicate postings.
6. **Idempotency:** source identity is a tuple such as `tenant_id + legal_entity_id + source_domain + source_event_id + event_version`. Same key and same canonical payload returns the original posting; same key with different payload returns a conflict and records a security/audit signal. The exact key must be agreed with source domains before coding.
7. **Period control:** posting requires an open period and permitted accounting date. Closing is transactional, authorized, audited, and guarded against concurrent posting. Reopening requires an explicit high-authority permission, reason, and retained history; do not silently reopen.
8. **Segregation of duties:** preparing, approving, posting, reversing, reconciling, and closing are distinct permissioned capabilities. Actual approver identities and thresholds remain policy decisions until supported by approved instruments.
9. **No silent loss:** never cascade-delete posted accounting history. Legal-entity/account deactivation blocks future use but preserves historical reports.
10. **Auditability:** actor, tenant, legal entity, source identity, request/correlation ID, before/after state, reason, timestamps, and reversal linkage are retained.
11. **No invented balances:** do not seed chart balances, receivables, payables, retained earnings, cash, share capital, or opening journals from examples or current operational totals without verified cutover evidence and Owner authorization.

## 4. Proposed relational schema

Names below are proposals, not existing tables. Use Laravel migration conventions and database-supported constraints only after checking the production MySQL version and current migration practices.

### 4.1 Legal entities and currency policy

**`finance_legal_entities` (conditional; do not create if a canonical registry is adopted)**
- `id`, `tenant_id`, stable `entity_code`, localized `name`, `status`, `functional_currency_code`, effective dates, timestamps.
- Unique: `(tenant_id, entity_code)`.
- Functional currency is explicit per entity; ETB is the proposed default, not a reason to force every entity's functional currency to ETB.

**`finance_currencies`** (or a controlled shared currency catalogue if one already exists)
- ISO-like `currency_code`, display metadata, `minor_unit_scale`, enabled status, effective dates.
- Currency precision and allowed rates are controlled data, not hard-coded assumptions. Confirm the canonical currency catalogue before creating a duplicate.

**`finance_periods` (canonical table name)**
- `id`, `tenant_id`, `legal_entity_id`, period code, start/end dates, status (`open`, `closing`, `closed`), closed/reopened actor and timestamps, reason, optimistic version.
- Unique period code per entity; no overlapping periods for the same entity. Enforce overlap and close/post race behavior transactionally; do not rely only on a preflight query.

### 4.2 Chart of accounts

**`finance_accounts`**
- `id`, `tenant_id`, `legal_entity_id`, stable `account_code`, localized names, account class (asset/liability/equity/revenue/expense), normal balance, optional `parent_account_id`, `is_postable`, status, effective dates.
- Unique `(tenant_id, legal_entity_id, account_code)`.
- Parent must belong to the same tenant and legal entity; reject cycles; non-postable headers cannot receive journal lines.
- Account class, code ranges, required dimensions, and default chart are Owner-approved accounting-policy decisions. Do not seed a speculative chart as authoritative.

### 4.3 Journals and lines

**`finance_journals`**
- `id`, `tenant_id`, `legal_entity_id`, journal number, journal type, status (`draft`, `pending_approval`, `approved`, `posted`, `reversed`), accounting date, period ID, description, source-domain/source-event identity and event version, canonical payload hash, idempotency key, created/approved/posted actor and timestamps, request ID, reversal-of journal ID, reason.
- Unique journal number within legal entity and fiscal-year/numbering scope; unique source-event idempotency tuple.
- A draft/approval flow may be simplified only if the approved authority matrix explicitly permits it; never silently equate permission to create with permission to post.

**`finance_journal_lines`**
- `id`, `tenant_id`, `legal_entity_id`, `journal_id`, line number, `account_id`, description, transaction currency, exact transaction debit/credit, exact base debit/credit, FX rate/reference/date when applicable, optional approved dimensions, source reference.
- Unique `(journal_id, line_number)`.
- Each line must have non-negative values and exactly one positive side in each amount basis; zero-value lines are rejected. Base debit/credit totals must balance exactly before posting.
- Suggested storage baseline: decimal columns with sufficient fixed scale for transaction/base amounts and a higher fixed scale for FX rates. Final precision/scale must be decided after reviewing source-domain maximums, currency rules, MySQL behavior, and rounding policy; it is **not set by this contract**.
- Store the applied rate and policy/source for reproducibility. Do not recalculate historical lines from a later FX rate.

### 4.4 Posting rules and subledger bridge

**`finance_account_mappings`**
- `id`, tenant, legal entity, source domain, source event type, source account/category code, debit/credit account IDs, optional effective dates, approval provenance, status.
- Unique active mapping for a specific source event/category and effective scope. Mapping changes are versioned/effective-dated and cannot rewrite posted journals.
- A source event with no unique valid mapping must be held as an exception; never post to a generic suspense account without approved policy.

**`finance_posting_sources` (canonical table name)**
- `id`, tenant, legal entity, source domain, source event ID, event version, payload hash, journal ID, status, received/posted timestamps, error code/reference.
- Unique source-event idempotency tuple. Stores delivery/processing status; source operational data remains owned by the source domain.
- Source domains publish committed business events or provide a stable read API/outbox. Finance must not read half-committed state or mutate subledger rows.

**`finance_reconciliation_runs`** and **`finance_reconciliation_items`**
- Run: tenant, entity, source domain, date range/cutoff, run status, source snapshot/reference, GL cutoff, started/completed actor/timestamps, summary totals and exception count.
- Item: run, source reference, expected amount/currency, GL journal/line reference, matched amount, difference, status, reason/resolution provenance.
- A reconciliation result is not proof of correctness unless the source cutoff and GL cutoff are reproducible and the exception set is retained.

### 4.5 Optional after policy approval

- `finance_exchange_rates`: approved rates, source, effective time, precision, and approval provenance.
- `finance_dimensions`: cost centres, departments, projects, and their legal-entity scope.
- `finance_consolidation_groups`, `finance_consolidation_memberships`, `finance_intercompany_mappings`, and consolidation/elimination snapshots. These require explicit consolidation policy and legal-entity relationship evidence.
- Budget/planning tables are a later bounded domain; do not mix budgets with posted actuals.

Do not store approver chains in free-form JSON or build a generic workflow engine as a substitute for the governance authority model.

## 5. Subledger integration contract

Each source domain must provide, at minimum:
- stable tenant and source-record identity;
- explicit legal-entity ownership or a verified deterministic mapping to one;
- immutable event identity/version and event timestamp;
- currency and exact amount components;
- event semantics (recognition, settlement, reversal, write-off, accrual, etc.);
- linkage to the original event for reversals/corrections;
- idempotent delivery/replay semantics;
- a reconciliation extract/API at a defined cutoff.

Finance owns mapping from approved event types to GL accounts and journal generation. Source domains own event correctness and source balance calculations. A failed/ambiguous mapping enters a visible exception queue and is not silently dropped or guessed.

Required source mapping assessment before implementation:
- **Wallet:** distinguish obligation recognition, payment receipt/disbursement, allocation, adjustment, and reversal; avoid double-counting a payment and its allocation.
- **Loan:** distinguish principal disbursement/receivable, interest/penalty accrual, cash receipt, allocation, write-off, and reversal; determine accounting policy for accrual basis and recognition before journal rules are created.
- **Shareholder:** distinguish subscribed/issued capital, paid-in capital, transfers between holders, and non-cash register events; a holding transfer is not automatically a GL transaction.
- Map each event only after tracing its authoritative service, database transaction, reversal behavior, currency, tenant and legal entity.

## 6. Reports and close controls

First release should provide:
- account activity/general ledger;
- trial balance with opening, period movement, and closing totals derived only from posted journals;
- journal register and reversal chain;
- source-to-GL reconciliation status and exception report;
- period close checklist and immutable close evidence.

Later, after accounting policies are approved:
- income statement, balance sheet, cash-flow presentation, entity-level statements, consolidation and intercompany elimination;
- comparative periods and controlled restatement handling.

A report must state entity, period/cutoff, base currency, posting status, and generation time. Draft/unposted journals must never leak into posted-balance reports.

## 7. Required permissions (capabilities, not role assignments)

Candidate permission names:
- `finance.entity.view/manage`
- `finance.account.view/manage`
- `finance.journal.view/create/edit/submit/approve/post/reverse`
- `finance.period.view/close/reopen`
- `finance.mapping.view/manage/approve`
- `finance.reconciliation.run/view/resolve`
- `finance.report.view/export`

These are capability identifiers only. The role/position-to-permission and approval-threshold matrix is unresolved and must be grounded in approved governance instruments. No permission is granted merely by creating this document.

## 8. Acceptance and release gates

**A1 (this document):**
- [x] Existing domain boundaries and the absent/unverified GL gap recorded.
- [x] Proposed schema and integration invariants specified.
- [ ] Owner approves accounting basis, legal-entity ownership, currency precision/rounding, journal approval/posting separation, period-close/reopen authority, and chart-of-accounts policy.
- [ ] Read-only source audit maps every Wallet/Loan/Shareholder posting event and reversal to verified schema/service contracts.

**A2 (read-only):**
- Inspect actual migrations/models/services/tests for all source event types, amount/currency precision, tenant ownership, entity mapping, event transaction boundaries, reversal and idempotency behavior.
- Confirm whether a shared currency/tenant/legal-entity catalogue already exists before proposing duplicate tables.
- Produce event-to-accounting mapping register and exception policy.

**A3 (implementation, separately authorized):**
- Implement schema/services/tests only after A1 decisions and A2 mappings are accepted.
- No opening balances, speculative chart seeds, or silent automatic posting.
- Include MySQL concurrency, tenant/entity isolation, exact-decimal, idempotency, balanced journal, immutable reversal, and period-close race tests.

**A4/A5:**
- Verify the exact candidate SHA. Do not run Actions while the Owner's runner-startup/quota restriction is in effect.
- Deployment and production migration require separate authorization and verified cutover balances.

## 9. Open decision register

| ID | Decision | Current disposition |
|---|---|---|
| FIN-D01 | Legal entities and authoritative source for entity registry | UNRESOLVED |
| FIN-D02 | Functional/base/reporting currency per entity; ETB group default | ETB proposed; Owner confirmation required |
| FIN-D03 | Currency scales, amount/rate precision and rounding mode | UNRESOLVED; never use floats |
| FIN-D04 | Accounting basis and event-recognition rules by subledger event | UNRESOLVED |
| FIN-D05 | Chart of accounts, account-code rules and dimension requirements | UNRESOLVED |
| FIN-D06 | Journal preparer/approver/poster separation and limits | UNRESOLVED; no financial authority inferred |
| FIN-D07 | Fiscal calendar, period close/reopen authority and exceptions | UNRESOLVED |
| FIN-D08 | FX rate source, approval, timing and realized/unrealized gain/loss policy | UNRESOLVED |
| FIN-D09 | Intercompany transactions, consolidation scope and elimination rules | UNRESOLVED |
| FIN-D10 | Verified opening balances, cutoff date and evidence package | BLOCKED; no balances may be invented or seeded |
| FIN-D11 | Source-event delivery/outbox and replay guarantees | UNRESOLVED per domain |
| FIN-D12 | Retention, audit access, export controls and financial record legal hold | UNRESOLVED |

**Historical A1 disposition (2026-10-28):** schema and domain contract proposed; no ledger implementation or production readiness claim. See §11 for the current-main implementation state.

## 10. Evidence reconciliation and proposed accounting-policy decisions (2026-10-28)

### Evidence result

- **VERIFIED:** the Library contains draft Governance blueprint documents and a large legacy SQL dump; these are useful discovery inputs, not proof of Board adoption or an approved accounting policy.
- **VERIFIED:** a separate Finance & Accounting architecture contract exists on `main`; it defines a proposed GL boundary and logical model, but it does not demonstrate implemented GL runtime or approved accounting policy.
- **MISSING from retrieved evidence:** an approved company accounting-policy document; current adopted Board/General Assembly resolution approving Finance policies; verified legal-entity register and entity-to-tenant mapping; signed opening-trial-balance/cutover pack; approved chart of accounts; signed-off Wallet/Loan/Shareholder event-to-accounting map.
- **NOT VERIFIED:** accounting basis, fiscal year/period calendar, reporting and functional currencies by legal entity, tax treatment, FX source/rounding, financial approval limits, financial-statement signatories, and consolidation/elimination policy.

The document search did surface a draft governance/approval framework that proposes thresholds such as ETB 200,000 for Department Heads, ETB 500,000 for Procurement Manager, ETB 5,000,000 for CEO, and an ETB 2,000,000 Procurement Committee ceiling. Those are draft figures without verified adoption evidence. **They are explicitly excluded from the Finance policy and must not be seeded into production.**

### Architecture decisions recommended for Owner approval

These are design-level recommendations. They are **not represented as company accounting-policy approval** and do not authorize implementation by themselves.

| ID | Recommended decision | Rationale / safe default | State |
|---|---|---|---|
| FIN-A01 | Separate entity books, with tenant + legal-entity scoping on every Finance record | Prevent cross-entity contamination; reuse verified canonical entity registry | RECOMMENDED — Owner approval required |
| FIN-A02 | Double-entry GL; posted journals must balance exactly in base currency | Fundamental ledger invariant | RECOMMENDED — approve as architecture invariant |
| FIN-A03 | Accrual accounting as the candidate accounting basis, subject to applicable law and company auditor/accountant confirmation | Best candidate for a full enterprise GL; source recognition events still require accounting policy | PENDING professional/company approval |
| FIN-A04 | ETB as proposed group reporting currency; each entity's functional currency must be explicitly recorded | Existing project context proposes ETB base, but no approved currency policy was located | PENDING Owner/Finance confirmation |
| FIN-A05 | Exact-decimal money/rate handling with a documented currency scale and rounding rule; never binary floating point | Deterministic journals and reconciliation | RECOMMENDED — approve as technical invariant; exact scale/mode unresolved |
| FIN-A06 | Posted journal immutability; correct errors only with linked reversal/replacement | Auditability and reproducibility | RECOMMENDED — approve as architecture invariant |
| FIN-A07 | No automatic posting without a verified source event, unique mapping, entity ownership, and idempotency key | Avoid guessed accounting and duplicate recognition | RECOMMENDED — approve as architecture invariant |
| FIN-A08 | No opening balances until independently reconciled and explicitly approved | Prevent fabricated or unbalanced opening ledger | HARD BLOCK / no implementation bypass |
| FIN-A09 | Close/reopen rights, preparer/approver/poster separation, limits and statement signatories must come from an adopted authority matrix | No verified current financial authority instrument was located | BLOCKED |
| FIN-A10 | FX, tax, recognition timing, write-off, dividend/equity, consolidation and intercompany rules require approved accounting policy and professional review | These are substantive policy decisions, not schema defaults | BLOCKED |

### Required policy decision record

Before implementation, each approved decision must record: decision ID/version, exact adopted policy or resolution reference, competent approving body/authority, effective date, applicable entities/currencies, owner, accounting-professional review where relevant, and superseding decision. An Owner design approval may authorize architecture direction, but it cannot substitute for a legally required Board/General Assembly resolution or professional accounting/tax determination.

### Implementation readiness

- Logical schema proposal: **READY FOR REVIEW**.
- Architecture invariants: **RECOMMENDED; not yet Owner-approved in the repository**.
- Company accounting policy: **NOT APPROVED / evidence missing**.
- Source-subledger mapping: **NOT COMPLETE**.
- Opening balances and cutover: **BLOCKED**.
- Production implementation authorization: **NOT GRANTED by this document**.

The next gate is evidence acquisition and formal decisions, not migrations or code.

## 11. Current-main implementation reconciliation (2026-12-01)

### 11.1 Evidence baseline and precedence

This reconciliation was performed against API `main` at **`3fb1db139ab368d80639bb7ee364cee27d0025aa`**. The companion A1 branch remains based on the older snapshot identified above. The canonical contract at `arna_core/src/Domains/Finance/Documentation/finance-accounting-domain-contract.md` (blob `a28040d3926973004675aaf5bbe0760cd5b4565a`) remains the governing architecture contract.

Precedence is:
1. Canonical Finance contract for domain boundaries and invariants.
2. Current-main Finance implementation and migrations for what is actually implemented.
3. This companion for historical A1 rationale, schema elaboration, and the reconciliation record below.

Where this companion's proposed names differ from implemented names, do not create duplicate tables or rename the implementation merely to match the proposal. The current implementation uses, among others, `ledger_accounts`, `accounting_periods`, `journal_entries`, `journal_lines`, `journal_source_entity_mappings`, `finance_outbox_messages`, and `finance_inbox_events`. The canonical logical names remain conceptual contract names unless an approved migration explicitly maps them.

### 11.2 Implementation evidence — verified in current main

The following files and migrations are present on the stated main SHA:

- **Ledger foundation:** `2026_10_28_000003_create_financial_ledger_foundation.php`; models `LedgerAccount`, `AccountingPeriod`, `JournalEntry`, and `JournalLine`.
- **Journal lifecycle:** `JournalEntryService` creates draft journals, validates tenant/entity/account scope, validates one-sided debit/credit lines, enforces at least two balanced lines, posts only drafts in an open period, and performs linked reversals transactionally. Posted corrections use reversal rather than editing posted lines.
- **Period lifecycle:** `AccountingPeriodService` serializes period creation/closure with row locks, rejects overlapping periods, and blocks closure while draft journals remain. The service implements open/closed states; the full policy for fiscal calendar, reopening, exceptional close, and competent authority remains unresolved.
- **Exact decimal foundation:** `MoneyArithmetic` and `JournalEntryService` retain monetary values as decimal strings and avoid binary floating point. Current journal input/storage logic accepts up to four fractional digits. This is an implementation constraint, not approval of a four-decimal accounting scale for every currency.
- **Currency precision catalogue:** `FinanceCurrencyPolicy` has an implemented allowlist and minor-unit values (including ETB/USD/EUR at 2, JPY/UGX at 0, and selected three-decimal currencies). Unknown currencies fail closed. The internal four-decimal arithmetic scale and the currency minor-unit allowlist are technical behavior; neither settles transaction rounding, FX precision, functional currency, or reporting-currency policy.
- **Chart of accounts:** `ARNA-COA-v1.0.0.md` and `chart_of_accounts_v1.php` define a 79-code canonical register, with a seeder and preflight. The document expressly records accounting-policy and Ethiopian tax review as **PENDING OWNER APPROVAL**. Its structural baseline was accepted for continued implementation review, not as final policy adoption or production activation. The current `DatabaseSeeder` explicitly invokes this seeder after `ArnaCoreSeeder` establishes the canonical legal entity and `ShareClassSeeder` runs. The seeder refuses unsafe overwrites and creates no opening balances; invoking it does not approve the CoA or tax policy.
- **Dimensions and entity profiles:** Finance dimension and entity-profile migrations, models, services, and tests exist. Required-dimension enforcement is implemented for posting where configured. The existence/configuration of a dimension or profile is not an approved accounting classification or policy decision.
- **FX and consolidation foundation:** Finance exchange-rate and consolidation models/services, migration foundation, and a separate design note exist. This is not evidence that full foreign-currency journal posting, realized/unrealized FX accounting, valuation, or final consolidation/elimination policy is complete or approved.
- **Subledger transport:** outbox/inbox migrations and services provide durable message handling, leases/retries/acknowledgement, payload hashing, replay protection, and quarantine. The A3.8 control baseline explicitly says source-domain control-total reconciliation is not implemented and reports reconciliation as **NOT_RECONCILED** while authoritative source adapters/control totals are absent. Transport infrastructure is not proof that Wallet, Loan, and Shareholder event mappings are complete or that automatic source posting is authorized.
- **Authorization implementation:** the Finance role-grant map gives the `finance_manager` role journal create/post/reverse and period management capabilities; it does not establish a separately approved journal-approval threshold or a complete maker-checker matrix. A code-level grant is an implementation fact only. It is not evidence of an adopted delegation, Board resolution, Owner approval, or valid financial authority instrument.

These observations establish that the earlier “GL runtime missing” assessment is obsolete. They do not establish accounting-policy approval, source reconciliation completion, A4 acceptance, or production readiness.

### 11.3 Companion proposal reconciled to implementation

| Companion proposal | Current-main reconciliation | Disposition |
|---|---|---|
| `finance_accounts` | Implemented as `ledger_accounts`, with canonical CoA metadata and preflight/seeder | Reuse current implementation; do not add a parallel table. CoA/tax policy remains pending approval. |
| `finance_periods` | Implemented as `accounting_periods` with tenant/entity scope and lifecycle service | Logical-name mapping only; fiscal-year/calendar and close/reopen authority remain unresolved. |
| `finance_journals` / `finance_journal_lines` | Implemented as `journal_entries` / `journal_lines` | Reuse implementation; journal approval state/authority must not be inferred from the proposal. |
| `finance_posting_sources` | Implemented through source identity/idempotency fields and Finance inbox/outbox structures; no evidence here of a single table matching the proposed name | Do not add a duplicate bridge table without a demonstrated gap. Keep source-specific adapter and reconciliation work open. |
| `finance_journal_approvals` | No evidence in inspected implementation of a general journal approval workflow/table | Optional only if approved accounting policy requires it. Current post permission is not a substitute for approval policy. |
| `finance_legal_entities` / `finance_currencies` | Implemented legal-entity and currency-policy components exist | Do not duplicate registries/catalogues. Entity ownership and functional-currency policy remain unresolved. |
| Reconciliation runs/items | Operational inbox/quarantine and health reporting exist; source control-total reconciliation is explicitly not implemented | Keep reconciliation incomplete; do not mark source-to-GL reconciliation complete. |
| Consolidation/FX | Foundation exists; complete accounting treatment and policy not established | Partial implementation only; retain policy and verification gates. |

### 11.4 Accounting-policy decision register — unchanged as unresolved

Implementation defaults, enum values, seeded catalogues, permission grants, UI defaults, and test fixtures are evidence of software behavior only. They must never be promoted to Owner approvals or adopted company accounting policy without the required decision record and competent approval evidence.

| ID | Decision | Current disposition |
|---|---|---|
| FIN-D01 | Legal-entity register, legal ownership, and authoritative entity-to-tenant mapping | **UNRESOLVED** |
| FIN-D02 | Functional currency per entity and group/reporting currency (including ETB proposal) | **UNRESOLVED**; ETB is not approved by implementation default |
| FIN-D03 | Currency minor units, journal scale, FX precision, rounding mode, and residual treatment | **UNRESOLVED**; code currently accepts four fractional journal digits and applies a currency allowlist |
| FIN-D04 | Accounting basis and recognition timing by Wallet, Loan, Shareholder, and other source event | **UNRESOLVED** |
| FIN-D05 | Final chart of accounts, account-code convention, account classifications, dimensions, and Ethiopian tax treatment | **PENDING OWNER / qualified accounting-tax approval**; 79-code register is an implementation artifact, not final policy approval |
| FIN-D06 | Journal preparer/approver/poster separation, approval thresholds, delegation, and role-to-authority matrix | **UNRESOLVED**; current code grants `finance_manager` posting/reversal capability, not policy approval |
| FIN-D07 | Fiscal year/calendar, period close/reopen authority, exceptions, and statement signatories | **UNRESOLVED**; E.C. display/defaults do not approve an entity's fiscal calendar |
| FIN-D08 | FX source, rate timing, approval, rounding, and realized/unrealized gain/loss treatment | **UNRESOLVED**; foundation is not complete policy |
| FIN-D09 | Intercompany treatment, consolidation scope, translation, and elimination rules | **UNRESOLVED** |
| FIN-D10 | Opening balances, cutover date, signed opening trial balance, and evidence package | **BLOCKED**; no fabricated or seeded opening balances |
| FIN-D11 | Source event schema/version, committed-event delivery, idempotency/replay, reversals, source adapters, and control-total reconciliation | **PARTIAL / UNRESOLVED**; transport foundation exists, source-specific reconciliation remains open |
| FIN-D12 | Retention, audit access, exports, legal hold, and financial record custody | **UNRESOLVED** |

The earlier proposed thresholds found in draft governance material remain excluded. No role name, permission, UI setting, seed value, or code path establishes a monetary approval limit.

### 11.5 Release and readiness boundary

- **Architecture contract:** exists and remains canonical.
- **GL implementation:** substantial foundation exists on current main; the historical “missing GL” statement is superseded.
- **Subledger source mapping/reconciliation:** incomplete; health status remains `NOT_RECONCILED` until authoritative adapters and control totals are verified.
- **FX/consolidation:** partial foundation; policy and full treatment unresolved.
- **Chart of accounts/tax policy:** implementation exists; final Owner and qualified professional approval remains pending.
- **Opening balances:** blocked pending verified cutover evidence and explicit authorization.
- **A4 exact-SHA verification / A5 deployment:** not established by this document reconciliation; no production-readiness claim is made.

**Reconciliation disposition:** companion A1 is retained as historical design rationale and aligned to the current implementation. It does not supersede the canonical contract, grant financial authority, close unresolved policy decisions, authorize opening balances, or authorize deployment.


## 12. Finance decision dispositions and dependency reconciliation (2026-12-01)

Current API `main` inspected for this dependency and decision pass: **`d3c576cb4187cb07112eec91255f2772a267d832`**. The earlier `3fb1db139ab368d80639bb7ee364cee27d0025aa` in §11 is the historical baseline for the first implementation reconciliation, not the latest baseline for this section.

This section supersedes any earlier wording in this companion that does not reflect the integrated FIN-01/FIN-02 contracts and current-main source. It records technical dispositions without asserting a new Owner, Board, General Assembly, auditor, or tax-professional approval.

### 12.1 Decision register — operative technical disposition

| Decision | Technical disposition established by current main | Governance / accounting-policy status |
|---|---|---|
| Legal-entity authority | `legal_entities` is the canonical entity record; `finance_entity_profiles` is one-to-one, tenant-scoped Finance configuration. Reuse this registry; do not create `finance_legal_entities`. | Legal formation, ownership, competent entity-creation authority, and source-document sufficiency remain UNRESOLVED pending authoritative corporate instruments. |
| Functional/reporting currency | FIN-01 profile migration copies the existing entity `base_currency` into `functional_currency_code`; current migration preflight accepts ETB only. `reporting_currency_code` is null and profile remains `setup_required` / approval `pending`. Transaction currency mode defaults to `base_only`. | ETB is the current technical bootstrap constraint, not an approved functional/reporting-currency policy. Group reporting currency and entity exceptions remain UNRESOLVED. |
| Currency precision and rounding policy | `FinanceCurrencyPolicy` implements an allowlist of currency minor units; ETB is configured at 2 minor units. Journal input permits up to 4 fractional digits before currency-specific validation. | Technical validation behavior is established; FX-rate scale, rounding mode, residual handling, cash rounding, and accounting-effective policy remain UNRESOLVED. |
| Accounting basis | FIN-01 profile field `accounting_basis` is nullable; migration backfill leaves it null. The accrual default proposed by obsolete PR #248 was deliberately excluded. | UNRESOLVED; no accrual/cash basis is selected by this implementation. |
| Chart of accounts and tax policy | The 79-code CoA v1.0.0 register, validator, control-account ownership register, preflight and idempotent seeder are implemented. The current default `DatabaseSeeder` invokes the CoA seeder after the legal-entity bootstrap; control-account ownership names remain null and designation pending. | Structural implementation exists. Final CoA adoption, account classification, tax categories/treatment, Ethiopian tax mapping and named control-account appointments remain PENDING competent Owner/Board and qualified accounting/tax approval. |
| Journal approval and posting authority | Current Finance permission catalogue includes journal create/post/reverse; `finance_manager` receives these capabilities in the code-level role map. There is no general journal-approval capability/workflow evidenced in this profile contract. | UNRESOLVED. A code grant is not a valid delegation, approval limit, maker-checker policy or appointment. No approval thresholds are inferred. |
| Fiscal calendar and period authority | `finance_entity_profiles` fiscal start month/day and calendar policy version are nullable. Period service supports transactional open/close and blocks close with draft journals. No general reopen policy is established by this implementation. | Fiscal-year start, calendar selection, close/reopen authority, exceptions, and signatories remain UNRESOLVED. Gregorian storage or E.C. display behavior does not decide the accounting period. |
| FX accounting policy | Currency conversion/FX foundation exists; PR #195's integrated Finance contract explicitly leaves foreign-currency journal posting disabled. | Rate source/timing, approval, translation, realized/unrealized gains/losses and revaluation remain UNRESOLVED. Do not activate FX posting from the existence of service code. |
| Consolidation and intercompany rules | Consolidation foundation exists in models/services/migrations. Entity books remain separate. | Consolidation perimeter, ownership/control basis, currency translation, eliminations, minority interest and intercompany settlement policy remain UNRESOLVED. |
| Opening balances | FIN-02 provides a dedicated opening-balance draft and immutable provenance workflow. It requires tenant-owned private File Management evidence, supported source type/resolver, approved entity mapping and explicit later posting. Ordinary manual draft creation rejects opening-balance type; source resolver registry remains fail-closed for unsupported sources. | No arbitrary or inferred opening balances. Operationally BLOCKED until authoritative source records, complete evidence, approved mappings and explicit posting authorization are present. A draft workflow is not approval to import or post balances. |
| Subledger reconciliation | Inbox/outbox, payload hashing, idempotency, replay/quarantine and source identity foundations exist. Current A3.8 control baseline reports source control-total reconciliation as NOT_RECONCILED where authoritative adapters/control totals are absent. | PARTIAL / NOT RECONCILED. Wallet, Loan and Shareholder event coverage, cutoff control totals, exceptions and sign-off remain open. |
| Financial records retention | Finance audit events and immutable evidence/document references are implemented in parts of the domain. | Retention schedule, legal hold, archival, access review, export custody, destruction authority and jurisdictional requirements remain UNRESOLVED. |

### 12.2 Finance PR dependency disposition

| PR | Current disposition | Reuse rule |
|---|---|---|
| #248 — accounting profile/opening-balance proposal | SUPERSEDED / CLOSED | Do not merge or cherry-pick wholesale. Its duplicate profile migration, accrual/Gregorian defaults and mutate-after-create opening-balance path are obsolete. |
| #250 — FIN-01 canonical profile | MERGED | Canonical source for `finance_entity_profiles`, setup-required/pending state, ETB bootstrap constraint, unset reporting currency, and null accounting/fiscal/tax/approval policy fields. |
| #251 — FIN-02 opening-balance integrity | MERGED | Canonical opening-balance provenance and posting safeguards. Preserve safe-default-empty resolver behavior and explicit posting. |
| #247 — dimensions/Documents integration | MERGED | Reuse current dimensions, required-dimension enforcement, append-only document references and journal outbox integration. Do not re-port its old branch. |
| #260 — CoA safeguards/A4 | CLOSED as duplicate (not merged); 283 commits behind / 18 ahead | All 13 changed-file blob SHAs were compared with current main and matched exactly. No unique patch remained to port. The PR was closed to prevent a duplicate/divergent candidate from being merged. |
| #190 — governance settlement segregation of duties | CLOSED as superseded (not merged); 1,322 commits behind / 9 ahead | Current `arna_core` already has the three dedicated settlement capabilities, route-level permission gates, and authorization regressions. The obsolete pre-migration Core-tree patch was not ported. The proposed cashier execution grant was excluded. |
| #30 — this companion A1 | DOCUMENTATION ONLY | Keep subordinate to canonical contract and current implementation. It records decisions and dependencies; it must not create a second schema or policy authority. |

Merged PRs #250, #251 and #247 are the source of truth for their respective integrated capabilities. Historical PR #248 is superseded. PRs #190 and #260 were closed unmerged after current-main reconciliation: #190's required capability gates/tests are present under canonical `arna_core` paths, and all 13 #260 changed-file blobs exactly match current main.

### 12.3 Integration and release gate

1. Current `main` remains authoritative; no historical branch is merged wholesale.
2. Before any additional Finance code is ported, compare exact file blobs against current `main`, inspect the current route/service consumers, and retain only a demonstrated gap.
3. A1 policy questions remain open until their required documentary decision records exist. Technical configuration and test fixtures cannot close them.
4. No opening-balance import/posting, FX posting, source-to-GL reconciliation sign-off, CoA production seeding, or financial authority activation is implied by this document.
5. A4 must verify the exact candidate SHA and relevant MySQL workflows. This documentation reconciliation does not itself establish A4 or A5 readiness.

**Final disposition:** FIN-01, FIN-02 and Phase 01 dimensions/Documents are integrated. PR #248 is superseded; PR #260 is duplicate/divergent pending any residual diff not already present on main; PR #190 is obsolete-path and unsafe to merge. The remaining accounting-policy decisions stay explicitly unapproved and fail-closed.
