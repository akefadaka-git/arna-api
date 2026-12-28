# ARNA PR Validation Coordinator and Gate Deduplication

Status: **plan-only coordinator design implemented; execution intentionally disabled**.

## Goals

- Select validation from the actual PR base-to-head file diff, not overlapping workflow-local path filters.
- Preserve domain assurance while avoiding duplicate suites and database bootstraps.
- Execute selected gates serially (maximum parallel gates: 1) until evidence supports bounded fan-out.
- Reuse passing evidence only when commit SHA, workflow definition, relevant inputs and dependency lock state are unchanged.
- Isolate every PR by PR number and exact head SHA. PR #433 must not share PR #432's concurrency or evidence key.

## Gate registry

| Gate | Trigger scope | Deduplication / ordering |
|---|---|---|
| Static preflight | PHP, Composer, PHPUnit and tooling configuration | First; one lint/validate/audit pass |
| Tenant authorization | Auth, RBAC, tenancy, middleware, tenant migrations/seeders and related tests | After static preflight |
| HTTP contracts | Routes, controllers and API/HTTP contract tests | After static preflight; folded into full suite for global runtime changes |
| Business MySQL integration | Shareholder, Wallet, Finance, dividends, Governance, Loan and Documents | One MySQL environment and one serialized integration slot |
| Clean-install migrations | Migrations, seeders, migration framework and dependency changes | One clean-install/migration gate, never one per domain |
| Full PHPUnit suite | Global bootstrap/provider/runtime or test-harness changes | Supersedes focused PHPUnit domain gates; never runs alongside them |

The planner records exact changed files responsible for each selected gate. Workflow-definition-only changes do not imply application-domain tests unless the changed file is the coordinator, planner, or gate definition itself.

## Execution DAG

1. Scope resolution — exact PR base/head, merge-base diff, deterministic file classification.
2. Static preflight — syntax, Composer validation and dependency audit when applicable.
3. Authorization and HTTP checks — only when their path rules match.
4. Business MySQL integration — one database bootstrap; affected domain suites run in deterministic order.
5. Clean-install/migration gate — one fresh schema and seed validation when schema inputs changed.
6. Full suite — only for global runtime/test-harness changes; suppress overlapping focused PHPUnit gates.
7. Evidence reconciliation — exact SHA, test counts, JUnit, logs, workflow definition hash and input fingerprint.

A failed prerequisite blocks dependent gates. Retry only a failed gate after a relevant fix or explicit retry. Never rerun a completed passing gate with an identical evidence key.

## Evidence reuse key

gate_id + head_sha + workflow_file_sha + relevant_input_fingerprint

Relevant inputs include Composer lockfile, PHP/runtime matrix, PHPUnit configuration, migrations, seeders, test files and scripts invoked by the gate. A changed workflow definition invalidates only its own gate, not unrelated domain evidence.

## Concurrency and PR isolation

- One coordinator run per PR number; newer commits supersede only older coordinator runs for that same PR.
- Gates inside one coordinator execute sequentially.
- PR #433 has its own PR key and is not cancelled or serialized behind PR #432.
- No repository-wide concurrency group: GitHub's single-pending-run behavior could otherwise replace required validations.

## Safe rollout

The companion workflow is deliberately workflow_dispatch and **plan-only**. It requires explicit base/head SHAs, uploads a JSON plan, and does not dispatch tests. This permits review of the scope map and dedup decisions before enabling the execution adapter. Existing validation workflows remain available for independent/manual use during this design stage.

## PR #432 expected selection

PR #432 changes tenant/RBAC, Shareholder, Wallet, Finance, Governance, Loan, migrations/seeders and related tests. Its plan should select static preflight, tenant authorization, one consolidated business MySQL integration and one clean-install/migration gate. HTTP contracts are selected only when changed route/controller/API contract files match.

It should not launch separate full-suite, A5-shard, per-domain duplicate MySQL, or unrelated login/document/election workflows merely because a broad shared path such as database/migrations/**, routes/api.php or tests/Feature/** changed.

## Acceptance criteria before execution is enabled

- Planner tests cover every path rule, deleted/renamed files and empty diffs.
- PR #432 plan is reviewed against the exact changed-file inventory.
- A simulated PR #433 plan selects static preflight, Governance/election regression, and clean-install/migration validation because its diff includes PHP source/tests and Governance migrations; it retains independent concurrency/evidence keys and does not join PR #432 execution.
- Every execution gate has a documented command, required services, artifacts, dependency edges and unique test ownership.
- Evidence-reuse tests prove workflow-file or input changes invalidate only affected gates.
- No execution batch starts until these checks pass.
