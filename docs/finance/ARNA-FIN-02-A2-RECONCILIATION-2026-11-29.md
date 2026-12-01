# FIN-02 A2 Reconciliation and Frozen Port Plan

Date: 2026-11-29

## Baseline and scope

- Accepted FIN-01 base: `1996041595dd9fac4e01e3a67b789c4fa91168aa`.
- FIN-02 branch: `a3/fin02-gl-integrity-opening-balance`.
- Prior candidate: PR #248, head `86972bc493aa80223bc641f7f03c49ddc486a750`.
- FIN-01 canonical profile remains authoritative: `finance_entity_profiles`; do not reintroduce the candidate's conflicting profile contract.
- This document is an A2 reconciliation artifact. It does not authorize merge, production migration, financial posting, or deployment.

## Reconciliation evidence

A GitHub compare of the accepted FIN-01 SHA to PR #248 reports a divergent history (44 commits ahead, 17 behind, merge base `6902895ab01eb154e7467870f216aab5fa592aa7`). Therefore PR #248 must not be merged or cherry-picked wholesale. Its 18-file diff is selectively portable only.

| PR #248 file | FIN-02 disposition | Reason / required treatment |
|---|---|---|
| `.github/workflows/arna-finance-a3-opening-balance-mysql.yml` | Port after test review | Rebase workflow assumptions and test paths onto FIN-01; preserve MySQL, exact-SHA and artifact evidence. |
| `.../Migrations/2026_11_29_000001_create_finance_accounting_profiles.php` | Exclude | Reintroduces the superseded accounting-profile schema; FIN-01 canonical profile migration is authoritative. |
| `.../Migrations/2026_11_29_000002_create_journal_opening_balance_provenance.php` | Redesign then port | Preserve append-only provenance and uniqueness; review composite FK/index assumptions, trigger portability, and posting-time validation. |
| `.../Enums/JournalEntryType.php` | Port narrowly | Add `OPENING_BALANCE`; keep it unavailable to ordinary manual creation. |
| `.../Http/Controllers/FinanceController.php` | Inspect before port | Only FIN-02 endpoints/actions may be considered; exclude profile-contract changes. |
| `.../Http/Requests/StoreLegalEntityRequest.php` | Exclude unless independently required | Candidate changes are tied to its obsolete legal-entity/profile contract. |
| `.../Http/Resources/LegalEntityResource.php` | Exclude unless independently required | Candidate changes are tied to its obsolete legal-entity/profile contract. |
| `.../Models/FinanceEntityProfile.php` | Exclude candidate version | FIN-01 owns the canonical profile model; do not overwrite it. |
| `.../Models/JournalEntry.php` | Port narrowly | Add provenance relation only after the FIN-01 model and schema are checked. |
| `.../Models/JournalOpeningBalanceProvenance.php` | Redesign then port | Enforce immutable evidence/provenance and matching tenant/entity/journal identity. |
| `.../Models/LegalEntity.php` | Exclude candidate version | Avoid reintroducing obsolete profile attributes/relations; add no unrelated entity changes. |
| `.../Services/JournalEntryService.php` | Rewrite narrowly | Do not create an adjusting journal then mutate its type. Use a dedicated trusted opening-balance path with canonical request hashing and posting-time checks. |
| `.../Services/LegalEntityService.php` | Exclude candidate profile changes | FIN-01 canonical profile behavior remains authoritative. |
| `.../Services/OpeningBalanceService.php` | Rewrite | Candidate currently delegates to ordinary `createDraft` as ADJUSTING, then mutates the journal to OPENING_BALANCE; this makes the persisted request fingerprint inconsistent with the final journal type. |
| `.../Tests/Feature/FinanceAccountingProfileAndOpeningBalanceTest.php` | Selectively port and rewrite | Retain FIN-02 provenance, duplicate, ownership, posting and mutation tests; discard obsolete profile assertions. |
| `.../Tests/Feature/FinanceGeneralLedgerConcurrencyTest.php` | Selectively port after reconciliation | Retain independent-session GL-20 races and verify they run against FIN-01 schema/services. |
| `.../Tests/Feature/FinanceGeneralLedgerTest.php` | Selectively port | Keep GL-11 integrity cases; remove candidate profile coupling. |
| `docs/finance-accounting-profile-and-opening-balance-contract.md` | Replace | FIN-02 contract must reference FIN-01 canonical profile and current governance authority. |

## FIN-01 integration findings

1. `JournalEntryService::createDraft` normalizes journal type before hashing and permits only ordinary standard/adjusting types. This is the correct restriction for ordinary callers.
2. `JournalEntryService::post` currently accepts ordinary types and controlled reversals; opening-balance posting must be a dedicated, provenance-gated path, not a broad weakening of the ordinary posting guard.
3. `JournalSourceReferenceResolverRegistry` intentionally has an empty safe default and rejects external source types unless exactly one authoritative resolver is registered. FIN-02 must preserve that fail-closed behavior.
4. `SourceLegalEntityMappingService` manages tenant-scoped pending/approved/revoked source-to-entity mappings and checks source existence. It is not itself a registered `JournalSourceReferenceResolver`; no adapter registration is assumed. Before enabling any source type, inspect the contract, service-provider bindings and source model tenant semantics, then implement an explicit narrow adapter with tests.
5. Candidate `OpeningBalanceService` mutates the journal type after the ordinary service has calculated/stored its request hash. This is a demonstrated design defect and must be corrected rather than copied.
6. Candidate provenance trigger and model need tests for immutable update/delete, exact matching fields, posting without provenance, revoked mappings, and duplicate import under concurrent requests.

## Frozen FIN-02 acceptance sequence

### P0
- Dedicated opening-balance creation path that sets `opening_balance` before canonical request hashing and never exposes that type through ordinary manual APIs.
- Immutable evidence-backed provenance created atomically with the draft; evidence digest validated and source reference bound uniquely.
- Authoritative source ownership, trusted tenant, active legal entity and approved source mapping validation at creation and again at posting; revocation/change blocks posting.
- Explicit posting only; draft creation never posts.
- Duplicate-source and idempotency race protection.

### P1
- Preserve GL-11 balance, entity isolation and ledger invariants.
- Preserve GL-20 concurrency behavior using independent database sessions/connections.
- Exact-SHA MySQL regression, clean-install, migration repeatability and artifact inspection.

## Change controls

No FIN-02 code has been implemented in this commit. No merge, production migration, journal posting, financial transaction, or deployment has occurred. The PR remains draft-only.