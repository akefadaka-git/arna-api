# Branch and Pull Request Lifecycle Register — arna-api

- Snapshot date: 2026-12-29 (UTC)
- Repository: akefadaka-git/arna-api
- Default branch: main
- Source: complete connected GitHub branch listing and PR history; 366 branch refs and 437 PR records in the 2026-12-29 snapshot. Low-confidence branch rows were re-evaluated on 2026-12-30; totals remain snapshot counts, not live counts.
- Scope: inventory only; no branch deletion, PR merge/closure, or application-code change.

## Branch classifications

| Classification | Count |
|---|---:|
| mainline | 1 |
| active candidate | 282 |
| documentation/evidence | 21 |
| superseded | 33 |
| merged | 3 |
| investigate | 10 |
| deletion candidate | 16 |
| **Total current refs** | **366** |

## Pull-request lifecycle

| State | Count |
|---|---:|
| Open | 210 |
| Merged | 183 |
| Closed, not merged | 44 |
| Open drafts (subset of open) | 192 |
| **Total PR records** | **437** |

## Classification rules and cautions
1. main is the repository default branch.
2. A current branch linked to an open PR is active candidate; one linked to a merged PR is merged; one linked only to a closed, unmerged PR is superseded.
3. docs/audit/evidence/verification prefixes are documentation/evidence where no PR state takes precedence.
4. Explicit owner-approved-delete/dispatch-owner-delete/retire-unsafe names are deletion candidates only. This is not authorization to delete.
5. Unlinked refs remain provisional until ancestry and workflow-dependency review. Unique commits ahead of main are retained as active candidates; write-capable or materially divergent workflow content and refs not found during refresh are classified investigate.
6. Where several PRs use one head branch, latest open PR takes precedence, then latest merged, then latest closed-unmerged.
7. PR lifecycle does not prove current branch ancestry. Deleted source branches are absent from current refs and remain represented only in the PR history CSV.
8. Before deletion, verify exact head SHA, ancestry to main, open PR references, workflow usage and owner intent. No deletion action is included.

## Files
- branch-pr-lifecycle-register-arna-api-2026-12-29.csv: one row per current branch.
- pull-request-lifecycle-register-arna-api-2026-12-29.csv: one row per PR with head/base refs and lifecycle timestamps.



## Snapshot cut-off

The branch and PR inventories were captured immediately before this register branch and draft PR were created. Therefore this snapshot intentionally excludes its own register branch and PR. At publication, one additional branch ref and one additional open draft PR were created in this repository; include those when calculating live post-publication totals. The historical source-branch names absent from the current ref listing are not asserted to be deleted: they may have been deleted, renamed, or originated from another head context.

## Current-main ancestry and workflow-content reconciliation — 2026-12-30

- Current API main SHA: `4eba36e2fad01dc46ee60ec130f441498c30057f`, one commit ahead of prior comparison baseline `6fd79df585b90d2ce4fe31bf96e51a22c59566f2`.
- Re-reviewed all 85 rows previously marked low confidence. 82 refs resolved for ancestry comparison and each retains unique commits ahead; three refs returned not-found and remain **investigate** records, not deletion candidates.
- The one main-side changed path since the prior baseline is `.github/workflows/arna-serial-branch-consolidation.yml`. Seven branch refs also change that path. Content-level verification shows all seven share blob `97f5cf38dc4bfffc23ebefeff64bed56769250f8`, while current main uses blob `b1eec5b7f6787fb3fac37ec732f58998abac74d2`.
- The seven branch versions are materially different: they include `contents: write` and serial merge/delete behavior. Current main is explicitly read-only (`contents: read`, pull-request/check/action read) and performs inventory only. This is a content/security divergence, not merely a shared-path collision. Those seven refs are classified **investigate**, retained, and must not be executed.
- Of the 82 resolved refs, 75 are retained as active candidates and seven are escalated to investigate. Three not-found refs remain investigate. No ref was deleted.
- Open-PR base dependencies retained: `ci/legal-content-a3-5-pr-base` (PR #403); `integration/arna-unified-release-api` (PRs #381 and #377); `integration/organization-filemanagement-reconciled-2026-10-31` (PR #53).
- A changed-file path match is not proof of equivalent file contents. No branch is marked superseded solely because its changed-file paths overlap main.
- The 2026-12-29 branch/PR totals above are a historical snapshot. Three historical refs were not found during the 2026-12-30 comparison; their records are retained for reconciliation rather than silently removed.
- These ancestry checks do not authorize merge, PR closure, branch deletion, workflow execution, deployment, or production database operations.

### Reclassification counts for the 85 reviewed rows

| Result | Count |
|---|---:|
| Active candidate (unique commits retained) | 75 |
| Investigate (legacy write-capable workflow divergence) | 7 |
| Investigate (historical row; current ref not found) | 3 |
| Superseded solely from low-confidence heuristic | 0 |
