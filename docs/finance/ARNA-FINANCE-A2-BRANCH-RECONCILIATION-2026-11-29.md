# ARNA Finance — A2 Branch Reconciliation and Frozen FIN-01–FIN-15 Ledger

**Record date:** 2026-11-29  
**Stage:** A2 — read-only branch reconciliation; backlog frozen  
**Change class:** Documentation/evidence only  
**Implementation authority:** A3 not started by this record  
**Merge/deployment/production mutation:** NOT AUTHORIZED

## 1. Executive disposition

A2 branch-head inventory and changed-file screening are complete for the repositories listed below. Finance candidates have been reconciled against the exact current-main baselines. The backlog FIN-01–FIN-15 is frozen in priority order.

- API repository: 196 branch refs (195 non-main branches plus main).
- App repository: 116 branch refs (115 non-main branches plus main).
- Non-main branch comparisons completed: 310 total (195 API + 115 App).
- Each non-main branch head was compared against its repository's current main SHA. Changed-file inventories were screened for Finance/accounting, ledger/journal, CoA, Treasury, cash/bank, settlement, dividend, tax, FX/currency, budget, subledger, financial statements, and related integration paths.
- Finance-relevant candidate files and PR file inventories are itemized below. Cross-domain branches with Finance-related changed files were included, not just branches named Finance.
- No code, schema, migrations, tests, PR descriptions, refs, or deployment settings were modified as part of the A2 comparison.
- A2 is closed for branch inventory, candidate discovery, file-path reconciliation, and backlog freeze. P0 design conflicts remain A3 entry blockers; they do not authorize starting A3 automatically.

## 2. Exact comparison baselines

| Repository | Current main branch | Exact SHA |
|---|---|---|
| API | `akefadaka-git/arna-api:main` | `6902895ab01eb154e7467870f216aab5fa592aa7` |
| App | `akefadaka-git/arna-app:main` | `329eaeaf10774c490d11a57cbf9cbd17a4168e3d` |

All ahead/behind figures below are relative to these exact SHAs. A branch head is not interchangeable with a PR head if the branch advances; verify exact PR head SHA again before any A3 use.

## 3. P0 — exact candidate SHA register

| Priority / work item | Repository and candidate | Exact candidate SHA | Relationship to current main | Evidence / disposition |
|---|---|---|---|---|
| P0 FIN-01 — canonical entity accounting profile | API PR #247, `feat/finance-phase01-foundation` | `dda51bfbc3f5ea203470cb6f658edf3e5c2b6311` | 151 ahead / 2 behind API main; based on older parent `d9a80d4d38cab45d712b3b3a9589bf05ee6bd5e5` | Useful ETB/EC/timezone/tax/document-policy profile and conservative existing-entity backfill; profile migration conflicts with PR #248. No exact-SHA MySQL evidence recorded in PR. |
| P0 FIN-01/02 — accounting profile + opening-balance provenance | API PR #248, `a3/finance-api-gl11-gl20-governance` | `86972bc493aa80223bc641f7f03c49ddc486a750` | 44 ahead / 0 behind API main | Strongest current-main API candidate. Exact-SHA MySQL Finance regression PASS run #46243978678; clean-install MySQL PASS run #46243981937. Do not merge before the profile schema conflict is resolved. |
| P0 FIN-03 — Finance workspace UI | App PR #151, `a3/finance-ui-gl11-gl20` | `532e418e29b28e3ccffe3867e1d98ff5b2cfff14` | 36 ahead / 0 behind App main | Strongest App implementation candidate; explicitly targets API SHA `86972bc493aa80223bc641f7f03c49ddc486a750`. Frontend verification PASS #46248811172. API-to-App integration FAIL #46248811173 due Playwright strict-mode locator ambiguity for `getByText('Integration Cash')` matching four elements. |
| P0 FIN-01/06 — profile/document/dimension App contract | App PR #150, `feat/finance-phase01-foundation` | `9a8960fbdd52801bc4b071edbd91b4ae3bf039b4` | 29 ahead / 0 behind App main | Matches API PR #247, not PR #248. Adds profile, document-link and dimension UI/API contracts. Type-check/build evidence pending. |
| P0 FIN-03 — current-main Finance UI reconciliation | App `reconcile/finance-ui-final-main-2026-11-23` | `5a25795050152dbea4efb36076717455767b04d5` | 10 ahead / 0 behind App main | Eight Finance/dashboard files; test contract pins API PR #247 SHA `dda51bfbc3f5ea203470cb6f658edf3e5c2b6311`. Secondary reference only; PR #151 is the stronger integrated UI candidate. |

PR references:
- API #248: https://github.com/akefadaka-git/arna-api/pull/248
- API #247: https://github.com/akefadaka-git/arna-api/pull/247
- App #151: https://github.com/akefadaka-git/arna-app/pull/151
- App #150: https://github.com/akefadaka-git/arna-app/pull/150

## 4. P0 — file-by-file reconciliation

### 4.1 API PR #248 — 18 changed files

| File | Reconciliation / reuse disposition |
|---|---|
| `.github/workflows/arna-finance-a3-opening-balance-mysql.yml` | Retain as exact-SHA MySQL regression workflow candidate; its successful run evidence is tied to the recorded SHA only. |
| `arna_core/src/Domains/Finance/Database/Migrations/2026_11_29_000001_create_finance_accounting_profiles.php` | Conflicts with PR #247's migration creating the same `finance_entity_profiles` table. Reconcile into one canonical migration; do not apply both. |
| `arna_core/src/Domains/Finance/Database/Migrations/2026_11_29_000002_create_journal_opening_balance_provenance.php` | Strong candidate for append-only provenance and explicit-posting guard; review MySQL trigger behavior and supported database-engine parity in A3. |
| `arna_core/src/Domains/Finance/Enums/JournalEntryType.php` | Adds `opening_balance`; reuse only with provenance enforcement and controlled posting. |
| `arna_core/src/Domains/Finance/Http/Controllers/FinanceController.php` | Adds accounting-profile loading to legal-entity response; reconcile additively with PR #247 controller/profile/document changes. |
| `arna_core/src/Domains/Finance/Http/Requests/StoreLegalEntityRequest.php` | Adds profile validation; reconcile fields/defaults with canonical profile contract. |
| `arna_core/src/Domains/Finance/Http/Resources/LegalEntityResource.php` | Adds profile response; align nullability and field names with canonical schema and App type. |
| `arna_core/src/Domains/Finance/Models/FinanceEntityProfile.php` | Profile model candidate; extend/reconcile for EC display, timezone, tax and approval metadata. |
| `arna_core/src/Domains/Finance/Models/JournalEntry.php` | Adds provenance relation; preserve existing journal lifecycle and tenant/entity invariants. |
| `arna_core/src/Domains/Finance/Models/JournalOpeningBalanceProvenance.php` | Reuse candidate for immutable evidence/provenance relationship. |
| `arna_core/src/Domains/Finance/Models/LegalEntity.php` | Adds one-to-one accounting profile relation; merge carefully with PR #247 relation. |
| `arna_core/src/Domains/Finance/Services/JournalEntryService.php` | Adds opening-balance posting checks; retain explicit posting and source/mapping revalidation. |
| `arna_core/src/Domains/Finance/Services/LegalEntityService.php` | Creates profile in legal-entity lifecycle; reconcile with profile backfill and document integration. |
| `arna_core/src/Domains/Finance/Services/OpeningBalanceService.php` | Candidate transactional draft/provenance service; source resolvers must fail closed when absent. |
| `arna_core/src/Domains/Finance/Tests/Feature/FinanceAccountingProfileAndOpeningBalanceTest.php` | Retain as GL-11 regression source; verify against the final merged profile contract. |
| `arna_core/src/Domains/Finance/Tests/Feature/FinanceGeneralLedgerConcurrencyTest.php` | Retain as independent-session GL-20 concurrency regression source. |
| `arna_core/src/Domains/Finance/Tests/Feature/FinanceGeneralLedgerTest.php` | Reuse only tests compatible with current-main implementation and canonical profile schema. |
| `docs/finance-accounting-profile-and-opening-balance-contract.md` | Candidate technical contract; reconcile with PR #247's EC/timezone/tax/document requirements and the approved A1 policy. |

### 4.2 API PR #247 — 43 changed files

| File | Reconciliation / reuse disposition |
|---|---|
| `.github/workflows/arna-clean-install-mysql.yml` | Workflow changes require comparison with current-main clean-install workflow before reuse; no exact-SHA pass is claimed for this PR. |
| `arna_core/src/Domains/Finance/Config/control_account_ownership_v1.php` | Candidate control-account ownership policy; validate against current 79-account CoA and domain owners. |
| `arna_core/src/Domains/Finance/Config/dimension_types_v1.php` | Candidate dimension catalogue; preserve only approved dimension types. |
| `arna_core/src/Domains/Finance/Config/opening_balance_policy_v1.php` | Candidate opening-balance policy; reconcile with PR #248 provenance requirements. |
| `arna_core/src/Domains/Finance/Config/phase01_domain_integrations.php` | Candidate source-domain registry; registry presence does not activate source posting adapters. |
| `arna_core/src/Domains/Finance/Database/Migrations/2026_11_28_000001_create_finance_entity_profiles.php` | Conflicts with PR #248's same-table migration. Its ETB defaults, EC display, Addis timezone, nullable EC fiscal start, tax and approval status, and backfill are valuable requirements to preserve in the canonical schema. |
| `arna_core/src/Domains/Finance/Database/Migrations/2026_11_28_000002_create_finance_document_links.php` | Candidate link-only integration to Documents; Documents/Files remain authoritative for numbering, lifecycle, binary versions and signatures. |
| `arna_core/src/Domains/Finance/Database/Migrations/2026_11_28_000003_create_finance_accounting_dimensions.php` | Candidate entity-scoped dimension schema; review isolation, lifecycle and posting constraints. |
| `arna_core/src/Domains/Finance/Database/Migrations/2026_11_28_000004_add_required_flag_to_finance_dimensions.php` | Candidate required-dimension constraint; retain only with tested posting semantics. |
| `arna_core/src/Domains/Finance/Database/Seeders/FinancePermissionCatalogue.php` | Permission additions; reconcile with current permission catalogue and avoid duplicate grants. |
| `arna_core/src/Domains/Finance/Database/Seeders/FinanceRolePermissionGrants.php` | Role grants require authority review; no implicit direct-user grants. |
| `arna_core/src/Domains/Finance/Http/Controllers/FinanceController.php` | Profile/document/entity endpoint changes; reconcile with PR #248 and current-main controller. |
| `arna_core/src/Domains/Finance/Http/Controllers/FinanceDimensionController.php` | Candidate dimension endpoints; preserve tenant/entity authorization. |
| `arna_core/src/Domains/Finance/Http/Requests/StoreJournalRequest.php` | Candidate dimension-aware journal validation; reconcile with current-main and PR #248 request semantics. |
| `arna_core/src/Domains/Finance/Http/Resources/FinanceDimensionResource.php` | Candidate dimension response contract. |
| `arna_core/src/Domains/Finance/Http/Resources/FinanceDimensionValueResource.php` | Candidate dimension-value response contract. |
| `arna_core/src/Domains/Finance/Http/Resources/FinanceDocumentLinkResource.php` | Candidate document-link response contract. |
| `arna_core/src/Domains/Finance/Http/Resources/LegalEntityResource.php` | Profile/document response additions; merge only after canonical schema decision. |
| `arna_core/src/Domains/Finance/Listeners/PersistFinanceJournalPostedOutbox.php` | Candidate outbox event publication; check for duplicate current-main listener behavior. |
| `arna_core/src/Domains/Finance/Models/FinanceDimension.php` | Candidate entity-scoped dimension model. |
| `arna_core/src/Domains/Finance/Models/FinanceDimensionValue.php` | Candidate effective-dated dimension value model. |
| `arna_core/src/Domains/Finance/Models/FinanceDocumentLink.php` | Candidate reference model; do not duplicate Documents/Files ownership. |
| `arna_core/src/Domains/Finance/Models/FinanceEntityProfile.php` | Same logical profile model as PR #248; merge field set and semantics, not two independent schemas. |
| `arna_core/src/Domains/Finance/Models/JournalLineDimension.php` | Candidate journal-line dimension pivot; enforce tenant/entity/journal ownership. |
| `arna_core/src/Domains/Finance/Models/LegalEntity.php` | Adds profile/dimension/document relations; reconcile with PR #248 model. |
| `arna_core/src/Domains/Finance/Providers/FinanceServiceProvider.php` | Provider registration changes; preserve current-main provider and avoid duplicate bindings. |
| `arna_core/src/Domains/Finance/Repositories/FinanceDimensionRepository.php` | Candidate dimension repository. |
| `arna_core/src/Domains/Finance/Repositories/FinanceDocumentLinkRepository.php` | Candidate document-link repository. |
| `arna_core/src/Domains/Finance/Repositories/LegalEntityRepository.php` | Candidate profile/entity query updates; preserve tenant-scoped query invariants. |
| `arna_core/src/Domains/Finance/Routes/api.php` | Route additions; preserve existing `/api/finance` compatibility and authorization. |
| `arna_core/src/Domains/Finance/Services/FinanceControlAccountOwnershipRegistry.php` | Candidate control-account owner registry; compare with current account catalogue and reconciliation ownership. |
| `arna_core/src/Domains/Finance/Services/FinanceDimensionService.php` | Candidate dimension lifecycle service; validate required-dimension behavior. |
| `arna_core/src/Domains/Finance/Services/FinanceDocumentLinkService.php` | Candidate link lifecycle; keep document source of truth external to Finance. |
| `arna_core/src/Domains/Finance/Services/FinanceOpeningBalancePolicy.php` | Candidate opening-balance eligibility policy; reconcile with PR #248 source resolver/provenance checks. |
| `arna_core/src/Domains/Finance/Services/JournalEntryService.php` | Journal/dimension/outbox changes; reconcile transaction boundaries and posting checks with PR #248. |
| `arna_core/src/Domains/Finance/Services/LegalEntityService.php` | Profile and entity lifecycle changes; canonical profile creation/backfill must be singular. |
| `arna_core/src/Domains/Finance/Tests/Unit/FinancePermissionCatalogueTest.php` | Retain as permission regression candidate. |
| `docs/finance/ARNA-FINANCE-PHASE01-FOUNDATION-AND-DOCUMENT-INTEGRATION.md` | Candidate Phase 01 requirements/traceability document. |
| `tests/Feature/CommunicationAnnouncementsTest.php` | Unrelated regression touched by branch; do not carry without demonstrated dependency. |
| `tests/Feature/FinanceDimensionServiceTest.php` | Retain as dimension lifecycle regression candidate. |
| `tests/Feature/FinanceEntityProfileTest.php` | Retain after schema merge; update expected profile fields. |
| `tests/Feature/FinanceJournalDimensionIntegrationTest.php` | Retain as posting/dimension integration regression candidate. |
| `tests/Unit/FinanceControlAccountOwnershipRegistryTest.php` | Retain as control-account ownership regression candidate. |
| `tests/Unit/FinanceOpeningBalancePolicyTest.php` | Retain as policy regression candidate. |
| `tests/Unit/FinancePhase01DomainIntegrationContractTest.php` | Retain as source-domain boundary regression candidate. |

### 4.3 App PR #151 — 15 changed files

| File | Reconciliation / reuse disposition |
|---|---|
| `.github/workflows/finance-api-integration.yml` | Retain as real HTTP API-to-App integration workflow after narrow locator correction and exact-SHA rerun. |
| `.github/workflows/frontend-ci.yml` | Review workflow delta against current-main frontend CI; do not replace unrelated checks. |
| `package.json` | Review only required scripts/dependencies; avoid unrelated dependency churn. |
| `src/features/finance/FinanceWorkspaceView.vue` | Strongest current-main Finance workspace view candidate; entity-scoped and permission-aware. |
| `src/features/finance/api.ts` | Typed API client aligned to API #248 routes; verify profile nullability and response envelope exactly. |
| `src/features/finance/labels.ts` | Amharic-first/English workspace labels; retain localization coverage. |
| `src/features/finance/money.ts` | BigInt fixed-scale decimal arithmetic; preserve and test against server arithmetic. |
| `src/router/routes-workspace.ts` | Adds permission-gated Finance workspace route; preserve current route tree. |
| `src/router/shell-labels.ts` | Adds Finance navigation item; preserve shell/nav permission contract. |
| `tests/finance-api-integration.spec.mjs` | Real HTTP integration test; current failure is strict-mode ambiguity for duplicated `Integration Cash` text, not proof of API ledger failure. |
| `tests/finance-workspace-browser.spec.mjs` | Retain browser coverage for workspace, journal draft/post separation and responsive/accessibility behavior. |
| `tests/finance-workspace-contract.test.mjs` | Retain route/API/decimal/posting/source-mapping contract tests; reconcile with final API schema. |
| `tests/fixtures/finance-api-integration.html` | Isolated integration harness; keep synthetic fixtures only. |
| `tests/fixtures/finance-workspace-browser.html` | Browser harness; keep isolated from production data. |
| `tests/integration/finance-api-seed.php` | Synthetic integration seed only; never use as production seeder. |

### 4.4 App PR #150 — 5 changed files

| File | Reconciliation / reuse disposition |
|---|---|
| `docs/finance/ARNA-FINANCE-PHASE01-APP-INTEGRATION.md` | Contract document aligned to API #247. |
| `src/features/finance/FinanceFoundationView.vue` | Profile/document/dimension foundation UI; selective reuse after canonical profile schema. |
| `src/features/finance/api.ts` | Typed profile/document/dimension contract aligned to API #247, not API #248 as-is. |
| `src/router/routes-workspace.ts` | Route integration; compare with PR #151 route before combining. |
| `src/router/shell-labels.ts` | Navigation labels; merge additively. |

## 5. Other branch families found in the all-branch sweep

### 5.1 Legacy accounting/CoA/reporting family — selective reference only

These API branches contain accounting ledger, CoA, control-account ownership, cash-flow, financial-statement, and year-end close work. They are substantially behind current API main and use legacy `mases_core/src/` paths; do not merge wholesale.

| Branch | Exact head SHA | Ahead / behind API main | Candidate material |
|---|---|---:|---|
| `feat/finance-accounting-completion` | `8adb090c70158f8d4b22b1a28050722cffcac447` | 112 / 1225 | Ledger foundation, CoA, control ownership, source mapping, period/journal lifecycle, trial balance, tests. |
| `feat/finance-accounting-completion-reporting` | `398c032e3c7bfcb1678e447c7b873d7fc741e3d9` | 148 / 1225 | Adds cash-flow classification/service and income/balance-sheet report work. |
| `feat/finance-financial-statements` | `25f7c12ad5f970bf3ab2a406bdf4b2f57bb8d330` | 118 / 1225 | Financial statement contract and report candidate. |
| `feat/finance-cash-flow-classification` | `33368c2c065b416a0c36be4ce16b7a7913b70001` | 112 / 1225 | Cash movement classification and cash-flow report candidate. |
| `feat/finance-control-account-ownership` | `36c75c55f3aacacbd2dccd1eb70962a3d3465645` | 103 / 1225 | Control account ownership register/service and tests. |
| `feat/finance-control-account-reconciliation-v1` | `d254cd91db3c7ba4d934889f0ffc08efb4003570` | 100 / 1225 | Reconciliation control metadata and tests. |
| `feat/finance-phase2-coa-integrity` | `28c43396482780e51d5e2254cffe3c38a6285164` | 266 / 1225 | CoA integrity validators, seeder preflight and MySQL concurrency harness. |
| `feat/finance-phase3-year-end-close-readiness` | `5be4152e1a917aeb1e6b2ece1b056a89743c9746` | 126 / 1225 | Year-end close readiness service/controller/tests. |
| `feat/finance-integrated-phase0-3` | `a430f72d8ff81eb341215c463b40883bc10dbfbc` | 183 / 1225 | Broad integrated ledger, cash flow, reports and year-end candidate set. |
| `feat/finance-canonical-coa-v1` | `124755c39bf2a4e524155d6d5be4abe8fd229781` | 98 / 1225 | CoA v1 register and seeder. |
| `feat/finance-accounting-reconciled-v1` | `179581588160b083812c7715953bb1a477f6074b` | 3 / 1220 | Near-minimal old accounting branch snapshot; still legacy path and stale base. |
| `feat/finance-production-readiness` | `afc820f799f2105a6c5dbd443c2636d3cf36d9d9` | 101 / 1225 | Production-readiness document and ledger/control code. |

Disposition: use these as source material for CoA ownership, reconciliation schedules, report semantics, and year-end acceptance criteria. Reimplement/selectively port into `arna_core/src/Domains/Finance` only after file-level dependency and current-main tests. Preserve current-main 79-account CoA baseline and opt-in seeder; do not seed or import balances.

### 5.2 Finance hardening, FX, subledger and intelligence candidates

| Branch | Exact head SHA | Ahead / behind API main | Disposition |
|---|---|---:|---|
| `feat/arna-finance-a3-ci-verified` | `478668f8323a3cd3ba0009c1f71b191241294bb7` | 61 / 972 | Legacy-path outbox/inbox, AI proposal, currency/calendar and GL tests; not a current-main candidate. |
| `feat/arna-finance-a3-current-exact` | `cca3d9591437861a8ae5c44d54d9982a6d8553ab` | 76 / 972 | Similar legacy-path bundle plus integration-health service; not a current-main candidate. |
| `feat/arna-finance-a3-current-main-foundation` | `72d84df9745614704efffae5c81dc8ea8c9ed18a` | 1 / 972 | Adds only the old A3 baseline document; not a current-main code lineage. |
| `feat/arna-finance-a3-ethiopian-calendar-integration` | `f44e180a59b82dde6fcb77c1113702103d99b255` | 15 / 972 | Calendar adapter and tests; legacy path. |
| `feat/arna-finance-a3-exact-head` | `4d0f6d4ee78cd921803ebaa2048ea6e91c0778b2` | 72 / 972 | Legacy bundle of outbox/inbox, AI, currency and calendar work. |
| `feat/arna-finance-a3-fx-currency-policy` | `858e0b2362214bd608a8d93d821b522d02af9d67` | 8 / 972 | Currency policy/converter tests; reference only. |
| `feat/arna-finance-a3-release-candidate` | `dab6823fb6e2b06d09246546a5e76a99915cd03d` | 42 / 972 | Legacy-path candidate release bundle; do not merge. |
| `feat/arna-finance-a3-verified` | `0fa807f5d53658d19f22abffb632226bbdbd7ec3` | 41 / 972 | Legacy-path tests and services; not a current-main baseline. |
| `fix/finance-migration-and-proposal-hardening` | `c0cf14866d43da4222ca9fe2859167202f176612` | 23 / 1216 | FX/consolidation mapping and proposal uniqueness hardening; inspect selectively. |
| `fix/finance-migration-approval-hardening` | `2215eacaecddf5f21d17d9b06fe5445efb24babd` | 5 / 1216 | FX/consolidation schema and proposal-version tests; reference only. |
| `fix/arna-finance-journal-line-nonnegative-constraint` | `6d5744a6ce4cede6627ccc5f1e0fc396d7a40ad2` | 5 / 972 | Journal-line sign migration/test reference; legacy path. |
| `feat/p0-finance-settlement-separation-v1` | `900c076f29923c68fff37708950c6b69f83534a8` | 9 / 949 | Governance penalty settlement separation, permission and accounting tests; legacy path. |
| `integration/arna-api-finance-settlement-sod` | `64ab9eda824154ba99b007711fe1e48f63640a69` | 9 / 689 | Same narrow settlement separation; not general Treasury or bank payment implementation. |

### 5.3 Treasury A2 specification candidate

- Branch: `docs/esppm-a2-closure-report-001`
- Branch SHA: `db8f6894627c7df03ddeb15e1b017ce9491c9f1f`
- Changed document: `docs/architecture/ARNA-ESPPM-D12-TREASURY-A2-CONTRACT-BASELINE-001-v1.0.0.md`
- Document blob SHA: `72046cb9c2c76e73fe3371ec60c3efb52fa6e2e3`
- Its disposition is **MISSING — PRESERVED** and the document says it is an A2 candidate baseline, not an approved A1 domain contract. It does not approve bank mandates, signatories, thresholds, payment limits, bank accounts, or implementation. Use it as requirements/traceability input only.
- The document's inspected API/App main SHAs predate the current baselines in §2; refresh before any future D12 work.

### 5.4 Dividends and shareholder distributions

| Repository / branch | Exact head SHA | Ahead / behind current main | Disposition |
|---|---|---:|---|
| API `feat/annual-shareholder-dividend-engine` | `bd42a08293905dd7200413c07fbfaab9a12119f4` | 22 / 1056 | Legacy Finance dividend service/controller and compliance baseline; reference only. |
| API `feat/dividend-engine-a1-a4-completion` | `fcdca96680d069b099181a13dc4cdb64551b21c4` | 175 / 1056 | Extended dividend tax, payment, cancellation and reinvestment candidate; legal/tax review and current-main port required. |
| App `feat/annual-shareholder-dividend-portal` | `36eb8e8204ee38d02004b649cd766917c7a17e16` | 5 / 436 | Shareholder dividend portal candidate; not current-main UI. |
| App `feat/dividend-portal-a1-a4-completion` | `d6c29d9d3e3c851f43989510894fdb5301c262d9` | 53 / 436 | Admin/portal dividend and settlement UI candidate; not current-main UI. |

Dividend source material includes a compliance baseline referencing Commercial Code Proclamation 1243/2021 Article 438 and Income Tax Amendment Proclamation 1395/2025. It explicitly identifies missing approved-balance-sheet certification, recipient-specific tax treatment, accrual/remittance, payment and bank reconciliation blockers. It is not legal advice or approval of tax policy. No distribution or payment activation is authorized.

### 5.5 App cross-domain Finance changes found outside Finance-named branches

The all-branch App sweep found Governance Finance settlement, loan statements and wallet statements in multiple shell/design/feature branches. These are not evidence of a general Treasury or operational Finance adapter. The specific dividend App branches are listed above. The App Finance reconciliation branch `reconcile/finance-ui-final-main-2026-11-23` is recorded in §3.

## 6. P0 canonical profile conflict — blocking decision

API PR #247 and PR #248 each create `finance_entity_profiles`, with incompatible definitions. Both migrations cannot be applied to the same clean installation.

PR #247 profile semantics to preserve:
- ETB functional and reporting currency defaults.
- `transaction_currency_mode=base_only`.
- E.C. display default and `Africa/Addis_Ababa` timezone.
- Nullable E.C. fiscal-year start (no invented date).
- Tax profile `unconfigured`.
- Accounting policy `owner_review_required`.
- Optional document-numbering policy version.
- Conservative backfill of existing legal entities.

PR #248 profile semantics to preserve:
- `accounting_basis=accrual`.
- Functional and reporting currency fields.
- Gregorian canonical stored calendar.
- Nullable fiscal-year month/day; no January assumption.
- `setup_required` profile status.
- Tenant/legal-entity uniqueness and composite foreign-key isolation.

Canonical A3 schema must merge these requirements into one table/model/migration and one API response. It must distinguish canonical stored calendar from display calendar, retain EC/GC choice and Addis timezone, keep ETB-only/base-only until approved FX posting, preserve tax/approval/document metadata, and leave fiscal-year boundary unset until authorized. Define backfill/default behavior once. Update both App/API contracts and migration tests against one schema. Do not merge PR #247 and #248 wholesale or run both migrations.

## 7. Frozen FIN-01–FIN-15 implementation ledger

Status labels: **Current foundation** = verified by source inventory on current main; **Candidate** = useful branch material not accepted into current main; **Missing** = no authoritative implementation/contract found; **Blocked** = requires a P0 decision or evidence before implementation.

### P0 — prerequisites for safe Finance expansion

| ID | Work package | Current-main state | Best candidate/evidence | Frozen acceptance scope and exit criteria |
|---|---|---|---|---|
| FIN-01 | Canonical legal-entity accounting profile | Missing as a complete profile contract on current main | API #247 `dda51bf...` + API #248 `86972bc...`; App #150 `9a8960f...` | One profile schema/migration/model/service/resource; tenant/entity uniqueness; safe backfill; accrual basis; ETB base-only; Gregorian storage vs EC/GC display; Addis timezone; unset fiscal year; tax/approval/document policy metadata; clean-install and idempotence tests. **Blocked by #247/#248 migration conflict.** |
| FIN-02 | GL integrity and opening-balance provenance | Existing GL/journal/period/trial-balance foundation; no complete opening-balance provenance lifecycle on main | API #248 `86972bc...`; MySQL runs #46243978678 and #46243981937 PASS | Draft-only import; authoritative source resolver; tenant/entity ownership; approved mapping; evidence reference + SHA-256; duplicate prevention; immutable provenance; explicit posting only; mapping revocation recheck; independent-session concurrency and clean-install proof. |
| FIN-03 | Finance App workspace and API integration | Dedicated Finance workspace absent from App main | App #151 `532e418...`; App reconciliation #5a257... secondary | Permission-gated entity/account/period/journal/trial-balance/source mapping workspace; Amharic-first/English; exact decimal arithmetic; explicit draft vs post; API-authoritative tenant/entity scope; browser/accessibility and live HTTP integration. Fix the demonstrated strict-mode selector ambiguity and rerun against exact API/App SHAs. |
| FIN-04 | CoA and control-account reconciliation | Current main has 79-account opt-in CoA foundation | Legacy CoA/control branches: `28c433964...`, `124755c...`, `36c75c5...`, `d254cd9...` | Preserve current 79-account baseline; reconcile codes, hierarchy, posting eligibility, control owners and reconciliation schedules; no automatic seeding; every control account has an accountable owner, source-domain control total, evidence schedule and exception workflow. |

### P1 — core operating capability

| ID | Work package | Current-main state | Best candidate/evidence | Frozen acceptance scope and exit criteria |
|---|---|---|---|---|
| FIN-05 | D12 Treasury and cash management | Narrow Governance penalty settlement only; no general Treasury system of record | D12 A2 candidate document SHA `72046cb...` on branch `docs/esppm-a2-closure-report-001`; settlement branches `900c076...` / `64ab9ed...` | Approved A1 D12 contract first; bank/cash account register, mandates/signatory evidence, payment authority matrix, payment lifecycle, bank statement ingestion, reconciliation, liquidity/cash forecast, transfer/return/fee handling, provider adapter and immutable evidence. No invented limits or bank authority. |
| FIN-06 | Operational subledger adapters | Outbox/inbox foundation exists; no complete operational source adapter suite | API #248; API #247 integration registry; legacy subledger branches | Versioned source event contract; server-side source ownership/entity mapping; idempotency, replay, retry, quarantine, reconciliation/control totals; staged source adapters for procurement, inventory, payroll, sales, receivables/payables and loans. No adapter activation without source A1 contract. |
| FIN-07 | Financial statements | Current report composition is trial-balance based; full statement suite absent | `feat/finance-accounting-completion-reporting` SHA `398c032...`; `feat/finance-financial-statements` SHA `25f7c12...`; cash-flow branch `33368c2...` | Balance sheet, income statement, cash-flow statement, comparative periods, notes/evidence, entity/currency scope, close status and accounting-policy disclosure. Cash movement report alone is not a complete IAS 7 cash-flow statement. |
| FIN-08 | Period close and year-end | Accounting periods and journal lifecycle foundation exist; controlled full close/reopen and year-end package incomplete | `feat/finance-phase3-year-end-close-readiness` SHA `5be4152...` | Reconciliations, accrual/adjustment journals, subledger control totals, reviewer sign-off, close lock, controlled reopen, retained earnings/closing entries, audit trail and concurrency tests. |
| FIN-09 | Budget management | No complete budget management implementation identified | No accepted candidate | Budget hierarchy, annual approval, allocations, revisions, commitments, actuals, variance, carry-forward and controlled transfers; integrate with D11 budget authority and approvals. |

### P2 — advanced finance capabilities

| ID | Work package | Current-main state | Best candidate/evidence | Frozen acceptance scope and exit criteria |
|---|---|---|---|---|
| FIN-10 | Expenses and fixed assets | No complete Finance-owned expense/fixed-asset accounting lifecycle identified | No accepted candidate | Expense claims/approval, asset register, capitalization, depreciation, impairment, disposal, evidence and GL integration; operational source ownership stays with the owning domain. |
| FIN-11 | Tax management | Account-level provisional tax hints only; no complete transaction/entity tax engine | Profile tax metadata in API #247; dividend compliance source docs | Qualified Ethiopian tax-policy review; effective-dated VAT/withholding/income-tax rules; recipient/supply facts; exemption/treaty evidence; tax returns/remittance and audit. Never infer tax from account name. |
| FIN-12 | FX posting and revaluation | Conversion/rate proposal foundation exists; FX journal posting and revaluation incomplete | `feat/arna-finance-a3-fx-currency-policy` SHA `858e0b2...`; `fix/finance-migration-and-proposal-hardening` SHA `c0cf148...` | Approved rate source/effective time; transaction/functional/reporting currency separation; realized/unrealized FX; revaluation; rounding; approval; audit; multi-currency MySQL regressions. |
| FIN-13 | Consolidation | Unadjusted read-only consolidation foundation only | `fix/finance-migration-and-proposal-hardening` SHA `c0cf148...` and legacy report branches | Intercompany elimination, currency translation, minority interest, tax/statutory adjustments, consolidation journals/workpapers and explicit unadjusted/adjusted status. |
| FIN-14 | Dividends and shareholder distributions | Shareholder dividend integration candidate exists; full current-main distribution/payment/tax/reconciliation lifecycle not established | API `fcdca966...` / `bd42a082...`; App `d6c29d9...` / `36eb8e8...` | Approved GM resolution and balance-sheet/distributable-profit evidence; share-class rights; recipient-specific tax decision; payable, payment batch, withholding remittance, bank settlement/reconciliation, cancellation/replacement and immutable audit. Qualified legal/tax review required. |
| FIN-15 | Finance intelligence and governed AI | Evidence/proposal foundation exists; provider deliberately disabled | Current-main Finance intelligence foundation; legacy AI/outbox branches are not merge candidates | Read-only evidence retrieval, proposal lifecycle, evidence digest, limitations, confidence, agent scope, permission-aware retrieval, approval and audit; AI cannot self-approve, post, pay, alter accounting policy or close periods. Provider activation separately gated. |

## 8. Verification evidence and limitations

### Passing evidence — exact candidate SHA only

- API PR #248 Finance MySQL regression: run #46243978678 — PASS  
  https://github.com/akefadaka-git/arna-api/actions/runs/46243978678
- API PR #248 clean-install MySQL: run #46243981937 — PASS  
  https://github.com/akefadaka-git/arna-api/actions/runs/46243981937
- App PR #151 frontend verification: run #46248811172 — PASS  
  https://github.com/akefadaka-git/arna-app/actions/runs/46248811172
- App PR #151 API-to-App integration: run #46248811173 — FAIL; Playwright strict-mode locator `getByText('Integration Cash')` matched four elements. Correct only the selector in a future authorized A3 step, then rerun exact SHA.

### Evidence not established

- API PR #247 exact-SHA MySQL/clean-install pass: NOT ESTABLISHED.
- App PR #150 type-check/build pass: NOT ESTABLISHED.
- Legacy `mases_core/src/` branches: no current-main exact-SHA verification established by this A2 record.
- D12 Treasury: candidate requirements document only; not A1 approved.
- Production data, bank/provider systems, production migrations, real financial postings and deployment: NOT TESTED / NOT AUTHORIZED.

### Scope limitation

The 310 non-main branch comparisons provide exhaustive branch-head and changed-file inventory screening. Full source-content review was focused on finance-relevant candidates and critical profile, App contract, and Treasury/dividend/reporting documents. Unrelated changed files in non-Finance domains were not all individually read line-by-line. A3 must still perform fresh exact-SHA file-level dependency and test reconciliation for any selected candidate.

## 9. A2 governance disposition and next gate

- A2 branch inventory and Finance candidate discovery: COMPLETE.
- Finance candidate file inventories for PR #247, #248, #150 and #151: RECORDED.
- FIN-01–FIN-15 backlog: FROZEN.
- A3 implementation: NOT STARTED by this record.
- Merge: NOT AUTHORIZED.
- Deployment: NOT AUTHORIZED.
- Production migration or transaction: NOT AUTHORIZED.
- Deployment readiness: NOT READY.

**Immediate next step:** A3 may be planned only after the FIN-01 canonical profile decision resolves the #247/#248 schema collision and the exact current-main baselines are refreshed. Then execute P0 in order: canonical profile, opening-balance provenance, App/API integration correction and CoA/control-account reconciliation. Do not begin P1/P2 work ahead of P0 acceptance.
