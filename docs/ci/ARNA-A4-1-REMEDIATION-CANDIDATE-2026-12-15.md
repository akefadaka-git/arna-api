# ARNA A4.1 remediation candidate — 2026-12-15

## Scope

This branch is a fresh remediation candidate based on the reconciled A4.1 MySQL-capacity candidate `fd217347d28c599a2b4f7ddf17e1a2f0e90c3035`. It is isolated from `main` and does not merge or deploy PR #330.

## Changes

- PHPUnit now selects the configured Laravel `stderr` logging channel instead of the invalid channel name `null`; the full-regression workflow fails if Laravel's emergency logger fallback appears.
- The A4.1 regression workflow includes this branch in its push filter and retains its exact-SHA checkout and per-stage MySQL verification.
- A dedicated disposable-MySQL workflow runs the complete ShareHolding service test file, requiring the row-lock test to execute without skips; it separately runs the previously omitted independent-connection concurrency classes with `ARNA_RUN_MYSQL_CONCURRENCY=1`.
- A second isolated MySQL schema is provisioned solely for the synthetic encrypted online-voting simulation. The workflow asserts the simulation executes once without skips or failures.

## Acceptance gates

1. ShareHolding suite: valid JUnit, no skips, no failures/errors, and default Laravel DB driver verified as MySQL.
2. Concurrency suite: at least 14 test cases executed, no skips, failures, or errors.
3. Synthetic online voting: exactly one test case executed, no skips, failures, or errors, using a disposable schema.
4. Existing A4.1 focused MySQL stages and full regression: exact checked-out SHA equals the candidate SHA; no logger fallback trace; JUnit and skip inventory retained.
5. PR #330 candidate metadata is updated only after the same exact SHA has terminal green evidence for all required stages.

## Safety

All MySQL databases in these workflows are disposable GitHub Actions service containers. The synthetic voting test uses synthetic identities and encrypted test ballots only. No production database, Plesk deployment, PR merge, or `main` ref update is performed by this candidate work.
