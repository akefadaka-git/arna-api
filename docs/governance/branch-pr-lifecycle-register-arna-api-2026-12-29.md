# Branch and Pull Request Lifecycle Register — arna-api

- Snapshot date: 2026-12-29 (UTC)
- Repository: akefadaka-git/arna-api
- Default branch: main
- Source: complete connected GitHub branch listing and PR history; 366 current refs and 437 PR records.
- Scope: inventory only; no branch deletion, PR merge/closure, or application-code change.

## Branch classifications

| Classification | Count |
|---|---:|
| mainline | 1 |
| active candidate | 271 |
| documentation/evidence | 21 |
| superseded | 54 |
| merged | 3 |
| deletion candidate | 16 |
| **Total current refs** | **366** |

## Pull-request lifecycle

| State | Count |
|---|---:|
| Open | 210 |
| Merged | 183 |
| Closed, not merged | 44 |
| Open drafts (subset of open) | 192 |
| **Total PR records** | **437 |

## Classification rules and cautions
1. main is the repository default branch.
2. A current branch linked to an open PR is active candidate; one linked to a merged PR is merged; one linked only to a closed, unmerged PR is superseded.
3. docs/audit/evidence/verification prefixes are documentation/evidence where no PR state takes precedence.
4. Explicit owner-approved-delete/dispatch-owner-delete/retire-unsafe names are deletion candidates only. This is not authorization to delete.
5. Unlinked maintenance/CI/test/backup refs are provisional superseded (low confidence). Other unlinked refs are conservatively retained as provisional active candidates (low confidence).
6. Where several PRs use one head branch, latest open PR takes precedence, then latest merged, then latest closed-unmerged.
7. PR lifecycle does not prove current branch ancestry. Deleted source branches are absent from current refs and remain represented only in the PR history CSV.
8. Before deletion, verify exact head SHA, ancestry to main, open PR references, workflow usage and owner intent. No deletion action is included.

## Files
- branch-pr-lifecycle-register-arna-api-2026-12-29.csv: one row per current branch.
- pull-request-lifecycle-register-arna-api-2026-12-29.csv: one row per PR with head/base refs and lifecycle timestamps.

Low-confidence classifications require manual ancestry/last-commit review. This is a point-in-time inventory, not a claim that every unlinked branch is actively maintained.

## Snapshot cut-off

The branch and PR inventories were captured immediately before this register branch and draft PR were created. Therefore this snapshot intentionally excludes its own register branch and PR. At publication, one additional branch ref and one additional open draft PR were created in this repository; include those when calculating live post-publication totals. The historical source-branch names absent from the current ref listing are not asserted to be deleted: they may have been deleted, renamed, or originated from another head context.
