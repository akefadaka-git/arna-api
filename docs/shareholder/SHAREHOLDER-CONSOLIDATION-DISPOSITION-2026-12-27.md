# Shareholder consolidation disposition — 2026-12-27

**Status:** design and path-level reconciliation record; not an implementation or release approval.  
**API main observed:** `39b465f3d544d0ba38572b6e9b0d033a1c0acb63`  
**App main observed:** `a1bcafe76d179f5d13278017b9603952f97cc285`  
**API policy-v2 candidate:** PR #424, `524bc719d36d4c4dc01bc2f4c46bef939be29213`  
**API shareholder A3.2 donor:** PR #417, `532d5b2bfe09e085c9215650a2ba8ac019da249b`  
**App shareholder integration candidate:** PR #289, `3153ccfc8b604b14b065bafac494c299c0abb03f`

## 1. Governing boundary

The accepted A2.3 contract is the controlling design baseline. A3 M0 remains read-only source/schema reconciliation: no source implementation, migrations, seeders, backfills, live database access, CI activation, merge, production posting or deployment is authorized by this record. This document resolves design choices and assigns preservation targets only. Implementation requires the separately authorized next phase and its exact-SHA acceptance gates.

No branch cleanup is permitted. PRs #359, #416, #417, #424 and App #289 remain preservation sources until the global register is complete.

## 2. Eighteen-role authorization disposition

The effective platform catalogue is eighteen roles: sixteen explicit platform entries plus the two Finance-owned entries supplied by `FinanceRoleCatalogue::ROWS`.

| # | Role slug | Ownership / scope |
|---:|---|---|
| 1 | `super_admin` | Platform |
| 2 | `platform_admin` | Platform |
| 3 | `tenant_admin` | Tenant |
| 4 | `manager` | Tenant |
| 5 | `finance_manager` | Finance-owned application role |
| 6 | `cashier` | Finance-owned tenant role |
| 7 | `hr_manager` | HR application |
| 8 | `shareholder` | Tenant; own-record self-service |
| 9 | `board` | Tenant |
| 10 | `president` | Tenant |
| 11 | `secretary` | Tenant |
| 12 | `ceo` | Tenant |
| 13 | `coo` | Tenant |
| 14 | `auditor` | Tenant; read-only audit |
| 15 | `committee` | Tenant; active committee scope |
| 16 | `cfo` | Tenant; Finance read/report only |
| 17 | `department_head` | Tenant; active assigned-unit scope |
| 18 | `committee_chair` | Tenant; active chair appointment and assigned committee scope |

### 2.1 Canonical merge rule

Do not copy either role branch wholesale.

- Preserve PR #424's newer Policy v2, tenant-group/effective-access, access-control and wildcard-exclusion changes.
- Use the current RBAC consolidation branch `consolidation/shareholder-wallet-rbac-dividend-20261227` as the role-catalogue/grant candidate: its `RoleCatalogue::ROWS` and `RolePermissionGrants::MAP` both cover all eighteen effective role slugs, including the two Finance-owned roles.
- Preserve that branch's three additional `WILDCARD_EXCLUSIONS` for `shareholder.view_own`, `share_holding.view_own` and `certificate.view_own`. Its grant map is a strict superset of PR #417's map for these own-record exclusions; do not replace it with the older PR #417 file.
- Preserve PR #424's newer Policy v2, tenant-group/effective-access and access-control implementation. Use PR #417 selectively for the strict account-link controller/test, ShareholderRolesSeeder, Organization permission rows, Governance chair entry and least-privilege tests—not as a wholesale role-map replacement.
- Add the four tenant-scoped Organization permission rows from PR #417's `PermissionCatalogue.php` to the newer PR #424 permission catalogue. Do not discard PR #424's Policy v2 permission rows.
- Add a read-only `committee_chair` entry to `GovernanceRolesSeeder::ROLE_PERMISSIONS` for `governance.view`, `governance.body.view` and `app.governance.access`. No body-management or election-committee authority is implied; action authority remains appointment- and permission-specific.
- Preserve Organization assignment/unit policies from PR #424; their queries and policies must constrain department-head reads to the active assigned unit tree.

### 2.2 Required least-privilege grants

- `cfo`: Finance application entry and read/report permissions only. No journal create/post/reverse, settlement approval/execution or wallet posting.
- `department_head`: `task.view`, `organization.unit.view`, `organization.assignment.view` only; no unit/assignment management. Organization policy enforces the active assigned-unit tree.
- `committee_chair`: launcher/app entry and Governance body view only in the base role map. Chair-specific authority requires a matching active Governance appointment and separately granted action permission.
- `auditor`: audit read only; no security-event resolution or document approval.
- `committee`: active-body-scoped read only; no body management or election committee administration.
- `shareholder`: own-scoped Shareholder, Wallet and proxy permissions only. No wallet adjustment, dividend approval, tax override, share-ledger write or broad Finance permissions.

### 2.3 Preservation targets

| Path | Preservation source / required action |
|---|---|
| `database/seeders/Data/RoleCatalogue.php` | Current RBAC consolidation branch; exactly eighteen effective roles, including Finance-owned entries |
| `database/seeders/Data/RolePermissionGrants.php` | Current RBAC consolidation branch; eighteen keys plus the three own-record wildcard exclusions absent from PR #417 |
| `database/migrations/2026_12_17_000002_create_user_role_assignments_table.php` | Current RBAC consolidation branch; `tenant_id`/`application_id` changed to `RESTRICT` in `dde230ff`; retain only after MySQL acceptance |
| `database/seeders/Data/PermissionCatalogue.php` | PR #424 file plus the four Organization permission rows from PR #417 |
| `arna_core/src/Domains/Shareholder/Database/Seeders/ShareholderRolesSeeder.php` | PR #417; explicit own-record grants and wildcard-safe shareholder permissions |
| `arna_core/src/Domains/Shareholder/Http/Controllers/ShareholderUserLinkController.php` | PR #417 strict tenant-scoped account-link lookup |
| `tests/Feature/ShareholderUserLinkControllerTest.php` | PR #417; preserve create-only denial and update-authorized edit lookup |
| `arna_core/src/Domains/Governance/Database/Seeders/GovernanceRolesSeeder.php` | PR #424 baseline plus committee-chair read-only entry from PR #417 |
| `arna_core/src/Domains/Organization/Policies/OrganizationAssignmentPolicy.php` | PR #424 |
| `arna_core/src/Domains/Organization/Policies/OrganizationUnitPolicy.php` | PR #424 |
| `tests/Unit/SixRoleAuthorizationCatalogueTest.php` | Preserve PR #417; assert exact eighteen-role effective catalogue and grants |
| `tests/Unit/ShareholderRoleLeastPrivilegeTest.php` | Preserve PR #417 |
| `tests/Feature/RolePermissionPolicyV2ReconciliationTest.php` | Preserve PR #424 |
| `tests/Unit/PolicyV2RoleGrantContractTest.php` | Preserve PR #424 |

The effective role count is `count(RoleCatalogue::ROWS) === 18`; the role-grant keys must cover the same eighteen slugs. Finance's two roles are included through `FinanceRoleCatalogue::ROWS`, not duplicated in the platform catalogue.

### 2.4 Current candidate evidence and MySQL / authorization blockers

The current RBAC consolidation branch is `consolidation/shareholder-wallet-rbac-dividend-20261227`, head `c2d5f47b646aa498048dc26b7ed90db9f73d76c7`. Its `RoleCatalogue::ROWS` and `RolePermissionGrants::MAP` contain eighteen effective roles. The current `RolePermissionGrants.php` blob is `17be36149e4fb30118fb5dd75c7fdfe26e6c11a1`; PR #417's older map is `64d73c7871cb8a467f1b55548250c642a0b12fdb`. The current map adds the three own-record wildcard exclusions and remains the preferred grant-map donor.

PR #417 remains the strict account-link donor: controller blob `ef4bf7ee17165d901c33a024a0145d71b5598733`; feature-test blob `7a31b3b42d654a7521a51f0420d47fd327d66701`. The current RBAC consolidation branch does not yet contain those controller/test paths; they must be selectively preserved with the associated Shareholder route/provider and role seeder.

Exact-SHA MySQL 8.0.32 evidence for the RBAC consolidation branch:

- Run #52070326145 on `782208c33979261c7b00470a7f7a34bf95f95c47` failed while adding the scope-target CHECK because `application_id` used `ON DELETE SET NULL`. Commit `dde230ffb1110b85fe6b9e5e20e93a7e41b7fb9d` changed `tenant_id` and `application_id` to `RESTRICT` and added an application-scope history test.
- Run #52070609637 on `dde230ff` then failed in `2026_12_27_000001_create_tenant_group_and_scoped_access_tables.php:26` because MySQL rejected `tenant_id` in a CHECK while the FK used `SET NULL`.
- The current branch subsequently changed tenant-group scope references to `RESTRICT`. Run #52070855810 on exact SHA `c2d5f47b646aa498048dc26b7ed90db9f73d76c7` completed all fresh MySQL 8.0.32 migrations, but its focused acceptance tests failed: **185 tests, 431 assertions, 45 errors, 69 failures, 1 risky**.
- The current test blocker is a middleware/service contract mismatch: `TenantMembershipMiddleware.php:212` calls `AuthorizationService::resolveUser()`, but `AuthorizationService` on the same exact branch does not define `resolveUser()`. Organization-domain and executive-overview requests consequently return HTTP 500 instead of their expected 201/403/404 responses.

Therefore the schema-level MySQL CHECK/FK issue is corrected in the current candidate, but the branch is still not accepted. Reconcile the `TenantMembershipMiddleware`/`AuthorizationService` contract, preserve the least-privilege policies, and rerun the focused exact-SHA MySQL/HTTP acceptance before treating the eighteen-role RBAC path as accepted. This is CI/schema evidence only; no production migration or database operation is authorized in A3 M0.
## 3. Strict shareholder account-link authorization

Select the stricter PR #417 implementation of (controller blob `ef4bf7ee17165d901c33a024a0145d71b5598733`; test blob `7a31b3b42d654a7521a51f0420d47fd327d66701`):

- `arna_core/src/Domains/Shareholder/Http/Controllers/ShareholderUserLinkController.php`
- `tests/Feature/ShareholderUserLinkControllerTest.php`

PR #424's version checks create/update permission for the directory but does not independently require update permission and resource-level Gate authorization when `for_shareholder` is supplied. PR #417 closes that disclosure path.

Required invariant:

1. Tenant context comes only from trusted middleware; no client-selected tenant ID.
2. General directory lookup requires `shareholder.create` or `shareholder.update`.
3. Supplying `for_shareholder` additionally requires `shareholder.update`.
4. The target record is resolved inside the active tenant and `Gate::authorize('update', $currentShareholder)` must pass.
5. Results include only active users with active membership in that tenant.
6. Existing linked accounts are excluded from general choices; only the current shareholder's eligible linked users may be re-included for an authorized edit.
7. Create-only users must receive 403 when they attempt to inspect an existing shareholder's direct or representative account link.

The feature test must retain the create-only denial assertion, the update-authorized edit lookup, active-membership filtering, foreign-tenant exclusion and cache invalidation after permission changes.

## 4. Historical 2016–2018 entitlement and Wallet-credit pathway

### 4.1 Historical facts

Historical entitlements are manually recorded per shareholder and distribution from source evidence. Never reconstruct an unknown historical amount. Gross, withholding and net may be unknown independently; unknown remains NULL with an explicit reason/status, never zero by inference. Record source reference, evidence reference, actual payment date, payment method, amount and maker/checker provenance. Support partial and multiple payment events with duplicate protection and append-only corrections.

### 4.2 Wallet-credit rule

A historical entitlement or unpaid payable is not spendable money. A historical Wallet credit is allowed only when all of the following are true:

- the exact shareholder amount is verified from source evidence;
- the amount is confirmed as money received/available to that shareholder, or a separately authorized Finance/GA settlement instruction makes it available now;
- no external cash/bank payment or share reinvestment already settled the same amount;
- the target is the shareholder's own existing active ETB Wallet in the same tenant (a legal-entity shareholder uses its legal-entity Wallet, never a representative's personal Wallet);
- Finance maker/checker approval is independent, settlement posting is separately authorized, and the credit is idempotent;
- the Wallet entry, Finance journal, historical payment/settlement evidence and shareholder statement share a durable correlation/source reference.

No lazy Wallet opening, silent balance adjustment, inferred credit, duplicate credit or wallet-only share allotment is permitted. External cash/bank settlement is recorded as such and is not also credited to Wallet. Reinvestment preserves the dividend-to-subscription/transfer linkage and the separate share-ledger evidence.

### 4.3 Existing implementation gap — do not bypass

The current A3.1 sources do not yet implement the historical Wallet-credit path:

- `HistoricalDividendLifecycleService::recordPayment()` currently accepts bank transfer, account-payee cheque, account-payee bank draft, NBE-authorized payment, cash and other; it has no Wallet method.
- `DividendWalletSettlementService::settle()` rejects distributions marked historical and accepts only current approved cash-capable distributions.
- `WalletService::creditDividendSettlement()` binds its Wallet entry reference to `DividendWalletSettlement`; it is not a generic historical-credit adapter.

Therefore do not route historical records through the current settlement service, use `WalletService::adjust()`, or create a Wallet credit directly. A separately designed historical settlement aggregate/adapter is required, with source-payment linkage, idempotency, maker/checker, accounting journal, reversal and tenant/legal-entity Wallet checks. It must use the Wallet domain's sole append-only write path and an explicit source-reference contract. The design must also prove how an approved historical payment becomes eligible for Wallet posting without turning an unverified entitlement into spendable funds.

Preserve the useful donors, but do not treat PR #359 or #416 as complete historical Wallet-credit acceptance:

- PR #359: historical/manual versus automatic calculation modes, historical payment/adjustment lifecycle, migrations, tests and migration-safety document.
- PR #416: evidence metadata, Wallet settlement table/service, idempotency, reversal, journal and Wallet tests. Its current-only guard is intentional and must remain until the dedicated historical pathway is separately approved and tested.

## 5. Paid-up-capital calculation contract

The accepted company-source rule and A2.3 owner disposition control over the earlier unqualified capital-days proposal.

### 5.1 Default method from 2019 E.C.

The default distribution basis is pro-rata **verified paid-up share capital at the GA-approved eligibility/record date**, not subscribed-but-unpaid capital and not an automatic time-weighted capital-days formula.

For an approved distribution pool:

`shareholder gross = approved distributable pool × (shareholder eligible paid-up capital at record date / total eligible paid-up capital at record date)`

The immutable calculation snapshot must retain the GA resolution, financial year, record date, eligible shareholder/class set, verified paid-up capital, source evidence, formula version, precision, rounding and residual allocation.

### 5.2 Time-weighted alternative

The previously requested fully-paid-capital-days model is retained as an alternative only when the specific GA resolution expressly selects it and legal review confirms the method and period rules are consistent with the governing memorandum and law.

For that approved alternative, eligible capital-days are the sum of verified fully-paid capital multiplied by eligible calendar days. The model must preserve instalment-level paid-up effective dates, E.C. period boundaries, payment/clearance evidence, ownership-transfer splits and the no-double-count rule. A payment timestamp alone does not establish the legal effective date. A rate/interest-on-capital method is permitted only where the GA resolution and class terms explicitly authorize it.

No time-weighted method or interest rate is to be posted by default.

### 5.3 Calculation and approval sequence

1. Confirm approved balance-sheet net profit, prior losses and authorized reserve deductions.
2. Resolve the legal-reserve/company-reserve classification before determining the distributable pool. The company 20% reserve target and statutory 5% reserve rule remain distinct pending counsel confirmation; do not stack two 5% deductions for the same profit.
3. Attach the signed GA resolution for the exact year/distribution, approved method, record date, pool/rate, class rules, payment method and due date. A resolution number/date alone is insufficient.
4. Build the immutable eligibility and paid-up-capital snapshot from verified evidence.
5. Calculate gross under the selected GA-approved method.
6. Apply effective-dated, recipient-specific tax assessment and only legally authorized deductions. Do not apply the amended 15% rate retrospectively to pre-effective-date receipts; special recipient categories fail closed for Finance/tax review.
7. Obtain independent Finance review/approval and separately authorize settlement.
8. Post the payable, then cash/bank or Wallet settlement with linked accounting journal and source IDs.

The company financial year is Ethiopian Calendar Hamle 1 through Sene 30. Persist the E.C. label and canonical Gregorian instants using `Africa/Addis_Ababa`; conversion library/version and boundary tests are part of calculation acceptance.

### 5.4 Historical 2016–2018 boundary

Do not run the 2019+ automatic calculation over 2016–2018. Enter per-shareholder historical facts manually from source evidence, preserve unknown components as unknown, and record actual cash/bank/Wallet/reinvestment settlement separately. No historical entitlement or Wallet credit is inferred from a year-level total.

## 6. Acceptance and blockers

Before this design can be treated as implemented:

- exact eighteen-role catalogue/grant parity and six-role least-privilege tests pass;
- Organization permissions are registered once, tenant-scoped, and enforced by active assignment policies;
- strict account-link feature tests pass on the exact API SHA;
- historical Wallet settlement has a dedicated source aggregate, service, Wallet adapter, journal, idempotency/reversal tests and MySQL clean-install coverage;
- 2019+ calculation tests cover record-date paid-up capital, authorized capital-days alternative, partial paid-up tranches, transfers, E.C. year boundaries, rounding, reserve and tax snapshots;
- 2016–2018 tests cover unknown values, partial/multiple payments, duplicate evidence, external cash/bank, reinvestment and Wallet eligibility;
- the exact API/App pair passes integration tests and required full regressions.

Outstanding legal/Finance/GA evidence remains a hard hold: the Article 9.4 20% reserve classification and denominator; signed distribution-specific GA resolutions and record dates; historic per-shareholder source amounts/payment proof; special tax cases; and final Wallet signatory/representative authority. No code or test result can substitute for missing legal/accounting evidence.

## 7. Cross-repository Shareholder pairing

- API PR #424 is the newer Policy v2/tenant-access integration donor, not a complete eighteen-role result.
- API PR #417 supplies the eighteen-role definitions/grants, strict account-link path and focused role tests, but must be selectively overlaid onto #424 rather than merged wholesale.
- App PR #289 (`3153ccfc8b604b14b065bafac494c299c0abb03f`) is the Shareholder A3.2 integration candidate. Its exact-pair run #51979531979 passed the focused App/API workflow using API #424 SHA `524bc719d36d4c4dc01bc2f4c46bef939be29213`. This is focused pair evidence only, not full API acceptance.
- App main observed SHA is `a1bcafe76d179f5d13278017b9603952f97cc285`; the App candidate must be reconciled against that current main before acceptance. The stale form-header documentation must not override the tested optional individual-link behavior and current API contract.

## 8. Preservation and cleanup rule

Preserve every unique commit, path, test, workflow and document from PRs #359, #416, #417, #424 and App #289 until the complete current branch inventories are reconciled. The 2026-12-27 snapshot now contains **354 API branches** and **216 App branches** (the earlier 353/212 counts increased with the new reconciliation/evidence branches). The PR inventory contains 425 API PRs and 287 App PRs. Cross-reference results: 174 API and 113 App unique PR head branches are absent from the current branch lists; 13 API and 5 App PR heads have SHAs that differ from their current branch tips; 120 API and 51 App current branches have no PR. These are unresolved preservation cases, not automatic deletion candidates. Assign every unique commit, test, workflow and document one canonical preservation target; reconcile missing/stale PR refs and no-PR branches explicitly. The global register remains DRAFT / NOT FROZEN. No branch may be deleted or cleaned before that register is cross-validated and frozen.
