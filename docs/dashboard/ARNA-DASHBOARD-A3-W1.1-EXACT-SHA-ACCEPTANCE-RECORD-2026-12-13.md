# ARNA Dashboard A3-W1.1 Exact-SHA Acceptance Record — API

**Date:** 2026-12-13  
**Repository:** `akefadaka-git/arna-api`  
**Branch:** `feat/dashboard-a3-w0-w1-api-2026-12-13-r2`  
**PR:** [#325](https://github.com/akefadaka-git/arna-api/pull/325) — open, draft, unmerged  
**Accepted W1.1 candidate SHA:** `9c16d860dadc15629a9beb93b7d04cda223f3008`  
**Contract version:** `1.0.0`

## Exact-SHA gates

- [API exact-SHA verification run 49044445652](https://github.com/akefadaka-git/arna-api/actions/runs/49044445652) — **success**. All three jobs passed:
  - PHPUnit isolated SQLite: 2,424 tests, 10,249 assertions, 38 skipped, zero failures.
  - Live shared ARNA brand assets: canonical public logo/favicon verification passed.
  - MySQL 8 clean install and migration regression: clean migrations, hierarchy concurrency, Finance CoA ownership and multi-entity seeder integration passed.
- [Full PHPUnit run 49044445628](https://github.com/akefadaka-git/arna-api/actions/runs/49044445628) — **success**: 2,424 tests, 10,249 assertions, 38 skipped, zero failures.
- Exact checkout was asserted by the workflows; both PHPUnit logs identify the checked-out revision as this candidate SHA.

## Supporting exact-head gates

All passed on the same candidate SHA:

- Phase 0 authorization audit: [49044445631](https://github.com/akefadaka-git/arna-api/actions/runs/49044445631).
- G-01 tenant-isolation regression: [49044445645](https://github.com/akefadaka-git/arna-api/actions/runs/49044445645).
- Shareholder seed-number regression: [49044445623](https://github.com/akefadaka-git/arna-api/actions/runs/49044445623).
- PHP 8.3 Plesk release build: [49044445632](https://github.com/akefadaka-git/arna-api/actions/runs/49044445632).
- Brand identity guard: [49044445736](https://github.com/akefadaka-git/arna-api/actions/runs/49044445736).
- Executive Overview API security verification: [49044445647](https://github.com/akefadaka-git/arna-api/actions/runs/49044445647).

No workflow steps were skipped in the API exact-SHA, full PHPUnit, or listed supporting gates.

## Skipped tests and residual coverage

Both PHPUnit executions report **38 skipped tests**. These are PHPUnit-level skips, not failed tests and not skipped workflow steps. The JUnit/diagnostic artifacts are retained for individual skip inspection. The console summary does not expose a complete per-test reason breakdown; therefore this record does not assign unverified causes.

## Artifacts

- MySQL migration evidence: artifact [16646736096](https://github.com/akefadaka-git/arna-api/actions/runs/49044445652/artifacts/16646736096), SHA-256 `c2a009ae70c9189e0ff62310e93f42c644ba900d1463cfcef1a4bd906c1e8dd0`.
- Isolated PHPUnit evidence: artifact [16646339427](https://github.com/akefadaka-git/arna-api/actions/runs/49044445652/artifacts/16646339427), SHA-256 `60530a189ad077ab4ae80715078b9851007b7023a45dec54644e41f6deb7ddb0`.
- Full PHPUnit report: artifact [16646806195](https://github.com/akefadaka-git/arna-api/actions/runs/49044445628/artifacts/16646806195), SHA-256 `55758530c430bc34457ece3d9c57810d771e299fce050f83f8a2d1b3cda4835f`.

## Failure correction history

The superseded candidate `8729724b544fe100f1b6206ca0ff492825f9f7c2` had one OpenAPI test assertion expecting the wrong JSON shape for the root `security` requirement. The contract itself correctly used the OpenAPI array-of-security-requirements form. The test expectation was corrected, and the replacement candidate above passed both PHPUnit gates.

## Acceptance boundary

**W1.1 API contract acceptance: PASS** for the exact SHA above. This is not acceptance of W1.2 runtime implementation, PR merge approval, production deployment, migration/seeding, or permission changes. PR #325 remains open and unmerged.
