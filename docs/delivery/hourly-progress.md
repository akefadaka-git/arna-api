# ARNA Hourly Progress Log

**Timezone:** Africa/Addis_Ababa  
**Delivery window:** 19 December 2026 – 2 January 2027  
**Plan:** [15-Day Implementation Plan](./15-day-implementation-plan.md)  
**Daily reports:** [2026-12-19](./progress/2026-12-19.md)

## Initial entry — 2026-12-19

- Day: 1/15.
- Overall planning baseline: 46% from the 17 December assessment; not freshly recalculated.
- Readiness: not release-ready.
- A4.1: candidate run #186 passed on `25d82e2993055df26570906f7cf36b05d7a6abde` (2,428 tests, 0 failures, 0 errors, 14 reasoned skips); current-main reconciliation remains open.
- A3.1: latest remediation SHA `b74c7e3e112f6ac43681d0eb10fd7d2866a1d14b`; focused authorization, full PHPUnit, clean-install MySQL and focused MySQL runs were pending/queued at last observation.
- Main full PHPUnit #1824 failed on `e88947cffa040d822670b09964fe23d6702dee70`: 14 failures, 2 errors, all in `AdminTenantAccessHttpTest`.
- Next action: reconcile A4.1 changes against current main; inspect A3.1 exact-SHA runs when terminal.
- No production deployment or migration performed.

## Update policy

Append a timestamped entry only when there is a material change in workflow state, candidate SHA, PR state, gate outcome, evidence artifact, blocker or immediate next action. A no-change hourly check should be reported in chat without creating a redundant repository commit. Every run reference must include its direct URL, run ID/number, exact SHA and state.

## Material update — 2026-12-19 01:50 UTC (04:50 Africa/Addis_Ababa)

- Day: 1/15. Overall planning baseline remains 46% (historical; no fresh weighted audit). Readiness remains not release-ready.
- A4.1 PR #387 candidate: `08f849797081299bfbc0843e32c1bc49d9fae747`. Diff is limited to eight MySQL workflow/test files. Review notes and required narrow corrections recorded in [PR #387 comment](https://github.com/akefadaka-git/arna-api/pull/387#issuecomment-7858792618).
- A4.1 clean-install MySQL [run #5434](https://github.com/akefadaka-git/arna-api/actions/runs/50417906983), exact SHA `08f849797081299bfbc0843e32c1bc49d9fae747`: completed/success.
- A4.1 focused MySQL [run #242](https://github.com/akefadaka-git/arna-api/actions/runs/50417906941), same SHA: in progress at this update. Ten dedicated stage artifacts were downloaded and inspected: 89 JUnit cases, 0 failures, 0 errors, 0 skips. Three generic shard invocations returned zero tests due per-file isolation filtering; one generic shard contains A3 AdminTenantAccess failures. No rerun initiated.
- A4.1 broad PHPUnit [run #1830](https://github.com/akefadaka-git/arna-api/actions/runs/50417907116), same SHA: completed/failure; 2,487 cases, 14 failures, 2 errors, 38 skips. All 16 failures/errors are in AdminTenantAccessHttpTest supplied by the harness overlay, not in A4.1 fixture-isolation files. JUnit artifact and raw XML inspected.
- A3.1 focused authorization [run #31](https://github.com/akefadaka-git/arna-api/actions/runs/50414190915), SHA `b74c7e3e112f6ac43681d0eb10fd7d2866a1d14b`: completed/success.
- A3.1 full PHPUnit [run #1826](https://github.com/akefadaka-git/arna-api/actions/runs/50414194549), same SHA: failed in harness overlay before PHPUnit started; no full-suite rerun warranted.
- A3.1 clean-install MySQL [run #5430](https://github.com/akefadaka-git/arna-api/actions/runs/50414194530), same SHA: completed/failure; 2 assertions failed in ExecutiveOverviewA4FreshAuthorizationTest because role-only fixtures did not include the new scoped assignment child rows.
- Canonical A3.1 architecture decision and reconciliation requirements recorded in [PR #375 comment](https://github.com/akefadaka-git/arna-api/pull/375#issuecomment-7858792974): `user_has_roles` is the membership pivot; `user_role_assignments` is its mandatory scope/effectivity child. Remove pivot-only authorization fallback and route API writes through one lifecycle service.
- Next: finish the current #242 run without rerunning successful stages; make only the proven A4.1 shard-selection correction. Then reconcile the PR #373 endpoint and policy-v2 child assignment writes, repair only affected authorization fixtures, and run focused A3.1 acceptance before any consolidation.
- No merge, production migration or deployment performed.


## Reporting and workflow disposition policy — 2026-12-22

Stale/orphaned workflow queue records that have been owner-dispositioned as non-operational are intentionally omitted from routine hourly reports, active-run inventories, readiness calculations and blocker summaries. Do not rerun, duplicate or create replacement runs for them. Preserve immutable identifiers and diagnostic details only in the dedicated operational escalation evidence record at `docs/audit/GITHUB_ACTIONS_STALE_QUEUE_ESCALATION_EVIDENCE_2026-12-22.md`. Any historical count discrepancy should be explained generically as an intentional reporting exclusion; do not reproduce the records in routine status updates. This exception does not waive exact-SHA acceptance for current candidates.
