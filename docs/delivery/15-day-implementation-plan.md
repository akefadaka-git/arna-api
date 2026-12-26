# ARNA 15-Day Delivery and Deployment Plan

**Repository:** `akefadaka-git/arna-api`  
**Default branch:** `main`  
**Delivery window:** 19 December 2026 – 2 January 2027 (15 calendar days)  
**Timezone for progress records:** Africa/Addis_Ababa  
**Target:** One coherent, release-ready ARNA candidate and a verified deployment handoff by 2 January 2027.

> This is a controlled delivery target, not permission to bypass a failed gate. The 15-day commitment applies to the frozen release-critical scope. P2–P5 backlog and Forms 04–18 must not be called complete unless implemented and accepted. Production Plesk changes, production database migrations and final deployment remain with the authorized operator.

> **Owner authorization update — 2026-12-26:** repository merge and branch cleanup are explicitly authorized for this ARNA API consolidation, subject to exact-SHA acceptance and the repository execution policy. This does not authorize production database migrations, production configuration changes, DNS changes or deployment.

## 1. Delivery rules

1. **One source of truth:** maintain one integration candidate and one evidence ledger. Avoid parallel branches implementing the same authorization or migration lifecycle.
2. **Reuse evidence:** do not rerun a passing exact-SHA job unless its source SHA, environment, dependency set, workflow definition, or relevant code changes. Reuse successful A4.1 candidate evidence where its exact source and fixtures remain unchanged.
3. **Failure-first repair:** on a failed job, inspect the complete job log, raw JUnit XML, skipped-test inventory and artifact digest. Reproduce with the narrowest focused test. Fix only demonstrated causes, run focused regression tests, then run the affected gate. Do not rerun unrelated green jobs.
4. **Exact-SHA acceptance:** record requested SHA, checked-out SHA, workflow run ID/URL, terminal conclusion, PHPUnit totals, assertions, failures, errors, skips and reasons, artifact IDs and independently verified SHA-256.
5. **No silent gate waiver:** every skip has a test name and explicit reason. No unresolved failures/errors, missing evidence or unreviewed schema conflict can be marked passed.
6. **Merge and production boundary:** keep implementation PRs draft until their gates pass. Repository merge and branch cleanup are authorized for this consolidation by the owner on 2026-12-26, but only after exact-SHA acceptance. Production configuration changes, migrations and deployment remain separately gated. Do not use SSH or change production data.
7. **Change budget:** freeze nonessential feature work during the delivery window. Prioritize P0/P1 release blockers, data integrity, security, and required user journeys.
8. **Daily control:** start each day by checking the prior day's exit criteria; end with a dated report, exact SHAs, workflow links/states, blockers, percentage and next action.
9. **Hourly control:** inspect existing in-flight workflows and PR state first. Avoid launching duplicate tests. Publish a concise hourly status in the active project chat and update the rolling repository report only when there is a material state change.
10. **Schedule integrity:** if a critical dependency or gate cannot pass, report the evidence and impact immediately; re-sequence work or revise the delivery date instead of lowering acceptance standards.

## 2. Day-by-day execution plan

### Day 1 — Saturday, 19 December: A4.1 evidence inventory and baseline
**Goal:** establish the canonical MySQL acceptance baseline and stop duplicate test execution.

1. Read current `main`, open PRs, branch heads and all relevant workflow runs.
2. Build an evidence ledger for PR #372, #369 and the post-merge `main` MySQL run. Record exact candidate SHAs and run IDs.
3. Inspect the complete A4.1 full-regression job logs, raw JUnit XML, all skip reasons and artifact checksums.
4. Compare PR #372's successful candidate against its merge base and current `main`; identify only changed files and behavior.
5. Inspect the existing `main` clean-install MySQL run; record terminal state, migrations reached, failures and fixture diagnostics.
6. Classify evidence as reusable, stale, failed, or missing. Do not rerun the already-passing candidate suite without a code/environment change.
7. Produce the Day 1 report and a prioritized list of the minimum integration changes.

**Exit gate:** exact-SHA A4.1 evidence inventory complete; no duplicate run started; divergence and blockers identified.

### Day 2 — Sunday, 20 December: A4.1 reconciliation and MySQL stability
**Goal:** produce one current-main-compatible MySQL candidate.

1. Reconcile the fixture-isolation changes from PR #372 with current `main`; do not merge the stale branch wholesale.
2. Preserve isolated database/schema naming and cleanup guarantees for parallel tests.
3. Verify migration ordering, clean-install behavior, rollback behavior where supported, foreign keys, unique constraints and deterministic seed fixtures.
4. Verify concurrent tests cannot share mutable tenant/user/role fixtures or leave residual rows.
5. Add or adjust only regression coverage required by demonstrated differences.
6. Run focused SQLite/MySQL fixture tests first; reuse green A4.1 evidence for unchanged paths.
7. Run the full focused A4.1 MySQL acceptance once on the reconciled exact SHA.
8. Inspect complete logs/JUnit, skip reasons and artifact checksum.

**Exit gate:** reconciled A4.1 candidate has green focused MySQL evidence and complete artifact/skip proof. If red, retain blocker and use Day 3 contingency.

### Day 3 — Monday, 21 December: Authorization architecture decision
**Goal:** resolve the overlapping PR #373 and #375 designs before further integration.

1. Compare PR #373 and #375 migrations, models, services, route definitions, seeders, permission catalogues and tests.
2. Define one canonical role-assignment lifecycle: assignment identity, tenant/application scope, effective dates, expiry, revocation, grantor, deny overrides and audit trail.
3. Decide whether lifecycle state lives in `user_has_roles`, `user_role_assignments`, or a single explicitly related model; prohibit duplicate authoritative state.
4. Define tenant/global role rules and application/record-level data-scope semantics.
5. Document deny precedence, inactive account behavior, membership requirements, delegation ceiling and last-administrator protections.
6. Define cache keys and invalidation events for role grants, revocations, overrides, membership changes and tenant/application scope changes.
7. Map every sensitive API route and domain policy to its required permission and data scope.
8. Publish the architecture decision in the integration notes before implementation proceeds.

**Exit gate:** approved internal design with one assignment source of truth, migration plan, permission matrix and test matrix.

### Day 4 — Tuesday, 22 December: A3.1 tenant and application authorization
**Goal:** close the proven SQL and tenant-isolation defects.

1. Verify the latest fix to qualified `roles.tenant_id` and `user_has_roles.tenant_id` references.
2. Verify global role checks require both global role scope and global assignment scope.
3. Test tenant A grant accepted in A and rejected in B for role checks, permission checks and API requests.
4. Test application-scoped permissions cannot authorize a different application.
5. Test tenant membership, inactive users, expired assignments and revoked assignments.
6. Test direct deny override precedence over inherited allow.
7. Test global/platform roles separately from tenant-local roles.
8. Run focused tests on SQLite and MySQL where supported; verify no ambiguous-column SQL.
9. Fix only observed failures and record the exact resulting SHA.

**Exit gate:** focused authorization and tenant-isolation tests green on the same candidate SHA.

### Day 5 — Wednesday, 23 December: A3.1 record scopes, audit and cache
**Goal:** prove authorization at the record boundary, not only route level.

1. Enumerate shareholder, finance, governance, HR and tenant-admin records requiring row-level scoping.
2. Implement and test owner/tenant/application/assigned-scope filters in the relevant domain policies and query boundaries.
3. Prove cross-tenant records cannot be read, changed, exported or inferred through list counts/search.
4. Verify role grant/revoke and override changes invalidate relevant authorization caches immediately.
5. Verify audit events are append-only, actor-bound and transactionally consistent with authorization changes.
6. Test audit failure rollback behavior and prevent partially applied grants.
7. Add delegation ceiling and last-active-platform-administrator protections.
8. Verify effective-access inspection exposes the computed reason without leaking another tenant's data.
9. Run focused tests and inspect logs/JUnit.

**Exit gate:** critical record-scope, audit, cache and administrator-safety regressions pass.

### Day 6 — Thursday, 24 December: A3.1 API and Launcher acceptance
**Goal:** finish backend API and Launcher integration using one authorization service.

1. Inventory access-control management endpoints and route middleware.
2. Ensure all management routes require `platform.access.manage` or the appropriate tenant/application-scoped permission.
3. Verify permission catalogue, role assignment, revocation, overrides, data-scope policies and audit endpoints.
4. Ensure Launcher remains available to authenticated active tenant members without a special launcher role.
5. Ensure Launcher lists only active, frontend-ready and authorized applications.
6. Verify Admin, Finance, Shareholders Portal, Workspace and Public app access against the role/application matrix.
7. Test direct URL/API access as well as Launcher visibility; hiding a tile is not an authorization control.
8. Run focused HTTP/API tests, route checks and permission seed reconciliation.

**Exit gate:** API and Launcher share one effective authorization source and all required role/access tests pass.

### Day 7 — Friday, 25 December: Consolidate A4.1 + A3.1
**Goal:** form one integration candidate without duplicate migrations or competing services.

1. Start from the current `main` head and bring in only accepted A4.1 changes.
2. Bring in the single accepted A3.1 authorization design and implementation.
3. Reconcile migration names/order and ensure one schema representation for role assignments.
4. Reconcile permission seeders and catalogue entries; remove duplicate or conflicting grants.
5. Reconcile route ownership and service bindings.
6. Resolve stale branches and stacked PR dependencies; keep audit PRs closed or clearly marked superseded where appropriate.
7. Run static analysis and focused tests for touched files.
8. Produce a merge-base and changed-file inventory for the candidate.

**Exit gate:** one coherent, mergeable integration candidate with no competing schema or authorization lifecycle.

### Day 8 — Saturday, 26 December: Shareholder and governance critical paths
**Goal:** verify the first-release shareholder/governance journeys.

1. Trace shareholder identity, account linking, tenant membership and access policy end-to-end.
2. Verify shareholder register search and cross-tenant isolation.
3. Verify share transaction and ownership history access by authorized roles only.
4. Verify dividend eligibility and approved-date access restrictions.
5. Verify Form 04 candidate intake/approval persistence and its audit history.
6. Verify nomination intake, committee review and final decision permissions.
7. Verify notifications and communication authorization across shareholder, board and executive roles.
8. Run focused domain tests and document any out-of-scope workflow as incomplete.

**Exit gate:** critical shareholder/governance workflows have passing evidence and no cross-tenant leakage.

### Day 9 — Sunday, 27 December: Finance and administration critical paths
**Goal:** verify financial and administrative correctness for the frozen release scope.

1. Verify chart-of-accounts validation and account-code uniqueness.
2. Verify journal balancing, posting controls, period restrictions and audit trail.
3. Verify legal reserve and share-capital calculations against approved rules.
4. Verify historical/manual and automatic per-share dividend modes and eligibility boundaries.
5. Verify Finance reports are permission-scoped and cannot leak across tenants.
6. Verify role/permission administration cannot grant permissions beyond the actor's delegation ceiling.
7. Verify sensitive admin actions are audited and reversible only through controlled compensating actions.
8. Run focused Finance/Admin regression tests and reconcile totals against fixtures.

**Exit gate:** critical Finance/Admin tests pass with auditable calculations and permission boundaries.

### Day 10 — Monday, 28 December: Integration regression and defect closure
**Goal:** close cross-domain defects before final acceptance.

1. Run targeted integration tests covering auth → people → shareholder → finance → governance flows.
2. Inspect every red test and classify root cause; no speculative bulk refactoring.
3. Fix high-priority defects and add a minimal regression for each fix.
4. Verify SQLite and MySQL behavior where the same application path supports both.
5. Verify Amharic and English identity search behavior and tenant filtering.
6. Verify timezone/date boundaries for Africa/Addis_Ababa and Ethiopian/Gregorian date handling where used.
7. Review migration rollback and seeded-data assumptions.
8. Freeze the release-candidate SHA when focused tests are green.

**Exit gate:** release-candidate SHA frozen; all known P0/P1 defects fixed or explicitly release-blocking.

### Day 11 — Tuesday, 29 December: Full A4 exact-SHA acceptance
**Goal:** prove the frozen release candidate using a non-duplicated test matrix.

1. Confirm the candidate SHA is immutable and all included PRs/commits are listed.
2. Run full PHPUnit once on that exact SHA.
3. Run clean-install MySQL once on that exact SHA.
4. Run focused authorization and A4.1 suites only if their final source differs from the last accepted evidence.
5. Verify requested SHA equals checked-out SHA in every job.
6. Inspect complete job logs and raw JUnit XML; reconcile test counts and assertions.
7. Inspect every skip and require explicit reasons.
8. Download each evidence artifact, verify contents and independently recompute SHA-256.
9. Fix any demonstrated failure with a narrow patch; rerun failed/affected gates first and rerun full suites only when the candidate SHA changes in relevant code.

**Exit gate:** full exact-SHA PHPUnit and clean-install MySQL pass; evidence complete and independently verifiable.

### Day 12 — Wednesday, 30 December: Security, migration and restore verification
**Goal:** prove deployment safety and recovery.

1. Review tenant/application/record authorization boundaries and denial behavior.
2. Verify owner-signature binding and replay protection where relevant.
3. Verify membership enforcement, soft-deleted group behavior and audit atomicity.
4. Verify authorization cache invalidation after all permission lifecycle operations.
5. Inspect production migration plan against the accepted schema and migration order.
6. Verify backup contents, encryption settings and restore procedure in a non-production environment.
7. Perform a restore rehearsal and confirm application-level integrity checks.
8. Record rollback steps and the exact point after which rollback requires a forward fix.

**Exit gate:** no unresolved critical security issue; migration and restore rehearsal evidence accepted.

### Day 13 — Thursday, 31 December: Release artifact and configuration validation
**Goal:** prepare a reproducible deployment package.

1. Confirm PHP/Laravel/MySQL compatibility and required PHP extensions.
2. Confirm production-safe environment defaults: debug disabled, correct timezone/locale, secure session/cookie settings and secret handling.
3. Verify build/package contents and exclude test secrets, local files and debug artifacts.
4. Generate release manifest containing exact source SHA, migration list, dependency lock checksum and artifact checksums.
5. Prepare API deployment handoff for Plesk Git and frontend package handoff where applicable.
6. Prepare preflight, post-deploy smoke-test and rollback checklists.
7. Verify domain/subdomain routing and health endpoints without changing production.
8. Record any environment-only assumptions for the operator.

**Exit gate:** deployment package and instructions are complete, reproducible and traceable to accepted SHA.

### Day 14 — Friday, 1 January: A5 readiness review
**Goal:** make a go/no-go decision from evidence, not schedule pressure.

1. Recheck all A4 and security gates against the final candidate SHA.
2. Confirm no open P0/P1 defect, unresolved migration conflict or missing artifact.
3. Confirm backup and restore evidence, rollback procedure and operator checklist.
4. Confirm the production operator's responsibilities and deployment boundary.
5. Review exact release manifest and independently verify checksums.
6. Publish final readiness report with passed/failed/blocked gates.
7. If any mandatory gate is red or unknown, issue NO-GO and a revised critical path.

**Exit gate:** signed-off release readiness or explicit documented NO-GO.

### Day 15 — Saturday, 2 January: Deployment handoff and controlled release
**Goal:** hand over the verified package and support an authorized deployment.

1. Present final source SHA, release manifest, artifacts and checksum ledger.
2. Present migration sequence, preflight checklist, backup/restore evidence and rollback procedure.
3. Repository merges and branch cleanup are authorized under the 2026-12-26 owner instruction, subject to exact-SHA acceptance. Obtain separate explicit authorization before any production action not already approved.
4. Authorized operator performs Plesk deployment and production migrations.
5. Run post-deployment health checks, login, Launcher, tenant isolation and critical Finance/Shareholder/Governance smoke tests.
6. Compare deployed source/version to the approved release SHA.
7. Record deployment time, operator confirmation, smoke-test results and any incident.
8. If production action is not authorized or an external prerequisite is unavailable, keep the package release-ready and mark deployment pending; do not claim production deployment.

**Exit gate:** production smoke tests pass after authorized deployment, or the deployment handoff is complete with a clearly recorded external blocker.

## 3. Daily progress monitoring and reporting

Create one dated report for each day under `docs/delivery/progress/YYYY-MM-DD.md`. Every report must include:

- Reporting date/time and timezone.
- Overall completion estimate and the basis for any change.
- Day number, planned outcome and actual outcome.
- Current phase/gate and readiness.
- Completed actions with evidence.
- Current work and immediate next action.
- Blockers, owner/dependency and impact on the 2 January target.
- PR number, branch and exact SHA for each changed candidate.
- GitHub Actions URL, run number/ID, exact SHA and state for every run mentioned.
- Test totals, assertions, failures, errors, skip counts/reasons and artifact checksum when terminal.
- Decisions made, deferred work and scope changes.

At end of each day, update the rolling summary in `docs/delivery/hourly-progress.md` and the dated report. Never change the overall percentage solely because a commit was made; base it on accepted deliverables and gate evidence.

## 4. Hourly monitoring protocol

At each hourly check during active delivery:

1. Read current `main` SHA, open PR state, candidate branch heads and relevant workflow runs.
2. Inspect existing in-flight jobs before starting anything new.
3. Record only material changes: run started/completed/failed, exact SHA changed, new evidence uploaded, blocker resolved/introduced, PR state changed or gate accepted/rejected.
4. For terminal runs, inspect full logs and JUnit/skip evidence before reporting success.
5. If a run failed, identify the failing job and demonstrated root cause; do not blindly rerun the workflow.
6. Update the rolling report in `docs/delivery/hourly-progress.md` with a timestamped entry when material state changes. Do not create a commit for a no-change poll.
7. Send the user a concise chat report with percentage, readiness, exact-SHA run states, blocker and immediate next action.
8. Never imply that a scheduled check guarantees execution at an exact minute; hourly automation is approximate.

## 5. Overall progress calculation

Use weighted deliverables rather than raw commit counts. Starting weights:

| Workstream | Weight |
|---|---:|
| A4.1 MySQL reliability and evidence | 15% |
| A3.1 authorization and data isolation | 25% |
| Integration consolidation | 15% |
| Shareholder/governance critical workflows | 15% |
| Finance/administration critical workflows | 10% |
| A4 full acceptance and security verification | 10% |
| A5 deployment package and readiness | 10% |
| **Total** | **100%** |

For each workstream, score only accepted exit criteria. Work in progress is not complete; failed or stale evidence does not count as accepted. Overall percentage = sum of workstream weight × accepted fraction. Publish the component scores and evidence basis with every material percentage update. This new weighted model supersedes the older planning-only 46% baseline once the first full assessment is completed.

## 6. Release decision

**GO** only when all mandatory P0/P1, A4.1, A3.1, integration, A4 and A5 criteria have evidence on the final candidate SHA and no unresolved critical blocker remains.

**NO-GO** if any mandatory test is red, exact SHA is unverified, a skip lacks a reason, migration/restore evidence is missing, authorization scope is incomplete, or production prerequisites are unknown.

A 15-day target is not a reason to weaken a security, financial-integrity or data-isolation gate.
