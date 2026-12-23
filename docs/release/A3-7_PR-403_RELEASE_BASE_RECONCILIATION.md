# ARNA API — A3.7 PR #403 Release-Base Reconciliation

**Assessment date:** 2026-12-23  
**Repository:** `akefadaka-git/arna-api`  
**Scope:** Read-only reconciliation of PR #403 against the repository's current default branch (`main`), treated as the intended release-base candidate for this assessment.  
**Disposition:** **NOT READY to retarget PR #403 to `main`.** No PR base, candidate branch, source file, workflow, or production state was changed by this assessment.

## 1. Verified live references

| Reference | Observed value |
|---|---|
| Repository default branch | `main` |
| Current `main` tip | `e48bde4c4f753191f79aa82d6b14ab10bce0d3e6` |
| PR #403 | [Open draft PR](https://github.com/akefadaka-git/arna-api/pull/403) |
| PR head branch | `feat/legal-content-a3-5-public-read` |
| PR candidate SHA | `11c52ee5d64810d354309cc8a35975435d81beef` |
| PR target branch | `ci/legal-content-a3-5-pr-base` |
| PR metadata `base_sha` snapshot | `f7bc7b7c4186c033dd9dc8d7645e4d7ca61ac3d6` |
| Current isolated-base tip resolved by live ref comparison | `93c5e6f36d23a057132b83467c5df1579744663a` |

**Reference discrepancy:** the PR metadata snapshot reports base SHA `f7bc7b7...`, while live comparison against the named base branch resolves its current tip as `93c5e6f...`. Treat the live branch tip as the current ref for this reconciliation, but resolve this metadata discrepancy before any retarget/rebase operation.

## 2. Commit-graph comparison

GitHub compare results were read without updating any refs:

| Compare | Result | Ahead | Behind | Merge base |
|---|---:|---:|---:|---|
| `main...ci/legal-content-a3-5-pr-base` | diverged | 61 | 7 | `5b00c3ab30152fa4212edf6cd86bc2fadafbdc4e` |
| `main...11c52ee5d64810d354309cc8a35975435d81beef` | diverged | 101 | 7 | `5b00c3ab30152fa4212edf6cd86bc2fadafbdc4e` |
| `ci/legal-content-a3-5-pr-base...11c52ee5d64810d354309cc8a35975435d81beef` | diverged | 42 | 2 | `62b5ee5e5af591fc4ef3e1ebdfb58bb44519d056` |

Interpretation:

- The candidate is **not a small, clean change set relative to current `main`**: GitHub reports 101 commits ahead and 7 behind.
- The isolated PR base is itself substantially divergent from `main` (61 ahead, 7 behind).
- Relative to the current isolated base, the candidate is 42 ahead and 2 behind. The PR's 9-file change set is therefore evaluated on top of a non-default integration history.
- Both the current default branch and candidate descend from `5b00c3a...`, but their post-merge-base histories are materially different.

## 3. File-level compatibility observations

### Current `main` since common merge base

The 7 commits on `main` since `5b00c3a...` change documentation only:

- `docs/OPERATING-GUIDELINES.md`
- `docs/architecture/ARNA-ENTERPRISE-IMPLEMENTATION-MASTER-PLAN-001.md`
- `docs/architecture/ARNA-EPMP-001-A1-IMPLEMENTATION-TRACEABILITY-MATRIX-001.md`
- `docs/audit/GITHUB_ACTIONS_STALE_QUEUE_ESCALATION_EVIDENCE_2026-12-22.md`
- `docs/delivery/15-day-implementation-plan.md`
- `docs/delivery/hourly-progress.md`
- `docs/progress/daily/2026-12-21.md`
- `docs/progress/daily/2026-12-22.md`
- `docs/progress/daily/2026-12-23.md`
- `docs/progress/latest.md`

No application source, route, migration, or test file appears in this main-only delta. This is a useful bounded observation, **not proof** that the candidate's older 101-commit history is safe to merge into `main`.

### Candidate Legal Content surface

The candidate comparison against `main` reports 19 changed paths, including:

- Legal Content controllers and services;
- migrations `000004` through `000007`;
- `routes/api.php`;
- Legal Content feature and unit tests;
- two Legal Content workflows and the API design document;
- `database/seeders/Data/PermissionCatalogue.php`.

Direct read of `routes/api.php` confirms that current `main` contains **no Legal Content route declarations**, while the candidate contains both the tenant-scoped `/admin/legal-content` management group and the GET-only `/public/legal-content` public-read group. This means the candidate includes prerequisite Legal Content application surface absent from current `main`, not merely the public-read endpoint delta.

The current PR's own diff against its isolated base is 9 paths: public-read controller/service, migration `000007`, route additions, public-read design doc, CORS/public-read tests, migration regression adjustment, and workflow changes. That narrower PR diff does not describe the full integration delta that would be introduced by targeting `main`.

## 4. A3.7 acceptance evidence remains valid but narrowly scoped

Candidate SHA: `11c52ee5d64810d354309cc8a35975435d81beef`.

Successful exact-SHA workflow:

- [Run #51211618408](https://github.com/akefadaka-git/arna-api/actions/runs/51211618408) — completed successfully on the candidate SHA above.
- SQLite: 28 tests, 187 assertions.
- MySQL 8.0.32: 7 tests, 40 assertions.
- Aggregate: 35 tests, 227 assertions; zero failures, errors, or skips.
- SQLite JUnit artifact: [17615250801](https://github.com/akefadaka-git/arna-api/actions/runs/51211618408/artifacts/17615250801), ZIP SHA-256 `2e95ccebef0c72e913658120642e7df098c6074ed4cf43e682afd3a4f5b08428`.
- MySQL JUnit artifact: [17613383035](https://github.com/akefadaka-git/arna-api/actions/runs/51211618408/artifacts/17613383035), ZIP SHA-256 `87fa073e4b00be699ae2f311a35a7e8a73513fff485bad3839e78ca38431c6f5`.

This proves the candidate's recorded regression suite on its tested checkout. It does **not** prove merge compatibility against current `main`, and it does not constitute independent security assurance.

## 5. Gate assessment

| Gate | Status | Required evidence |
|---|---|---|
| R1 — Release-base compatibility | **OPEN / BLOCKING** | Reconcile full candidate history and prerequisites against current `main`; resolve base-SHA discrepancy; inspect route, middleware, tenancy, authorization, migrations, model and service contracts on the intended integration base. |
| R2 — Independent security assurance | **OPEN / BLOCKING** | Separate security review and exact-SHA evidence for public-read isolation, host/origin binding, authority and source-instrument enforcement, approvals/publication lifecycle, integrity/hash checks, payload allow-list, and negative cases. |
| R3 — API/App integration and source activation | **BLOCKED** | Contract parity and Owner authorization for source cutover after R1/R2. Static frontend remains authoritative. |

## 6. Decision and safe next step

1. **Do not retarget PR #403 to `main` yet.** The 101-ahead/7-behind relationship and missing Legal Content routes on `main` make a direct retarget unsupported by the current evidence.
2. Keep PR #403 draft/open on its existing base and keep candidate SHA `11c52ee5...` unchanged.
3. Perform a bounded integration-base reconciliation: identify which of the isolated base's 61 commits are required prerequisites, compare those commits with current `main`, and establish a reviewed integration plan that does not import unrelated history.
4. After an approved integration base is established, rerun the full exact-SHA acceptance and separately execute the security-assurance gate.
5. No merge, deployment, production migration, API source activation, host binding, publication, or frontend source cutover is authorized by this record.

**Read-only assessment result:** PR #403's tested candidate is retained, but release-base compatibility is **not accepted**. The immediate next step is prerequisite/history reconciliation, not a branch mutation.
