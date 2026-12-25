# Authoritative GitHub Actions Execution Policy

**Status:** Mandatory repository operating policy  
**Scope:** `main` and every pull-request branch that is an active merge candidate  
**Effective:** Canonical on `main` from the commit that adds this document; candidate branches must carry the same policy revision before their validation is started.

## Non-negotiable execution rules

1. Before any workflow or job execution action, inspect the repository's current Actions runs and the target run's jobs. Record the target commit SHA and each relevant job's state.
2. Never start a broad or batch workflow when the required validation can be performed by a single job or narrowly scoped workflow.
3. Never rerun a passed job, a successful workflow, or a completed job merely to refresh evidence.
4. When a job fails, inspect that job's logs and exact-SHA evidence. Correct the demonstrated defect before retrying.
5. Retry only the individual failed job. Do not rerun the whole workflow or all failed jobs as a batch.
6. After a source correction, retry only failed checks directly affected by that correction. Do not rerun successful, unrelated, or unaffected jobs.
7. Do not launch duplicate or superseding workflows while equivalent work is queued or running. Wait for or inspect the existing execution rather than creating another batch.
8. Preserve successful job evidence and artifacts. A new commit does not invalidate historical evidence for the old SHA, but it must not be represented as validation of the new SHA.
9. If the available GitHub interface cannot target the specific failed job, stop and report the limitation. Do not substitute a whole-workflow rerun.
10. No merge, deployment, production database operation, destructive cleanup, or branch deletion is authorized by this policy.

## Required preflight record

Before an execution action, establish:

- repository and target branch;
- exact commit SHA;
- workflow run ID and URL, if retrying an existing run;
- queued and in-progress runs that overlap the requested validation;
- exact target job ID and current conclusion;
- evidence that the target job failed and has not already been retried successfully;
- why the proposed check is affected by the source correction.

If any item cannot be verified, do not start the action.

## Merge-candidate propagation

- `main` is the canonical policy source.
- Every pull request actively being prepared for merge must contain the same policy document and compatible workflow controls before its checks are initiated.
- Reconcile each candidate against the current `main` policy revision; do not mass-update every historical or inactive branch.
- A candidate that lacks the policy is not ready for validation or merge. Propagate the policy in a focused commit, then verify the exact resulting SHA.
- When a candidate conflicts with the canonical policy, stop and reconcile deliberately; do not overwrite candidate-specific workflow logic blindly.

## Enforcement boundary and GitHub limitation

GitHub Actions workflow YAML does not provide a universal guard that prevents a user or token with Actions write permission from calling GitHub's rerun API for a passed job or an entire workflow. Matrix `fail-fast` only cancels queued/in-progress matrix siblings after a failure; it does not enforce this policy.

Therefore:
- The execution operator must use the single-job rerun operation only after the preflight above.
- Repository administrators should limit Actions write permission to trusted operators and review GitHub rulesets/branch protection and app permissions.
- Do not claim technical prevention of reruns unless repository-level permission controls have been inspected and verified.
- If the connected GitHub integration cannot inspect or change the relevant repository permissions/rulesets, record that as an administrative enforcement gap; do not pretend it is closed.

## Change and validation discipline

Policy changes must be made in a focused commit. Avoid triggering broad validation for documentation-only policy changes. When validation is necessary, select only the smallest relevant check and inspect run state before invoking it. Any required check that cannot be run without a broad batch must be reported as blocked rather than run contrary to this policy.
