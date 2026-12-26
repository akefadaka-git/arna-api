# ARNA Shareholder, Dividend and Wallet Integration — A1/A2 Contract

**Status:** Draft design baseline; not an implementation specification for production deployment.  
**API baseline:** `e48bde4c4f753191f79aa82d6b14ab10bce0d3e6`  
**App baseline:** `a1bcafe76d179f5d13278017b9603952f97cc285`  
**Scope:** Shareholder identity/profile, ownership ledger, certificates, historical and automatic dividends, personal wallet, subscription and share-transfer settlement.

## 1. Domain ownership and invariants

The system must preserve three distinct sources of truth:

- **Shareholder domain:** legal shareholder identity, representative relationships, share classes, ownership, paid-up status evidence, share ledger, certificates and shareholder-facing portfolio.
- **Finance domain:** distributable profit, statutory reserve calculation, GA resolutions, dividend calculation snapshots, tax assessment, dividend payables, payment authorization and accounting journals.
- **Wallet domain:** spendable wallet balance and immutable wallet transactions. Wallet is not a second dividend ledger and does not determine legal share ownership.

Canonical Person/Profile and Files/media services own identity attributes and photograph storage. Shareholder references the canonical person/profile and must not duplicate personal identity or store image binaries in the shareholder record.

**Non-negotiable invariants**

1. A dividend payable is not spendable money until a valid settlement/credit is posted.
2. A wallet credit never changes share ownership by itself.
3. A wallet debit for a share subscription or purchase never creates shares by itself; the authorized allotment/transfer process must separately post the share ledger event.
4. New company shares and transfers of existing shares are different legal and accounting events.
5. Every cross-domain operation carries a unique source reference and is idempotent.
6. Posted ledger, wallet, tax and dividend records are corrected through linked reversal/replacement events, never silent overwrites.
7. All operations are tenant-scoped and enforce shareholder, representative and role permissions server-side.
8. Calculations use effective-dated source facts and retain immutable calculation snapshots, formula version and rounding policy.
9. Certificates are evidence snapshots; they do not supersede the share ledger as the source of ownership.
10. No production migration, data conversion or live wallet posting is part of this design stage.

## 2. Dividend regimes by Ethiopian Calendar financial year

### 2.1 Historical manual regime — 2016, 2017 and 2018 E.C.

For each shareholder and each historical distribution, Finance enters the supported historical facts individually. Required fields:

- tenant, shareholder, financial year and distribution identifier;
- GA decision/resolution reference, date and evidence;
- gross historical entitlement, if known;
- withholding tax and each other deduction, if known;
- net entitlement, if known;
- amounts actually paid, dates, methods and payment references;
- amount reinvested, related subscription/purchase reference and date;
- outstanding amount and status;
- source-document references, source record identifier and import batch;
- entered by, reviewed by, approved by and posting timestamps.

The system must preserve unknown values as unknown. It must not infer missing gross, tax or net figures. Where source documents show only a net payment, store the net amount and mark the unavailable gross/tax components as unverified.

Support partial settlements and multiple payment events. Detect duplicate imports by a stable source key and a secondary match on tenant, shareholder, financial year, distribution and amount/date evidence. Historical corrections require a separately approved adjustment linked to the original record.

**Wallet treatment:** credit the shareholder wallet only when the historical amount is confirmed as money received/available to that shareholder and an authorized posting event exists. A historical entitlement or unpaid payable is not automatically spendable. Where historical evidence proves the dividend was paid externally in cash/bank, record that settlement without fabricating a wallet credit. Where a dividend was actually reinvested in shares, preserve both the dividend settlement/reinvestment linkage and the share subscription/transfer evidence; do not create a fictitious cash balance.

### 2.2 Automatic regime — 2019 E.C. onward

Automatic calculation requires verified fully paid capital tranches, not merely current share quantity. For every tranche, retain:

- shareholder and share class;
- subscription/allotment or transfer source;
- share quantity and subscribed amount;
- each instalment amount and actual receipt date;
- evidence and Finance receipt/journal reference;
- fully-paid effective date;
- ownership effective-from/effective-to dates;
- any refund, forfeiture, reversal or correction;
- applicable class preference and approved distribution method.

The eligibility interval is the intersection of:
- the financial year;
- the period in which the shareholder legally owned the relevant shares/capital;
- the period in which the capital was fully paid;
- any GA-approved record-date or eligibility restrictions.

A payment received partway through the year contributes only from its verified fully-paid effective date, subject to the applicable legal and GA rules. An ownership transfer splits the eligible period between seller and buyer. No capital is counted twice.

## 3. Calculation methods

The GA resolution must select and preserve the applicable method for each distribution and share class. Do not mix methods within a class unless the resolution explicitly defines a hybrid allocation.

### Method A — approved annual return/rate on fully paid capital

For each eligible capital tranche k:

`weightedCapital_k = verifiedFullyPaidCapital_k × eligibleDays_k / daysInFinancialYear`

`grossEntitlement = Σ(weightedCapital_k × approvedAnnualRate_k)`

Rates must be explicitly approved and effective-dated. A rate described colloquially as "interest" must not be assumed to be contractual interest: ordinary share dividends are distributions of profit, not guaranteed interest. A preferred return may be used only where legally supported by the share-class terms and approved resolution. No compounding is implied.

### Method B — approved dividend amount per eligible share

`weightedShares_k = eligibleFullyPaidShares_k × eligibleDays_k / daysInFinancialYear`

`grossEntitlement = Σ(weightedShares_k × approvedDividendPerShare_k)`

### Method C — allocate an approved dividend pool by capital-days

For a fixed GA-approved pool allocated proportionally within a defined share class:

`capitalDays_i = Σ(eligibleFullyPaidCapital_i,k × eligibleDays_i,k)`

`grossEntitlement_i = approvedClassPool × capitalDays_i / Σ(capitalDays_allEligibleShareholders)`

If the resolution uses share-days rather than capital-days, record that method explicitly. Class-specific pools and preferences must be applied before calculating shareholder-level shares of the pool.

### Calendar and precision

- Use the actual Ethiopian Calendar financial-year start and end dates, with a documented, tested conversion to canonical date values.
- `daysInFinancialYear` is the actual number of calendar days in that financial year, including leap-year treatment; do not hardcode 365.
- Define whether start/end dates are inclusive. Use one consistent convention across calculations and evidence.
- Use decimal arithmetic at documented precision; do not use binary floating-point for money.
- Store unrounded intermediate values and apply the GA/accounting-approved rounding policy only at the specified final allocation/settlement stage.
- A recalculation creates a new version/snapshot and never silently mutates an approved distribution.

## 4. Profit, reserve, tax and GA approval sequence

1. Close and approve financial statements and determine legally distributable profit.
2. Calculate statutory/legal reserve and other mandatory company-level allocations under effective-dated policy and applicable law.
3. Apply the approved reserve target/cap and GA-approved reserve percentage. The previously discussed target of up to 20% of share capital must remain a configurable policy pending confirmation against governing law, company articles and the applicable GA decision; it must not be hardcoded as universally mandatory.
4. Determine the available dividend pool.
5. Record the GA resolution: financial year, class, pool or rate, allocation method, eligibility/record date, payment date, any preference, rounding and authorization evidence.
6. Calculate gross entitlement for each shareholder from verified eligible paid-up capital/share-days.
7. Apply shareholder-specific withholding tax and only other legally authorized deductions, using effective-dated rules and recorded exemption/supporting evidence.
8. Produce net payable and tax remittance liabilities separately.
9. Obtain independent Finance review and authorized approval.
10. Post the dividend payable and, on settlement, the cash/bank or wallet event with linked accounting journal and source identifiers.

Do not hardcode a tax rate, assume all shareholders have identical tax treatment, or deduct a company-level reserve again at shareholder level. The reserve reduces the distributable pool; shareholder tax reduces the relevant shareholder gross entitlement.

## 5. Wallet and share-purchase contract

### Wallet credit and use

- Finance-approved payable → authorized settlement instruction → wallet credit (if wallet settlement is selected) → immutable wallet transaction and journal reference.
- Credit only once using an idempotency key derived from the dividend payable/settlement identifier.
- Wallet statement identifies dividend year, distribution, gross, deductions, net, credit date, source and status.
- Pending/unapproved payables do not increase available balance.
- A cash/bank payment is not also a wallet credit unless a separate, evidenced wallet funding transaction occurred.

### Use of dividend wallet balance for shares

**New company subscription/allotment**
1. Validate approved subscription, price, share class, quantity, eligibility and remaining amount due.
2. Reserve/debit wallet funds through an authorized payment operation.
3. Record the Finance receipt/journal.
4. Complete allotment approval.
5. Post the shareholder subscription/allotment ledger entry and paid-up capital evidence.
6. Reconcile wallet debit, receipt, allotment, paid-up capital and certificate issue.

A wallet debit alone must not make capital fully paid or create shares.

**Purchase of existing shares from another shareholder**
1. Validate transfer approval, seller ownership, restrictions, price, tax/fees and settlement terms.
2. Reserve/debit buyer funds and settle/credit seller through controlled settlement.
3. Obtain all required transfer approvals and legal evidence.
4. Post paired transfer-out and transfer-in entries with the same transfer reference and effective date.
5. Update ownership and certificate lifecycle only after transfer completion.

A secondary-market transfer does not increase company share capital. Do not post a new company subscription or paid-up capital receipt for it.

**Reversals:** linked wallet reversal, accounting correction and share-ledger reversal must be coordinated; a failed step leaves the operation pending/reconcilable and must not produce partially completed ownership.

### Legal entity wallets

A corporate/legal-entity shareholder's wallet must be owned by the legal entity's approved account. A representative's personal wallet must never receive corporate dividend funds merely because that person acts as representative.

## 6. Permissions and segregation of duties

Retain current Shareholder permission ownership and the existing explicit write permission for holding entries. Do not grant broad Finance or wallet administration to shareholder users.

| Actor | Allowed capability |
|---|---|
| Shareholder | View own profile, own holdings, own certificates, own dividend statements and own wallet/statement |
| Approved legal representative | Access the represented legal entity within explicit representative policy; no automatic access to representative's personal wallet |
| Shareholder registrar | Manage shareholder register, evidence and approved ownership workflows |
| Finance preparer | Enter historical dividend facts, prepare distributions, calculate and reconcile; cannot self-approve where segregation is required |
| Finance approver | Approve distribution/payable/tax and settlement within delegated authority |
| Wallet service | Post authorized idempotent credits/debits and reversals; no entitlement calculation |
| Auditor | Read-only access to evidence, calculations, approvals and audit trail |
| Tenant/platform administrator | Administrative access only as explicitly granted; no implicit bypass of tenant or approval controls |

Required own-wallet grants should be reconciled with the actual Wallet permission catalogue and policies before implementation (for example, wallet-own view and own statement). Never grant shareholders wallet adjustment, dividend approval, tax override or unrestricted ledger-entry permission.

## 7. Data model capabilities required (conceptual; not migration instructions)

Reuse existing Shareholder, ShareHolding, ShareHoldingEntry, ShareCertificate, Finance DividendDistribution, DividendDistributionItem, ShareholderDividendPayable, tax-assessment and Wallet ledger structures where suitable.

Reconcile/add capabilities for:
- paid-up capital tranche and instalment evidence, including fully-paid effective dates;
- historical dividend source records, review decisions and adjustment links;
- distribution calculation method/version, GA resolution and immutable calculation snapshot;
- daily eligible capital/share days and traceable input facts;
- shareholder-specific tax assessment and remittance references;
- dividend settlement allocations (cash, bank, wallet, reinvestment);
- wallet transaction source/idempotency references;
- subscription funding-to-receipt-to-allotment reconciliation;
- share-transfer request/approval/settlement aggregate and paired ledger entries;
- profile photograph metadata/reference through canonical Person/Files services, with consent/access controls and audit.

Before creating any table or migration, reconcile existing Finance, Wallet, People, Documents/Files and Governance schemas to avoid duplicate ledgers or parallel records.

## 8. Required UI surfaces

### Shareholder Portal
- Profile and identity: shareholder number/type, canonical photo, bilingual names, contact details, representative/legal entity details and verification status.
- Portfolio: holdings by class, subscribed capital, paid-up capital, unpaid balance, ownership dates and transaction history.
- Certificates: active/cancelled/replaced certificates, downloadable evidence, issue date, number and verification status.
- Dividends: annual statements, historical 2016–2018 records, automatic 2019+ calculation, gross, reserve context, tax, net, payment, wallet credit and reinvestment.
- Wallet: available/pending balance, dividend credits, purchases, cash/bank movements and statements.
- Share activity: subscriptions, instalments, transfers, approvals and downloadable receipts.

### Admin/Finance
- Historical dividend entry/import, source evidence, duplicate review and shareholder-by-shareholder reconciliation.
- Annual calculation setup, paid-up capital eligibility preview, share-class method, GA resolution and approval.
- Reserve and distributable pool, tax assessment, net payables and settlement batches.
- Wallet credit/reinvestment reconciliation and exception queue.
- Shareholder register/evidence, paid-up capital, subscription, transfer and certificate lifecycle.
- Audit and export reports.

## 9. Acceptance tests (minimum)

### Historical 2016–2018
- One shareholder/year manual entry, multiple entries, partial payments and reinvestment.
- Preserve missing gross/tax/net facts as unknown.
- Reject duplicate imports and unauthorized edits.
- Require evidence, review and approval before posting.
- Correct historical entry only through linked approved adjustment.
- Wallet credit occurs only for confirmed available funds and exactly once.
- Already cash-paid amounts do not become duplicate wallet credits.

### Automatic 2019+
- Capital paid at year start, mid-year and in instalments.
- Share transfer mid-year splits eligibility days between seller and buyer.
- Unpaid shares excluded until verified fully paid.
- Financial-year leap-day and E.C./Gregorian boundary handling.
- Class-specific rate, per-share and pool-allocation methods.
- GA pool cannot exceed approved distributable amount.
- Reserve and tax rules are effective-dated and applied exactly once.
- Recalculation creates a new immutable version; approved snapshot remains reproducible.
- Deterministic rounding and residual allocation reconcile exactly to the approved pool.

### Wallet and ownership
- Dividend credit idempotency under retries/concurrency.
- Wallet debit cannot create shares without allotment approval.
- New subscription increases company paid-up capital only after receipt/allotment evidence.
- Existing-share purchase transfers ownership without increasing company share capital.
- Paired transfer entries reconcile and cannot be posted twice.
- Corporate dividend credits never route to a representative's personal wallet.
- Reversal across wallet, Finance and Shareholder domains is linked and auditable.

### Security and integration
- Tenant isolation for every route and background job.
- Own-record access and representative access tested separately.
- Shareholder cannot read another shareholder's wallet, dividend, certificate or profile.
- Finance preparer cannot self-approve where separation is required.
- UI hides unavailable actions but API remains authoritative.
- API/Portal statements reconcile to Finance payable, Wallet ledger and Shareholding ledger.
- Profile photo access, upload, replacement and deletion obey canonical media permissions.

## 10. Unresolved policy decisions — do not invent defaults

The following must be confirmed from company articles, GA resolutions, finance records and applicable law before enabling production calculation:

1. Exact E.C. financial-year boundaries and whether historical records use E.C. dates exclusively or preserve source Gregorian dates too.
2. Whether each year's distribution is based on capital-days, share-days, approved annual rate, per-share amount or class-specific hybrid.
3. The actual approved rates/amounts and class preferences for each year.
4. The legal reserve percentage, target/cap and statutory treatment for each relevant year.
5. Applicable tax rates, exemptions, withholding and remittance rules by year and shareholder classification.
6. Whether eligibility uses daily ownership, a GA-approved record date, or both for a given distribution.
7. Treatment of unpaid calls, refunds, forfeitures, bonus shares, transfers and disputed ownership.
8. Historical evidence standard and who can attest/approve imported entries.
9. Whether historical wallet credits represent documented actual cash received, or whether some old records should remain payable/settled externally.
10. Wallet funding and settlement policy for secondary share transfers, including seller payout destination and fees.
11. Legal-entity wallet ownership and signatory/representative approval rules.
12. The company-approved rounding and residual allocation policy.

## 11. Implementation sequence after design approval

- **A1:** freeze this business and integration contract after policy decisions are resolved.
- **A2:** reconcile every existing Finance, Wallet, Shareholder, Person/Files and Governance table, route, policy, UI and test against this contract; identify reuse versus genuine gaps.
- **A3:** implement in isolated draft branches, starting with paid-up capital evidence and calculation snapshots, then historical dividend workflow, wallet settlement, subscriptions/transfers, and Portal/Admin UI.
- **A4:** exact-SHA automated verification: unit, feature, MySQL clean-install, tenant isolation, permission matrix, concurrency, accounting reconciliation and UI acceptance. Retain JUnit, logs and artifacts.
- **A5:** prepare deployment handoff only after acceptance. No merge, production data changes or deployment without explicit authorization.

**Current disposition:** This document is a design baseline only. It does not authorize migrations, production posting, merging, deployment or changes to live shareholder balances.


## 12. Exact-main reconciliation notes (read-only, 2026-12-23)

The following implementation facts were confirmed after this contract was drafted and must constrain A2/A3 design:

### Wallet domain already has a shareholder-owned wallet aggregate

- `wallets` is unique per `(tenant_id, shareholder_id)`; it is single-currency and its `current_balance` is a projection.
- `wallet_entries` is the append-only source of truth. Entries carry signed quantity, before/after balance, source `reference_type/reference_id`, optional reversal link, business occurrence time and actor.
- `WalletService` is the sole ledger writer. It locks the wallet row and writes the entry and balance projection in one transaction using decimal arithmetic.
- Existing wallet entry types are limited to `obligation_recorded`, `payment_received`, `adjustment` and `reversal` in the current schema/service contract. The permitted reference-type map does not currently include a dividend payable or dividend settlement source.
- `adjust()` is a privileged operator adjustment and must not be repurposed as the normal dividend credit adapter. A dividend credit needs an explicit, authorized source-event operation with a permitted source type, approval/evidence, idempotency and accounting linkage.
- The wallet ledger's `reference_type/reference_id` pair is source traceability, but the reviewed schema does not establish a unique dividend idempotency constraint. The A2 design must specify where uniqueness is enforced (wallet-side source-event inbox/unique key or a formally approved equivalent) and prove same-key/same-payload retry versus same-key/different-payload conflict.

### Finance integration boundary is stricter than a direct cross-domain write

The current Finance domain integration registry declares Shareholder source events including `dividend.declared` and `dividend.settled`, but its posting adapter is `inactive`. Finance accounting architecture states that Wallet owns wallet entries and Finance consumes approved, uniquely identified source events; Finance must not directly mutate Wallet tables. Therefore the dividend-to-wallet path must be a Wallet-owned command/adapter or a documented source-event consumer, not a direct insert/update from Finance.

### Current dividend allocation capability is narrower than the proposed target

The inspected current-main `AnnualDividendDistributionService` accepts `pro_rata_shares` only. It rejects other allocation methods. The current automatic distribution path uses a shareholder record date and eligible share quantities; it does not yet prove daily time-weighted paid-up capital or instalment-level eligibility. The annual distribution model's current fields and existing share-class-weight support should be reused where valid, but they do not substitute for a verified paid-up capital tranche history.

### Consequence for A2/A3

1. Reuse the existing Wallet aggregate and append-only ledger; do not create a second wallet or dividend wallet balance.
2. Do not write dividend credits through generic `adjustment` entries.
3. Add a dedicated, permission-controlled Wallet source-event operation for approved dividend settlements, with a durable idempotency key and payload hash; decide whether this requires a new entry type, a narrowly scoped event/reference extension, or an existing payment/obligation lifecycle extension after inspecting the full Wallet contract and accounting semantics.
4. Keep Finance as entitlement/payable owner and Wallet as spendable-balance owner. Settlement must be a hand-off/event with independent reconciliation.
5. The capital-day calculation requires new verified paid-up capital tranche/instalment evidence unless an existing canonical subscription/payment record is found and accepted during the remaining A2 schema reconciliation.
6. Existing Wallet role permissions and the shareholder role's own-wallet access still require explicit reconciliation; no administrative wallet adjustment grant is to be given to shareholders.


## 13. A2.2 cross-domain migration and seeder reconciliation (2026-12-23)

### 13.1 Branch coverage and baseline inventory

The branch audit compared branch heads against the exact current-main baselines:

- API main: `e48bde4c4f753191f79aa82d6b14ab10bce0d3e6`
- App main: `a1bcafe76d179f5d13278017b9603952f97cc285`
- Enumerated branch refs: 324 API and 210 App.
- Compared branch heads across both repositories, including domain-focused and non-domain branch names. One API comparison for `feat/a3-shareholder-register-provenance` returned GitHub 404 and remains an inaccessible reference; it is not treated as verified source.
- App branch comparisons found no migration or seeder file changes. The App repository is the UI/client layer for this scope; schema and permission seeders are API-owned.
- API current-main recursive tree is complete (`truncated=false)): 146 PHP migration files (including one Governance test-only migration fixture) and 47 PHP seeder files. The rest of the migration paths include a non-PHP namespace placeholder.

This is a source/branch comparison. It is not proof that any migration has been applied to a database. No live database was inspected or modified and no migration was executed.

### 13.2 Current-main schema ownership inventory

| Domain / layer | Current-main migration inventory | Current-main seeder inventory | Reconciliation |
|---|---:|---:|---|
| Shareholder | 7 | 3 | Share classes, shareholders, holdings, append-only holding entries, certificates, number reconciliation and register evidence |
| Finance | 27 | 4 | GL, dividend distributions, tax assessments, payment batches, cancellation/replacement, class weights, tax remittance, reinvestment and accounting |
| Wallet | 6 | 2 | Wallet, obligations, payments, allocations, allocation reversals and wallet entries |
| Governance | 26 (includes 1 test fixture) | 7 | Meetings, authority, elections, source snapshots, proxies, entitlements and ballot foundations |
| Loan | 9 | 4 | Adjacent domain; retain its independent owner and avoid cross-domain seeder overwrite |
| Documents | No domain-owned migrations in the current tree | 2 | Uses platform document/files schema and its own permission/grant seeders |
| Platform / global | 66 database migration files plus 4 Calendar migrations and 1 Policy migration | 25 platform seeders | Users, tenants, roles, permissions, audit/security, files, People identity links, notifications, documents, preferences, integrations and seeder registry |

The mainline shareholder ledger stores signed share quantity and before/after quantity balances. Its `occurred_at` is a DATETIME and posted entries have no `updated_at`; reversals link to original entries. It is a sound quantity ledger, but it does not prove when subscription money was received or when capital became fully paid.

The current People schema includes the canonical Person record, domain-to-Person links, tenant access and person-document links. It does not contain a shareholder profile-photo field or a complete People contact-point/relationship/participation set in the current-main tree.

The register evidence tables preserve tenant-level source references, issuer, source hash, page/date, received time, submitter and append-only decisions. They do not themselves bind each evidence record to a specific shareholder's legal registration date or create a shareholder-level statutory register row.

### 13.3 Branch-only migration and seeder findings

These are candidates or historical lineages, not current-main capabilities:

| Branch / lineage | Branch-only changes detected | Divergence / disposition |
|---|---|---|
| `feat/dividend-dual-modes-a3-1` | Adds dividend calculation-mode migration and historical payment/adjustment lifecycle migration | 75 ahead / 185 behind. Schema-only relative to main; no matching seeder/service/controller/UI completion in this branch diff. Selectively reconcile, do not merge wholesale. |
| `feat/production-identity-shareholder-init` | Adds share subscription and subscription-event migrations; modifies shareholder migration; adds production identity import records | 66 ahead / 775 behind. Request/approval events are not a paid-up instalment ledger and do not prove each payment receipt or fully-paid effective date. |
| `feat/shareholder-statutory-register-identity` | Adds registered-address/register metadata migration and modifies `ShareholderSeeder` | 15 ahead / 2431 behind. Potential source for field-level design only; old base lineage must not be merged. |
| `feat/people-domain-phase-2-api` | Adds Person contact points, relationships and participations; adds `PeopleDomainSeeder`; updates central role/permission seeders | 201 ahead / 2706 behind and uses the old `mases_core` path. Useful requirements reference, not a safe migration package. |
| `feat/account-identity-avatar-a3-1-2026-12-13` and related account branches | Adds `users.avatar_path` | 22 ahead / 297 behind. Raw path string, not a canonical Files/media foreign-key contract. Do not adopt as the shareholder photo solution. |
| `feat/shareholder-lifecycle-communications-a3-2` | Adds shareholder notification-delivery migration | 41 ahead / 183 behind. Delivery evidence must be selectively reconciled with the current Notification/Communication outbox. |
| `fix/authorization-matrix-20261215` / release variants | Changes Wallet role matrix and core role grants; the Wallet variant adds shareholder own-wallet and own-statement read grants | Branch-only; not current main. Good candidate for selective RBAC port after current-main contract tests. |
| `work/a3.1-authz-policy-v2-20261217` and related branches | Adds user-role assignment scope migration and updates permission/role catalogues and grants | Branch-only; requires independent tenancy/scope migration review and backfill proof. |
| Repeated Governance election branches | Repeated older Governance migrations and seeder deltas under `mases_core` | Many are hundreds or thousands of commits behind and duplicate one another. Do not import duplicate tables or old namespace paths into `arna_core`. |

Other branches add unrelated platform, Calendar, Legal Content, Admin, Documents, OCR, Finance GL and Governance migrations/seeders. Their repeated branch snapshots were compared; none supplies the missing daily paid-up-capital dividend calculation or a Finance-to-Wallet dividend posting adapter on current main.

### 13.4 Seeder and RBAC reconciliation

Current main composes the platform permission catalogue with domain-owned permission catalogues and grant maps. The Shareholder and Wallet role seeders use domain-prefix composite synchronization: each replaces only its own domain's grants and preserves other domains' permissions. This is the correct pattern; do not reintroduce bare `sync($domainPermissionIds)` calls.

Current-main facts:

- `ShareholderPermissionsSeeder` owns the 13 shareholder/share-class/holding/certificate permissions.
- The central `PermissionCatalogue` additionally registers shareholder import submit/review/approve and register-evidence submit/verify permissions. These sensitive permissions have no default role grants; this is intentional fail-closed behavior and needs explicit approved assignment.
- `ShareholderRolesSeeder` grants the shareholder role its three own-record permissions: `shareholder.view_own`, `share_holding.view_own`, `certificate.view_own`.
- `WalletPermissionsSeeder` defines own-wallet and own-statement permissions. Current-main `WalletRolesSeeder` grants those two permissions to `manager`, but omits `shareholder`. Consequently the current Shareholder role does not receive the own-wallet grants required by the Portal. The authorization-matrix branch adds the shareholder row, but it is not on main.
- The executable ShareHoldingPolicy and CertificatePolicy consume own-record permissions. Comments in the Shareholder seeder claiming those grants are inert are stale and must be corrected alongside contract tests.
- Finance permission catalogues and grants do not define dividend-specific permissions. Dividend administration routes currently reuse broad `finance.entity.view`, `finance.entity.manage`, `finance.journal.post` and `finance.report.view`. This is too coarse for historical entry, calculation, tax review, approval, settlement and cancellation segregation.
- Finance manager currently receives broad Finance entity management and journal posting grants. Service-level maker/checker rules exist for selected operations, but there is no complete dividend-specific RBAC matrix.
- The shareholder's own wallet and dividend identity endpoints resolve direct `user_id` only. They do not resolve a legal-entity shareholder through `representative_user_id`; representative context must be a distinct, explicit endpoint/selection flow, never a lookup into the representative's personal wallet.

Required RBAC design: shareholder receives own wallet/statement read only; registrar gets register and ownership workflow permissions; historical dividend preparer, reviewer and approver are separate; tax assessment, dividend calculation, dividend approval, payment execution, wallet posting and audit access are independently scoped. No shareholder gets wallet adjustment, dividend approval, tax override or share-ledger write rights.

### 13.5 Material current-main functional gaps

1. **Paid-up capital:** no canonical capital-tranche/instalment receipt ledger was found. Shareholding entries store quantity, and the Finance subscription-balance aggregate stores an outstanding balance, but neither establishes each verified payment date and fully-paid effective date.
2. **Automatic dividend basis:** current `AnnualDividendDistributionService` accepts only `pro_rata_shares`. It snapshots eligible shares at a record date from the share ledger; it does not calculate capital-days or share-days across the financial year.
3. **Historical regime:** current service requires historical distributions to use `reinvestment_only`; ordinary historical cash/bank settlement is rejected. The separate historical payment lifecycle migration is branch-only. The main service therefore does not yet satisfy 2016–2018 manual historical entry and settlement.
4. **Historical unknown amounts:** the dual-mode branch makes some historical fields nullable, but the base dividend item `gross_amount` remains NOT NULL. A historical record whose gross amount is unknown cannot be faithfully inserted without a fabricated placeholder unless that base constraint is redesigned.
5. **Wallet integration:** Wallet already has one wallet per tenant/shareholder and an append-only ledger. Its current entry/reference contract has no dividend-payable/settlement source type and no proven unique dividend source-event idempotency key. Finance's `dividend.declared` / `dividend.settled` integration events are registered but the posting adapter is inactive.
6. **Reinvestment bypass:** current `DividendReinvestmentService` directly applies dividend entitlement to subscription balances or creates ShareHoldingService subscription/transfer entries and Finance journals. It does not debit the shareholder's Wallet. It must not be represented in the Portal as a wallet purchase.
7. **Reserve:** the distribution service accepts a supplied distributable-profit amount and checks the declared distribution does not exceed it. There is no reserve calculation/policy snapshot in the dividend schema/service; the reserve must be calculated and evidenced before the distributable pool is approved.
8. **Calendar:** distribution dates are parsed as Gregorian dates by Carbon; financial year is a string. There is no explicit Ethiopian-calendar conversion/version or E.C. boundary acceptance contract.
9. **Tax:** recipient-specific assessments and legal-basis references exist, including effective dates. The current service has date-based statutory rate logic and a transition-window fail-closed rule. Historical E.C. records require year-specific source evidence and cannot be bulk-assigned today's tax rule.
10. **Profile photo:** no current-main Person/Shareholder photo relation exists. The branch-only `users.avatar_path` proposal is not an adequate canonical media relationship.
11. **Representative self-service:** `/shareholders/me/dividends` filters direct shareholder `user_id`; `/wallets/me` also resolves direct user linkage. A legal-entity representative cannot use these routes to view the entity's dividend statement or wallet.
12. **Tenant referential integrity:** several Finance/Wallet tables store tenant and related IDs as separate foreign keys. Controllers and services often add explicit tenant predicates, but the database does not consistently enforce composite tenant-consistent foreign keys. A2.3 must map each cross-tenant relation and either add safe composite constraints where possible or prove service-level enforcement with negative MySQL tests.

### 13.6 Existing regression tests and uncovered cases

Current-main Shareholder tests include:
- Feature: `ShareholderRegistryTest`, `ShareHoldingTest`, `CertificateTest`, `TenantIsolationTest`.
- Unit: `ShareholderServiceTest`, `ShareHoldingServiceTest`, `ShareholderImportPreviewServiceTest`, `ShareholderImportReviewPolicyTest`.
- Application feature: `ShareholderImportReviewPersistenceTest`, `ShareholderMigrationDiscoveryTest`, `ShareholderNumberReconciliationTest`, `ShareholderSeedNumberInitializationTest`, and `ShareholderRegisterEvidencePersistenceTest`.

Current-main Finance dividend tests include:
- `DividendCancellationTest`
- `DividendTaxComplianceTest`
- `DividendShareClassWeightTest`
- `DividendLifecycleMySqlRegressionTest`

These cover meaningful existing foundations, but do not establish:
- per-instalment fully-paid capital-days, E.C. calendar boundaries and mid-year transfers;
- historical 2016–2018 manual import, unknown-value preservation, multi-payment settlement and wallet-credit reconciliation;
- statutory reserve calculation and residual allocation;
- dividend wallet source-event idempotency and concurrent retry safety;
- wallet debit → Finance receipt → subscription allotment → paid-up evidence atomic reconciliation;
- existing-share buyer debit/seller settlement and paired ledger entries;
- representative-context dividend/wallet reads;
- shareholder Wallet role seeding and policy/route/permission matrix;
- composite tenant-FK mismatch rejection across all related aggregates.

No App branch has a schema migration/seeder; App branch candidates contain UI work only. Current App main has no dividend Portal route. Dividend UI branches are substantially behind main and need selective component/API-contract port, not wholesale merge.

### 13.7 A2.2 disposition and required design corrections

**Reuse current main:** Shareholder identity and quantity ledger; certificate records; register evidence provenance; Finance dividend distribution/tax/payable/payment/reinvestment aggregates; Wallet aggregate and append-only entries; central permission catalogue; composite domain seeder synchronization; canonical Person and Files services.

**Do not port wholesale:** old `mases_core` branches, duplicate Governance migrations, legacy dividend engine branch, raw `users.avatar_path` photo migration, unreviewed user-role-assignment migration, or stale subscription workflow migrations.

**Required next design corrections before A3:**
1. Define a canonical paid-up capital tranche and instalment evidence model, reusing verified Finance receipts/payment allocation sources where they can prove amount/date; do not create a duplicate cash ledger.
2. Define immutable annual calculation snapshots with explicit E.C. period boundaries, capital-days/share-days, method, class rules, GA resolution, reserve, tax, gross/net and rounding/residual evidence.
3. Define historical 2016–2018 manual entry and payment events, including source evidence, partial settlements, wallet/bank/cash/reinvestment distinction and unknown values.
4. Define a Wallet-owned dividend settlement command/source event, durable idempotency and journal reconciliation. Do not use generic Wallet adjustment or direct Finance writes.
5. Define Wallet-mediated subscription and secondary-transfer settlement with Shareholder ledger posting only after approved financial settlement.
6. Add shareholder own-wallet grants through a reviewed current-main seeder correction; add representative-context read endpoints and policies.
7. Split Finance dividend permissions and enforce preparer/reviewer/approver/poster separation.
8. Define canonical profile photo metadata/reference through Files/Person, with tenant/access controls.
9. Add MySQL contract tests for all cross-domain constraints, idempotency and concurrency before migrations are proposed.



## 14. A2.3 canonical cross-domain design freeze (2026-12-23)

**Disposition:** Proposed canonical design for A3 implementation planning. This freezes domain ownership, logical records, lifecycle invariants, authorization boundaries, API contracts and migration dependency order. It does not authorize implementation or production change. Logical names below must be mapped to existing physical schema during A3 preflight.

### 14.1 Canonical ownership and aggregate boundaries

| Aggregate / record family | Authoritative owner | Responsibility | Must not own |
|---|---|---|---|
| Person, legal identity, contact points, person links | People | Canonical person/legal-entity identity, verified contacts, representation relationships | Share balance, dividend entitlement, wallet balance |
| Media and profile image | Files/Media, referenced by People | File metadata, storage key, visibility, access, lifecycle and audit | Duplicated image binary or arbitrary path on shareholder |
| Shareholder profile and statutory register | Shareholder | Legal shareholder record, register attributes, evidence links, Person/legal-entity link | Cash receipt ledger or dividend amount |
| Share class and ownership ledger | Shareholder | Class terms reference, allotment/transfer/reversal, quantity and effective ownership intervals | Proof of payment unless linked to Finance evidence |
| Subscription and paid-up evidence | Finance | Subscription obligation, receipt allocation, payment evidence, paid-up tranche and fully-paid effective date | Second cash/bank ledger; share ownership |
| GA resolution and policy decision | Governance | Meeting/resolution, approved parameters, evidence, effective dates and authority | Computed balances or financial posting |
| Dividend distribution/calculation/payable/tax | Finance | Distributable pool, reserve assessment, immutable calculation versions, entitlements, tax, payable and journals | Wallet spendable balance or share quantity |
| Wallet and wallet ledger | Wallet | Wallet ownership, available/reserved balance, append-only credits/debits/reversals and idempotent settlement inbox | Dividend eligibility, tax calculation, share allotment |
| Cross-domain delivery | Owning domain + outbox/inbox | Durable source event, idempotency, retries, correlation and reconciliation | Direct cross-domain table mutation |

**Canonical identity key:** Domain records are tenant-scoped and reference canonical Person/legal entity through the People domain-link contract. Shareholder identity is a legal registry identity. A legal-entity shareholder may have authorized representatives; a representative is an actor, not the shareholder or wallet owner.

**No duplicate ledgers:** Finance receipt/payment records remain evidence of money received; Wallet entries remain evidence of wallet movements; ShareHoldingEntry remains evidence of share quantity/ownership movements. Cross-domain records store immutable references and reconciliation status, not copied balances.

**Effective dating:** Ownership, paid-up tranche, policy, tax and representation relationships carry effective-from and optional effective-to instants, source timezone and provenance. Corrections use linked reversal/replacement or a new version, never mutation of posted history.

### 14.2 Canonical logical data model

The following is the minimum logical model. It is conceptual until mapped against current-main models and migrations.

#### A. Capital obligation and paid-up evidence — Finance-owned

1. **CapitalSubscription:** tenant, shareholder, share class, subscription/allotment reference, approved quantity, unit price, subscribed amount, currency, approval state, effective date, Governance decision and Shareholder ownership-event reference.
2. **CapitalInstalment:** subscription, sequence, amount due, due date and status. This is an obligation schedule, not payment proof.
3. **CapitalReceiptAllocation:** existing posted Finance receipt/payment-allocation reference, subscription/instalment, allocated amount, actual cleared/received date, reversal reference, evidence and posting status. The receipt remains in the canonical Finance receipt ledger.
4. **PaidUpCapitalTranche:** tenant, shareholder, class, subscription, capital amount, eligible share quantity, fully-paid effective instant, ownership interval, evidence status and provenance. A tranche becomes eligible only when verified receipt allocations meet its approved paid-up amount and settlement conditions.
5. **CapitalEvidenceDecision:** submit/review/approve/reject decision, actor, timestamp, reason and immutable evidence digest. Maker cannot approve own evidence where separation is required.

Partial instalments remain receipt allocations but do not make the full subscription paid. Proportional paid-up shares are permitted only where legal terms and an approved rule explicitly support them. Refunds, reversals, chargebacks and forfeitures create linked compensating evidence and affect only a new unapproved calculation version.

#### B. Ownership and share movements — Shareholder-owned

Reuse existing Shareholder, ShareHolding and append-only ShareHoldingEntry structures. Allotment/transfer entries carry Finance subscription/settlement references where relevant, a common operation/correlation ID, class, quantity, effective instant and paired source entry for transfers.

- **Primary allotment:** requires approved subscription and verified Finance settlement/paid-up evidence before ownership ledger posting. Part-paid allotment requires explicit legal and approved workflow support; unpaid amount remains visible and excluded from fully-paid dividend basis.
- **Secondary transfer:** seller transfer-out and buyer transfer-in share transfer ID, quantity, class, effective instant and approval evidence. It changes ownership, not company paid-up capital. Buyer debit and seller settlement are Finance/Wallet events, not new subscription receipts.
- **Reversal:** linked compensating entries; no deletion or in-place edit of posted ledger entries.

#### C. Dividend decision, calculation and payable — Finance-owned

1. **DividendDistribution:** tenant, E.C. financial-year label plus canonical start/end instants, status, class scope, distributable pool, currency, method, GA resolution, policy version and approval state.
2. **DividendPolicySnapshot:** immutable method, capital-days/share-days basis, rate or per-share amount or fixed pool, class weights/preferences, eligibility rule, date convention, precision, rounding/residual policy, formula version and source decision.
3. **DividendCalculationRun:** distribution, monotonic version, input cutoff, source watermarks, calendar-conversion version, formula version, actor, status, input digest and reproducibility metadata.
4. **DividendCalculationItem:** shareholder, class, eligible interval segments, paid-up capital/share-day totals, unrounded and rounded gross, tax references, deductions, net payable and explanation/evidence digest. Unknown historical facts remain NULL with explicit unknown/unverified reason; zero is not a substitute for unknown.
5. **DividendPayable:** approved entitlement and outstanding amount, currency, shareholder, distribution/calculation version, due date, status and accounting obligation/journal reference. A payable is not a Wallet credit.
6. **DividendSettlement:** payable, method (cash, bank, wallet, reinvestment), amount, currency, actual settlement date, external reference, Wallet source-event ID where relevant, journal reference, status and reversal link. Multiple partial settlements are supported; settled total cannot exceed approved payable after approved adjustments.
7. **DividendAdjustment:** append-only approved adjustment, reason, evidence, prior/new values and authorizer.

Historical 2016–2018 uses the same distribution/payable/settlement envelope but allows nullable gross, tax and net components when source evidence does not establish them. Each amount has separate provenance/verification status. Historical cash, bank, wallet and reinvestment are distinct settlement methods.

#### D. Reserve and tax — Finance-owned, Governance decision referenced

- **ReserveAssessmentSnapshot:** financial year, opening reserve, approved basis, effective statutory/company-articles policy version, percentage/target/cap, calculation, source financial statements, approval and resulting distributable pool.
- **TaxAssessmentSnapshot:** shareholder classification, jurisdiction, effective date, tax basis, statutory source/legal reference, rate, exemption evidence, gross base, tax amount, reviewer and remittance reference.
- Company reserve is applied before the distributable dividend pool. Shareholder tax is applied to gross entitlement after allocation. Neither is deducted twice.
- The previously discussed reserve target of up to 20% of share capital remains a configurable candidate only, pending applicable law, company articles and GA confirmation. No tax rate or historical reserve rule is frozen here.

#### E. Wallet source-event and settlement — Wallet-owned

1. **WalletSettlementInbox:** unique tenant + source system + source event/idempotency key, payload hash, event type, wallet owner, amount/currency, state, received time, attempts, last error and correlation ID.
2. **WalletLedgerEntry:** existing append-only ledger, extended only after entry-type/reference compatibility review; source event, approved settlement, idempotency key and Finance journal linkage must be queryable.
3. **WalletSettlementReceipt:** durable Wallet result referencing the created ledger entry and accepted source payload hash.

Idempotency semantics:
- same tenant/key + same payload hash: return original result without another ledger entry;
- same tenant/key + different payload hash: reject as conflict and audit;
- concurrent same-key requests: one durable winner; all others resolve to that result;
- transient failure: retry same key; never generate a new key for the same business settlement;
- reversal: new linked reversal event, never delete or mutate the original entry.

Only an approved Finance payable settlement may request a dividend Wallet credit. Wallet verifies owner/tenant, allowed source type, amount/currency, authorization and idempotency. Finance never inserts or updates Wallet rows. Finance consumes the Wallet result for reconciliation.

#### F. Legal-entity representation and profile media

A legal-entity shareholder wallet is owned by the legal entity's shareholder account, never the representative's personal wallet. Representative context is explicit, selected from currently effective approved relationships, tenant-scoped and audited. Each request authorizes both actor and represented shareholder.

Profile image is a canonical Files/Media object referenced through People/person profile. Shareholder may expose an approved display reference but does not own the binary or arbitrary path. File access enforces tenant, visibility, consent/policy and lifecycle.

### 14.3 Dividend calculation and temporal contract

The immutable approved policy snapshot selects one method per class unless the GA resolution explicitly defines a hybrid and its order:

- **Capital-days:** sum of verified eligible fully-paid capital × eligible calendar days.
- **Share-days:** sum of verified eligible fully-paid shares × eligible calendar days.
- **Rate on capital:** approved effective-dated annual rate on time-weighted fully-paid capital, only where class terms and GA/legal basis authorize it.
- **Per-share:** approved amount per eligible fully-paid share with explicit temporal weighting/record-date policy.
- **Fixed pool:** GA-approved class pool allocated by capital-days or share-days, with class preferences applied first.

Use half-open intervals [start, end): financial-year start included and next-year start excluded. Convert E.C. year/month/day to canonical Gregorian instants using a versioned, tested Ethiopian-calendar conversion service/library. Preserve original E.C. labels and source dates. Interpret source dates in the approved tenant business timezone, persist UTC instants and conversion version. Derive actual financial-year day count; never hardcode 365.

For each tranche, eligible interval is the intersection of financial year, paid-up interval, legal ownership interval, class/policy interval and GA-approved eligibility constraints. Mid-year receipt enters only from verified fully-paid effective instant; a transfer partitions ownership intervals with no overlap. Snapshot every segment and source evidence. Use decimal/fixed-point arithmetic only. Rounding and residual allocation are explicit, deterministic and reconcile to the approved pool. Recalculation creates a new version; approval binds to one immutable version and digest.

A2.3 does not select the method, rate, record-date rule, reserve percentage or tax rate for any specific year. Those remain policy/legal/GA evidence gates.

### 14.4 Authorization matrix — proposed permission contract

Permission names are proposed stable identifiers. Implementation must check the central PermissionCatalogue for collisions and align naming conventions. Role membership alone is insufficient: tenant scope, ownership/representation, resource state and maker-checker rules are also enforced.

| Capability / proposed permission | Shareholder | Representative | Registrar | Finance preparer | Finance reviewer | Finance approver | Wallet poster/service | Auditor |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| Own profile/holdings/certificates read: existing own-record permissions | Own | Represented only | Scoped | No | No | No | No | Read-only |
| Own wallet/statement read: wallet.view_own, wallet.statement.view_own | Own | Represented only | No | No | No | No | No | Read-only |
| Register read/manage: shareholder.register.view/manage | No | No | Yes | No | Assigned review | No | No | Read-only |
| Register evidence submit/review/verify | No | No | Submit/review split | No | Assigned | Delegated verify | No | Read-only |
| Subscription prepare/review/approve: finance.subscription.* | No | No | No | Prepare | Review | Approve | No | Read-only |
| Paid-up evidence submit/review/approve: finance.capital_evidence.* | No | No | No | Submit | Review | Approve | No | Read-only |
| Historical dividend prepare/review | No | No | No | Prepare | Review | No | No | Read-only |
| Dividend calculation: finance.dividend.calculate | No | No | No | Prepare | Review | No | No | Read-only |
| Tax assess/review: finance.dividend.tax.* | No | No | No | Assess | Review | Delegated exception only | No | Read-only |
| Dividend approve: finance.dividend.approve | No | No | No | No | No | Yes | No | Read-only |
| Settlement prepare/review/authorize: finance.dividend.settlement.* | No | No | No | Prepare | Review | Authorize | No | Read-only |
| Request Wallet settlement: finance.dividend.wallet.request | No | No | No | No | No | Authorized Finance only | Accept validated event | Read-only |
| Wallet source event post/reverse: wallet.source_event.* | No | No | No | No | No | No | Yes, service identity | Read-only |
| Allotment/transfer approve and post: shareholding.* | No | No | Authorized registrar workflow | No | Review | Delegated legal/GA authority | No | Read-only |
| Audit trail: audit.read | No | No | Scoped | Scoped | Scoped | Scoped | Service logs | Yes |

**Mandatory separation:** historical preparer or calculation preparer cannot be sole reviewer and approver. Settlement authorization is distinct from Wallet posting. Wallet service cannot approve Finance entitlement. Auditor is read-only. Super-admin/platform-admin does not bypass tenant, representation, maker-checker or audit controls. Shareholder/representative grants are read-only; never grant wallet adjustment, tax override, dividend approval, register verification or share-ledger write.

**Current-main remediation:** grant own-wallet and own-statement read permissions (exact canonical IDs to be confirmed) to shareholder role via Wallet's domain-prefix composite seeder, preserving other domain grants. Add policy and route tests. This is a design decision, not a seeder change.

### 14.5 API contracts — versioned logical contract, implementation pending

All endpoints are authenticated, tenant-scoped and policy-authorized. Mutations require an idempotency key and optimistic version/ETag where relevant. Money is returned as decimal strings plus currency. No API accepts a client-supplied authoritative balance.

**Shareholder self-service**
- GET /api/v1/shareholders/me — directly linked shareholder profile.
- GET /api/v1/shareholders/me/holdings — own holdings and effective ownership summary.
- GET /api/v1/shareholders/me/dividends — own statements, payable/settlement breakdown and source status.
- GET /api/v1/wallets/me and GET /api/v1/wallets/me/statement — own wallet and ledger statement.
- GET /api/v1/representation-contexts — active approved legal-entity contexts for authenticated actor.
- GET /api/v1/representation-contexts/{shareholderId}/dividends and /wallet — explicit represented-entity context; requires active representation, scope, purpose and audit. Never infer representative's personal wallet.

**Registrar and capital evidence**
- POST /api/v1/shareholders/{id}/capital-subscriptions — prepare subscription linked to approved allotment/terms.
- POST /api/v1/capital-subscriptions/{id}/instalments — schedule/record amount due; not a receipt.
- POST /api/v1/capital-subscriptions/{id}/receipt-allocations — link an existing posted Finance receipt/payment allocation; cannot create a second cash receipt.
- POST /api/v1/paid-up-capital-evidence/{id}/submit, /review, /approve — controlled lifecycle with distinct actors.
- POST /api/v1/share-transfers and POST /api/v1/share-transfers/{id}/approve — transfer request/approval; settlement and paired ownership entries are separate transitions.

**Finance dividends**
- POST /api/v1/dividend-distributions — prepare distribution and bind Governance resolution reference.
- PUT /api/v1/dividend-distributions/{id}/policy — set draft class/method parameters; immutable once calculation starts or approval occurs.
- POST /api/v1/dividend-distributions/{id}/reserve-assessments — attach reserve snapshot and evidence.
- POST /api/v1/dividend-distributions/{id}/calculate — create immutable calculation version; return run ID, version, digest and exceptions.
- GET /api/v1/dividend-distributions/{id}/calculations/{version} — inspect inputs, segments, totals and explanation.
- POST /api/v1/dividend-distributions/{id}/calculations/{version}/review and /approve — separate review and approval.
- POST /api/v1/dividend-payables/{id}/settlements — prepare cash/bank/wallet/reinvestment settlement; wallet method emits authorized Wallet source event, not a direct table write.
- POST /api/v1/dividend-payables/{id}/adjustments — propose linked adjustment with separate review/approval.
- GET /api/v1/dividend-reconciliation/{distributionId} — payable ↔ settlement ↔ Wallet ledger ↔ journal reconciliation.

**Wallet-owned internal source-event interface**
- POST /internal/v1/wallets/{walletId}/source-events — accept source_system, source_event_id, idempotency_key, payload_hash, event_type, amount, currency, owner_reference, finance_payable_reference, correlation_id and verified authorization context.
- GET /internal/v1/wallet-source-events/{sourceEventId} — retrieve durable result/status.
- POST /internal/v1/wallet-source-events/{sourceEventId}/reversals — linked reversal under independent authorization.

This interface is service-to-service, not a Portal endpoint. Reject unsupported event types and mismatched tenant/owner/payable/currency/amount. Same key/same payload returns original result; same key/different payload returns conflict. Finance consumes the Wallet result; Wallet never calculates entitlement or tax.

**Common response contract:** 403 for missing permission or invalid representation authority without disclosing cross-tenant existence; 404 for absent/out-of-scope resources; 409 for idempotency payload conflict, stale version, invalid transition, duplicate transfer pair or finalized distribution; 422 for missing evidence, invalid E.C. date, unpaid capital, tax-policy gap or pool mismatch. 202 only when a source event is durably queued but not posted, with event ID/state. Errors carry stable machine code, correlation ID and safe field details.

### 14.6 Lifecycle/state contracts

- **Capital evidence:** draft → submitted → under_review → approved/rejected → reconciled. Approval requires receipt allocation and evidence checks. Post-approval correction is linked reversal/new evidence version.
- **Dividend distribution:** draft → policy_locked → reserve_verified → calculated → under_review → approved → payable_posted → partially_settled/settled. Rejected/cancelled states retain history and linked reversals. New calculation invalidates prior review/approval.
- **Dividend settlement:** prepared → authorized → submitted_to_wallet/submitted_to_bank → posted/failed/reversed. Wallet is posted only after durable Wallet ledger result. Retry uses same key.
- **Subscription:** proposed → approved → payment_pending → partially_paid/fully_paid → allotment_authorized → allotted → reconciled. Fully-paid instant derives from verified receipt allocations and approved settlement rules, not user-entered dates alone.
- **Secondary transfer:** proposed → ownership_verified → approved → buyer_funds_reserved → seller_settled → paired_ownership_posted → reconciled. No ownership change before settlement conditions and approvals; failure remains pending/reconcilable.

### 14.7 Tenant integrity, concurrency and audit

- Every cross-domain FK must be tenant-consistent. Prefer composite unique parent keys and composite FKs where MySQL schema/data permit. Otherwise enforce tenant equality transactionally and prove it with negative MySQL tests; document each exception.
- Tenant ID is part of all unique idempotency keys, source references and business uniqueness constraints.
- Use row locks or atomic unique constraints for settlement, transfer pairing and payable updates. Retries must not double-credit, debit, settle or post shares.
- Persist outbox/inbox in the same local transaction as owning-domain transition. Delivery is at-least-once with idempotent consumers; do not claim distributed ACID.
- Correlation ID links Finance, Wallet and Shareholder records; causation/source-event ID distinguishes original and reversal.
- Audit actor/service identity, represented shareholder context, tenant, before/after state, payload hash, evidence digest, reason, timestamp and approval chain. Never log secrets or full sensitive identity documents.
- Posted financial/ownership events are never physically deleted.

### 14.8 Migration dependency and execution order — A3 plan only

Dependency-first and additive. Every package requires exact-baseline schema inspection, duplicate-object detection, data preconditions, recovery design, MySQL clean-install and upgrade-path tests, tenant-integrity tests and explicit owner approval. This plan is not permission to execute migrations.

| Order | Package | Dependencies | Scope / constraints | Exit gate |
|---:|---|---|---|---|
| M0 | Read-only baseline preflight | A2.3 | Reconfirm exact API SHA; inventory migrations/tables/FKs/indexes/seeders; detect collisions and data preconditions | Signed schema map; zero unclassified collisions |
| M1 | Identity/media links | Existing People + Files | Add only missing canonical Person/legal-entity/representative/media relations; tenant-safe refs | Identity uniqueness, representative and file access tests |
| M2 | Subscription/paid-up evidence | M1 + Finance receipts + Shareholder ownership | Subscription obligation, instalment schedule, receipt allocation refs, tranche and fully-paid evidence; no cash ledger | Receipt reconciliation, partial payment and reversal tests |
| M3 | Governance resolution binding | Governance + M2 | Bind GA resolution and approved distribution terms; add metadata only if absent | Authority, effective date, resolution evidence and tenant tests |
| M4 | Dividend calculation/version snapshots | M2 + M3 + existing Finance dividend tables | Method/version snapshot, E.C. period, eligible segments, reserve snapshot, nullable historical unknown support | Deterministic calculation, calendar, reserve, tax and reproducibility tests |
| M5 | Historical settlement lifecycle | M4 + existing Finance payable/payment structures | Historical source facts, unknown/provenance, partial settlement/adjustment, cash/bank/reinvestment | Historical import, duplicate and partial settlement tests |
| M6 | Wallet source-event/idempotency | Existing Wallet + M5 | Durable inbox/unique key, dividend source type, ledger/result/reversal linkage | Retry, conflict, concurrency, reversal and journal reconciliation |
| M7 | Subscription and transfer orchestration | M2 + M6 + Shareholder ledger | Wallet funding, Finance receipt, allotment/paid-up evidence; buyer/seller settlement and paired transfer refs | No double shares/capital; retry/compensation tests |
| M8 | Permission/policy/seeder | M1–M7 | Dividend least privilege, shareholder own-wallet grants, representation policies, maker-checker/service identities | Full role × permission × resource-state × tenant matrix |
| M9 | Read models/API/Portal | M1–M8 | Versioned endpoints, reconciliation views, statements and UI routes | API, authorization, reconciliation and frontend tests |
| M10 | Backfill/reconciliation tooling | M1–M9 | Dry-run mappings, evidence-based import and exception report; no guessed dates/amounts | Owner-approved mapping, counts, checksums and reversible batch plan |
| M11 | Deployment readiness, not deployment | All gates | Exact-SHA CI, clean install, upgrade simulation, artifacts, security and rollback evidence | Separate explicit owner deployment authorization |

M2 must reference existing Finance receipts, not create a cash ledger. M4 must not calculate from current holdings alone. M6 must not use generic Wallet adjustment. M7 must not post ownership before required settlement/approval. M8 may be staged for tests but grants must not be applied before corresponding policies exist. M10 is not a live backfill.

**Migration engineering rules:** additive changes first; read-only orphan/collision query before new unique/composite FK; bounded idempotent backfills with validation; never drop/rewrite historical financial or ownership facts. No destructive down migration against populated ledgers. Seeders use domain-prefix composite synchronization and never wipe unrelated grants.

### 14.9 A3 implementation gates and unresolved owner decisions

A3 starts only after contract acceptance and explicit decisions are recorded:

1. Applicable dividend method per E.C. year and share class, supported by GA resolution.
2. Exact E.C. financial-year boundaries, conversion source/version, timezone and interval convention.
3. Reserve percentage/target/cap per year and legal/company-articles basis; confirm or reject candidate up-to-20%-of-share-capital policy.
4. Tax rates, exemptions and shareholder classifications per year with authoritative legal references and remittance process.
5. Treatment of part-paid shares, proportional paid-up tranches, unpaid calls, refunds, forfeitures, bonus shares and disputed ownership.
6. Historical 2016–2018 evidence standard, unknown-value handling, approver authority and available source records.
7. Legal-entity Wallet ownership, signatory/representative rules and supported settlement methods.
8. Secondary transfer settlement, seller payout, fees/tax and legal completion criteria.
9. Exact canonical permission identifiers and role assignment after catalogue collision check.
10. Physical migration mapping and tenant composite-FK feasibility after baseline schema/data preflight.

**A2.3 acceptance checklist:** domain ownership/no-duplicate-ledger rules accepted; logical model accepted; permission matrix accepted; API/error/idempotency contracts accepted; migration dependency/order accepted; unresolved legal/accounting decisions assigned and not silently defaulted.

**A2.3 status:** design package drafted, not owner-approved. No source implementation, migration, seeder, live database operation, CI workflow, merge or deployment is authorized by this document.


## 15. A2.3 owner review and policy decision register (2026-12-23)

**Owner disposition:** The owner has directed review and acceptance of A2.3 and authorized A3 to begin with M0 read-only schema preflight only. Accordingly, the cross-domain architecture, aggregate ownership, API boundaries, proposed least-privilege model and dependency-first migration strategy in §14 are **ACCEPTED AS THE A3 DESIGN BASELINE**, subject to the controlling policy resolutions and legal/accounting holds below. Acceptance is not authorization to implement, run migrations, backfill, post dividends, alter Wallet balances, merge or deploy.

### 15.1 Company-source decisions now resolved

The Library source `የማሌ ዓርና አክስዩን ማኅበር መተዳደሪያ ደንብና መመሥረቻ ጽሑፍ.docx` is the recovered company founding/governance source. It includes the bylaws and memorandum/founding provisions. The original signed/stamped source remains controlling if any transcription/OCR wording differs.

| Decision | Accepted design disposition | Source / qualification |
|---|---|---|
| Accounting year | Ethiopian Calendar Hamle 1 through Sene 30 | Company source, Article 8. Preserve E.C. label and canonical Gregorian instants. |
| Profit basis | Dividends only from net profits in an approved balance sheet, after the specified deductions, prior losses and approved reserves | Company source, Articles 9.1–9.3; Commercial Code Arts. 432 and 438. No dividend from unapproved or unsupported profit. |
| Distribution basis | Default allocation is proportional to paid-up share capital, not subscribed-but-unpaid capital | Company source, Article 9.4(b). Use an eligibility/record-date snapshot explicitly approved by the GA for each distribution. |
| Distribution authority | GA resolution controls whether to distribute, the distribution/payment method and payment date. Board/CEO actions are subordinate and cannot substitute for GA authority. | Company source, Articles 11 and 12; Commercial Code Art. 438. The payment date must comply with the statutory four-month limit. |
| Transfer validity | Share transfers are permitted under the Commercial Code; they have no effect against the company until entered in the shareholder register. | Company source, Article 6.3. Record effective registration time and evidence. |
| Historical data treatment | 2016–2018 E.C. dividends are manually entered per shareholder from source evidence; do not reconstruct or recalculate unknown historic amounts. Preserve actual payment method/date and provenance. | Explicit owner direction carried forward from prior project decisions. |
| Automated period | From 2019 E.C. onward, the system may calculate and allocate distributions automatically, but only using the GA-approved method and record date for each distribution. | Owner direction, constrained by Article 9.4 and Commercial Code Art. 438. |
| E.C. processing | E.C.-first business dates, Hamle–Sene financial-year boundaries, `Africa/Addis_Ababa` interpretation and versioned conversion to UTC instants. | Company Article 8 plus owner platform convention. Calendar library/version must pass boundary tests before calculation use. |
| Wallet-funded share subscription | If a shareholder elects to use an existing dividend Wallet credit to subscribe for new shares, record a Wallet debit, Finance receipt/allocation and then approved Shareholder allotment with one correlation chain. | Owner's prior workflow direction. Wallet debit alone does not create shares. |

### 15.2 Dividend method conflict: paid-up capital vs. capital-days

The company source's Article 9.4(b) says the residual profit is distributed in proportion to **paid-up share capital**. The Commercial Code Art. 436 points distribution to the memorandum after the statutory legal reserve, and Art. 438 gives the GA authority to decide the distribution method and payment date.

Therefore the system's **default** method is pro-rata paid-up capital at the GA-approved eligibility/record date. The earlier proposed universal capital-days/share-days default is rejected as unsupported by the current company-source clause.

The owner's previously requested days-held/fully-paid model is preserved as a supported **alternative calculation method**, not the default. It may be selected for a particular distribution only where the GA resolution expressly authorizes the time-weighted method and its eligibility/period rules, and legal review confirms consistency with the governing memorandum and law. Until then, no time-weighted calculation is to be used for a posted entitlement.

The calculation model must distinguish subscribed capital, paid-up capital, paid-up share quantity and the date evidence became effective. A payment timestamp is not automatically the legal effective date if settlement/clearance or evidence approval occurred later.

### 15.3 Reserve rule: company clause and statutory classification hold

Company Article 9.4(a) states that 5% of annual net profit is retained each year until the reserve reaches 20% of total capital. Commercial Code Art. 434 states 5% of net profit is transferred to the legal reserve until that legal reserve reaches 5% of company capital, and Art. 436 requires transfer to the statutory legal reserve before distribution.

These provisions create a classification/interpretation question: whether the company's 20% clause validly extends the legal reserve or should be implemented as a statutory legal reserve plus a supplementary/company reserve. The system must not silently label the entire 20% as statutory legal reserve without legal confirmation.

**Interim accounting design (no policy invention):**
1. Model statutory legal reserve and company/additional reserve as distinct reserve categories and retain source clause, policy version, opening balance and movement history.
2. Apply one annual 5%-of-net-profit allocation, not two stacked 5% deductions for the same profit.
3. Ensure the statutory legal-reserve balance meets the Commercial Code 5%-of-capital floor; if it falls below that floor, record the required restoration.
4. Track the company Article 9.4 20%-of-total-capital target separately. Do not classify the excess above the statutory threshold or release it for distribution until Ethiopian corporate counsel confirms the correct legal treatment and any required GA resolution.
5. Reserve calculation must precede the dividend pool and must reconcile to approved financial statements.

**Hold:** Legal counsel/Finance must confirm the 20% clause's legal classification, the exact capital denominator (authorized/total vs. subscribed/paid-up), and treatment of opening balances/shortfalls. The 20% target is a company-source obligation to be preserved in the model, not a permission to invent the accounting classification.

### 15.4 Tax rules: effective-date schedule, not a single hardcoded rate

- Under Income Tax Proclamation 979/2016, the Ministry of Revenue technical notes state a 10% gross dividend tax for resident recipients and specified non-resident permanent-establishment cases.
- Income Tax Amendment Proclamation 1395/2025 replaces the dividend provision with a 15% rate, effective 8 July 2025 for the relevant amendment provisions. The amended provision includes a group-company exception with its own definition/conditions.
- Tax is assessed against the legally relevant derivation/receipt event and the recipient's legal type, residency, permanent-establishment/group status and exemption evidence. Do not apply the current 15% rate retrospectively to older receipts or assume every shareholder is an individual.

**Accepted implementation rule:** store effective-dated tax rules and source/legal references; the calculation run snapshots the rule version and shareholder classification. For a resident individual dividend derived under the pre-amendment rule, 10% is the historical statutory starting point; for a dividend derived under the amended rule, 15% is the starting point, subject to applicable exemptions and recipient facts. Any special, non-resident, corporate/group or disputed case is fail-closed for Finance/tax review. Final per-year tax mapping requires Finance/tax counsel validation before any distribution is approved or posted.

### 15.5 Governance and source-document limits

- Prior project context identifies GA Resolution 0001/2019 dated ጥቅምት 26/2019 and the 7th GA on ነሐሴ 01/2018. The resolution's signed text and dividend-specific decision were not located in the retrieved source set. Its date/number alone does not prove that a dividend method, record date, reserve exception or payment date was approved.
- The company source gives the annual financial-year period and profit allocation basis, but does not itself establish a historical distribution for each year.
- A GA resolution must be attached to every distribution, with resolution date, exact approved method, eligibility/record date, amount/pool, class scope, payment method and due date. The system rejects a distribution without this authority.
- Commercial Code Art. 438 requires the GA to fix the payment method and date and limits payment date to no later than four months after the distribution resolution. A payment schedule beyond that limit requires legal review, not a software override.
- The company source Article 6.3 confirms registration is the operative transfer event. It does not establish a universal wallet-only settlement rule. Secondary transfers may reference independently verified permitted settlement evidence; Wallet settlement is used only when the parties actually choose the ARNA Wallet channel. Primary subscription funded from Wallet follows §15.1.

### 15.6 Decisions still reserved to legal/Finance/GA evidence

These are not technical defaults and are not fabricated here:
1. Whether Article 9.4's 20% reserve is a legally valid extension of legal reserve or supplementary reserve; denominator and opening-balance treatment.
2. Per-distribution GA-approved method/record date; whether any specific year/class uses time-weighted paid-up capital rather than the Article 9.4(b) default.
3. Signed text and operative scope of Resolution 0001/2019 and any other dividend-specific GA resolutions.
4. Tax treatment for corporate/group, non-resident, permanent-establishment, exempt, deceased/estate and other special recipient categories by effective date.
5. Historic 2016–2018 per-shareholder source amounts, receipt dates, tax deductions and settlement proof; no source data is assumed to exist merely because the import workflow is designed.
6. Secondary transfer pre-emption/approval/price/fees/tax details not settled by Article 6.3 alone.
7. Final legal-entity signatory and representative authorization evidence for wallet access and payment instructions.
8. Final physical permission identifiers after catalogue collision and role assignment review.

### 15.7 M0 read-only schema preflight — initial source-level result

**Baseline re-confirmed:** API `main` remains `e48bde4c4f753191f79aa82d6b14ab10bce0d3e6` (latest commit returned by repository commit search). No newer main commit was found. The commit itself changes only two progress-documentation files.

**Exact source inventory at that SHA:**
- 146 PHP migration files across the repository's production/test migration paths: 66 in `database/migrations`, 27 Finance, 25 Governance production, 1 Governance test fixture, 9 Loan, 7 Shareholder, 6 Wallet, 4 Calendar, and 1 Policy.
- No duplicate migration basenames were found.
- Nine timestamp groups contain more than one distinct migration filename. These are not filename collisions, but their lexical execution order and dependency assumptions must be checked during clean-install validation.
- Domain seeder files remain separated by domain. Existing Wallet and Shareholder role/permission seeders must preserve domain-prefix composite synchronization.

**Read-only schema observations from exact migration source:**
- Finance dividend distributions already store financial-year label, GA resolution reference/date, declared date, record date, payment due date, declared pool, allocation method, withholding rate and snapshot digest. Distribution items store eligible share quantity, gross, withholding and net; historical support adds source category/reference/reason.
- The current dividend item schema requires gross/withholding/net amounts and does not by itself preserve unknown historical amounts as NULL. Historical support is metadata-only; it does not resolve the nullable-amount gap.
- Current Wallet entry schema defines only obligation-recorded, payment-received, adjustment and reversal entry types. There is no dedicated dividend source-event/idempotency contract in this baseline.
- Finance's ledger foundation demonstrates tenant-consistent composite foreign keys for selected ledger aggregates, but dividend distribution items and other cross-domain links use independent foreign keys and require tenant-mismatch review.
- People has a canonical person record and person-document links. No canonical profile-image relation was established by the inspected source migrations.
- Governance meeting/attendance records exist, but this source inspection did not locate a dedicated dividend-resolution aggregate proving the historic resolution's contents.

**M0 boundary:** This is repository-source inspection only. No live database connection or read-only database metadata snapshot was available in this session. Therefore applied migration history, deployed schema drift, live orphan rows, existing index collisions and production data preconditions remain unverified. No database query, migration, seed, backfill or write was executed.

**M0 status:** Source-level preflight completed; live-schema/data preflight blocked pending an authorized read-only database metadata channel. Continue with source-level dependency mapping and produce a query-only inspection plan; do not connect to or mutate production by guessing credentials or host.

### 15.8 A2.3 acceptance and A3 entry gate

**Accepted:** §14 architecture baseline, with §15.1–§15.7 as controlling policy clarifications and limitations. The Article 9.4(b) paid-up-capital record-date method supersedes the prior unqualified time-weighted default. The reserve categories are separated pending legal classification. Tax is effective-dated. The GA resolution is mandatory per distribution.

**A3 authorized next activity:** M0 read-only schema preflight only. M0 may inspect repository migration source, migration ordering, schema declarations, seeders, table/FK/index definitions and prepare read-only SQL metadata/orphan/collision queries. It must not execute migrations, seeders, backfills, data repair or any production write. No later M1–M11 implementation package is authorized by this acceptance.


### 15.9 M0 source migration discovery and dependency-order review

A recursive tree inspection at API SHA `e48bde4c4f753191f79aa82d6b14ab10bce0d3e6` enumerated 146 actual PHP migration files:

| Migration path | Count |
|---|---:|
| `database/migrations` | 66 |
| Finance domain | 27 |
| Governance domain (production) | 25 |
| Governance test-only fixture | 1 |
| Loan domain | 9 |
| Shareholder domain | 7 |
| Wallet domain | 6 |
| Calendar core | 4 |
| Policy domain | 1 |
| **Total** | **146** |

The same source tree contains 47 PHP seeder files: Documents 2, Finance 4, Governance 7, Loan 4, Shareholder 3, Wallet 2, and platform/database seeders 25.

**Migration discovery checks:**
- No duplicate migration basenames exist across the 146 migration files.
- Nine timestamp groups contain multiple different filenames. Same timestamp is not itself a collision because the basenames differ; Laravel's discovered migration ordering must still be checked for dependency correctness. The groups are:
  - `2026_10_28_000001`: create person document links / enforce active person-domain uniqueness.
  - `2026_11_01_000001`: create calendar core / create communication announcements.
  - `2026_11_12_000004`: create Finance inbox events / rekey calendar recurring reminders.
  - `2026_11_27_000001`: create Governance election source snapshots / create calendar appointment reschedule proposals.
  - `2026_11_22_000001`: corporate-site updated_by / auth device sessions / document evidence capture intents.
  - `2026_12_10_000001`: file workspace features / user preferences.
  - `2026_12_12_000001`: platform integrations / tenant monitoring and delivery.
  - `2026_12_12_000002`: monitoring execution leases / platform provider adapters and health checks.
  - `2026_12_12_000003`: platform integration webhooks / monitoring history immutability.
- The existing `ShareholderMigrationDiscoveryTest` verifies that the Shareholder provider registers its domain migration path and that the business-number migration is discovered once and ordered after its prerequisite. It does not provide a full Finance/Wallet/Governance cross-domain migration-order test.
- Finance, Governance, Shareholder and Wallet service providers declare domain migration loading from their `Database/Migrations` directories when enabled. A3 must preserve those provider boundaries and avoid a second migration authority.

**M0 order risks to carry forward:**
1. Add a cross-domain migration-discovery test that enumerates all enabled domain paths, asserts each migration basename is unique, and verifies prerequisites in the combined Laravel migration order.
2. For every same-timestamp group, explicitly prove whether the lexical order is safe; do not rename or retimestamp existing migrations during M0.
3. Confirm that the Governance test-only fixture is never loaded in production migration paths.
4. Validate that the Finance dividend base migration's payable FK prerequisite is registered before its use in a clean-install run.
5. Validate the Finance outbox/inbox and Wallet migration/provider activation order before any future cross-domain event integration.
6. Verify migration provider enabled/disabled behavior and the exact `migrate:status`/migration repository result on a non-production clean-install environment before any A3 migration package is proposed.

**M0 completion definition:** repository source inventory, migration basename/timestamp analysis and provider/discovery review are complete. The live-schema portion remains blocked until an authorized read-only metadata source is available; no applied migration state, live schema drift, orphan rows, duplicate data or production indexes have been asserted.
