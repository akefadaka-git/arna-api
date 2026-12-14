# ARNA Dashboard W0 Exact-SHA Acceptance Record — API

**Candidate SHA:** `6e204f1f6c4d8b8e5034610d906fda255cc1a36a`  
**Branch:** `feat/dashboard-a3-w0-w1-api-2026-12-13-r2`  
**PR:** #325 — open, draft, unmerged.  
**Result:** all inspected API runs completed successfully.

## Primary exact-SHA gates

- [Exact-SHA verification run 49042114492](https://github.com/akefadaka-git/arna-api/actions/runs/49042114492) — success; all three jobs and all listed steps passed.
  - Isolated SQLite PHPUnit: 2,418 tests, 10,214 assertions, 38 skipped, zero failures.
  - Disposable MySQL 8.0.32 clean-install/migration and regression job: passed. Clean install migrations, Organization hierarchy concurrency regression, Finance CoA ownership/multi-entity seeder integration and evidence upload all passed.
  - Live shared ARNA logo/favicon asset check: passed.
- [Full PHPUnit run 49042114520](https://github.com/akefadaka-git/arna-api/actions/runs/49042114520) — success; exact target SHA asserted; 2,418 tests, 10,214 assertions, 38 skipped, zero failures; report artifact uploaded.

## Supporting exact-head regression runs

All completed successfully on the same candidate SHA:
- [Phase 0 effective authorization audit — 49042114488](https://github.com/akefadaka-git/arna-api/actions/runs/49042114488)
- [G-01 tenant isolation — 49042114479](https://github.com/akefadaka-git/arna-api/actions/runs/49042114479)
- [Plesk PHP 8.3 release build — 49042114454](https://github.com/akefadaka-git/arna-api/actions/runs/49042114454)
- [Brand identity guard — 49042114491](https://github.com/akefadaka-git/arna-api/actions/runs/49042114491)
- [Shareholder seed initialization regression — 49042114531](https://github.com/akefadaka-git/arna-api/actions/runs/49042114531)
- [Executive Overview A4 API security — 49042114532](https://github.com/akefadaka-git/arna-api/actions/runs/49042114532)

## Skips and artifacts

- API exact-SHA workflow: zero skipped workflow steps; every job/step concluded success.
- Full PHPUnit: 38 skipped tests; no failures. The console log reports the aggregate count but does not enumerate individual skip reasons. These remain residual coverage and must not be represented as passed tests.
- Exact-SHA PHPUnit artifact: [16645527924](https://github.com/akefadaka-git/arna-api/actions/runs/49042114492/artifacts/16645527924), SHA-256 `a2997dc673c3e2e94df8e7df39d42dc5ba6ca7f93e3ab49cda5b78ba3f2ef9b1`.
- MySQL evidence artifact: [16645557419](https://github.com/akefadaka-git/arna-api/actions/runs/49042114492/artifacts/16645557419), SHA-256 `340dd9bbc9edd565c89c30df303271a884729a91765c3f9e32c3c0edb0c345c8`.
- Full PHPUnit artifact: [16646076747](https://github.com/akefadaka-git/arna-api/actions/runs/49042114520/artifacts/16646076747), SHA-256 `d256d1647d77740a5fe66c3176f30428fe3bacc6a71760b49e17c9e1322c01a2`.

This is W0 baseline evidence only. It does not constitute W1 runtime acceptance, PR merge approval, or production deployment approval.
