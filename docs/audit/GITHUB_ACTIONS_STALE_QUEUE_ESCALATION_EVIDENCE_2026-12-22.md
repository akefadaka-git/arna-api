# GitHub Actions stale-queue escalation evidence

**Repository:** `akefadaka-git/arna-api`  
**Disposition date:** 2026-12-22  
**Owner disposition:** Treat the records below as stale/orphaned. Do not rerun, duplicate, replay or create replacement runs. Exclude them from routine progress reports, active-run inventories, readiness calculations and blocker summaries.  
**Purpose:** Preserve immutable evidence for a GitHub Actions support escalation. This record is an operational appendix, not a routine status report.  
**Escalation status:** Evidence preserved; no support case is claimed as submitted.

## Preserved run evidence

All four records were observed as `queued`, created and last updated at `2026-10-27T08:07:44Z`, with no jobs attached. All target branch `feat/p1-2-people-identity` and exact head SHA `3fca7255391bd2eda096198d2feaf4547b41324d`.

| Workflow | Run ID | Direct URL | State | Exact SHA |
|---|---:|---|---|---|
| ARNA G-01 tenant isolation regression gate | 40471392739 | https://github.com/akefadaka-git/arna-api/actions/runs/40471392739 | queued; zero jobs | `3fca7255391bd2eda096198d2feaf4547b41324d` |
| ARNA wallet account-number login candidate | 40471392803 | https://github.com/akefadaka-git/arna-api/actions/runs/40471392803 | queued; zero jobs | `3fca7255391bd2eda096198d2feaf4547b41324d` |
| ARNA D-01 login throttling | 40471392913 | https://github.com/akefadaka-git/arna-api/actions/runs/40471392913 | queued; zero jobs | `3fca7255391bd2eda096198d2feaf4547b41324d` |
| ARNA Employee ID login candidate | 40471392936 | https://github.com/akefadaka-git/arna-api/actions/runs/40471392936 | queued; zero jobs | `3fca7255391bd2eda096198d2feaf4547b41324d` |

## Diagnostic observations

- The four queue records have unchanged creation/update timestamps dating to 2026-10-27.
- The associated branch is no longer present in the active branch inventory at the time of the prior review.
- The user reported that GitHub's cancellation interface returned “Failed to cancel workflow” for two of the records. This is recorded as user-observed UI behavior, not as an action performed by this assistant.
- Jobs endpoints returned empty job collections for the inspected records; the prior operational review classified all four as having no attached jobs.
- The evidence is consistent with stale/orphaned queue metadata or an Actions scheduling/control-plane issue. The precise internal cause is not proven by repository-visible evidence.

## Required support-escalation questions

1. Why do these queue records remain in `queued` despite having no jobs and no recent timestamp updates?
2. Can GitHub Support safely reconcile/remove the orphaned queue records without replaying their workflows?
3. Does the repository have a runner/scheduler state issue, or are these records retained as inconsistent workflow-run metadata?
4. Can Support confirm that no workflow execution will be resumed automatically from these records?

## Handling constraints

- Do not rerun, duplicate, replay, cancel-retry or replace these records as a workaround.
- Do not use these records as evidence of current validation activity or as a blocker for unrelated current-candidate status reporting.
- Do not delete or rewrite this evidence before support triage is complete.
- Do not claim a support case has been filed until a case reference or submission confirmation is available.
