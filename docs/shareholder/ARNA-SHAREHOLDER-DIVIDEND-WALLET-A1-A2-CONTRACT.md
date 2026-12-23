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

