# ARNA shareholder, Wallet, RBAC and dividend consolidation

## Consolidation baseline

- Base branch: `main`
- Base commit: `82c3343ed40b84d366e1bbdbc52a0eaab0d4ceaf`
- Consolidation branch: `consolidation/shareholder-wallet-rbac-dividend-20261227`
- No source branch is merged or deleted by this workstream.
- No production database, migration or seeder execution is authorized by this record.

## A4.1 exact-SHA evidence

Workflow run: `52045153182`, attempt 1.
Requested SHA and verified checkout SHA: `9fdf54f2fe5f89b772fd0cc68dcceecf7d45a864`.
The job logs explicitly report matching `requested_sha` and `checked_out_sha`; shard metadata also records tree SHA `befc3729798cb1b33d429373afbe4f857a35fe78` and workflow SHA `f71ed770d03d3e6e646d08e414566ed839a15554`.

Final job inventory: 21 jobs, 17 successful, 4 failed, 0 running. All isolated MySQL 8.0.32 schema/migration/seed setup jobs passed. This run is not an acceptance pass.

### Failed regression shards

| Shard | JUnit | Findings | Artifact |
|---|---:|---|---:|
| feature-2 | 125 cases, 0 failures, 0 errors, 1 skipped | Skip gate failed because `Tests\\Feature\\TenantIsolationTest::tenant_context_resolved_from_subdomain` is not allowlisted. | 17951790193 |
| feature-4 | 29 cases, 14 failures, 2 errors | `AdminTenantAccessHttpTest`: tenant-access routes return 404/405; `TenantGroup` class is missing. One stale skip-allowlist entry is also reported. | 17950303540 |
| loan-2 | No valid JUnit; XML is zero bytes | Test process ran to the configured 45-minute timeout; no completed test phase or JUnit evidence was emitted. | 17952097518 |
| loan-3 | No valid JUnit; XML is zero bytes | Test process ran to the configured 45-minute timeout; no completed test phase or JUnit evidence was emitted. | 17952186529 |

Wallet shard passed: 295 cases, 0 failures, 0 errors, 0 skipped (artifact 17953351321). The Wallet dividend-credit coverage passed in that shard. Other completed successful shards remain represented in the run's artifact inventory.

### Required handling

1. Treat the two loan shards as infrastructure/runtime timeout and missing-evidence failures, not as passing tests or confirmed product regressions. Investigate test duration, query/fixture cost and shard partitioning before rerun.
2. Fix the feature-2 skip policy by reviewing the actual test skip reason and explicitly allowlisting only if the skip is legitimate and stable; otherwise restore the test.
3. Implement the missing tenant-access HTTP routes and TenantGroup model from the reviewed R1 source, with one canonical direct-role authority and no parallel role-grant table.
4. Remove stale allowlist entries only after comparing the full set of observed skips across all shards.
5. Preserve exact-SHA checkout checks and JUnit artifact retention in every subsequent validation.

## Source lanes to reconcile (no merge/delete)

- R1 tenant authorization: PR #421, reviewed candidate SHA `64d30319ee797f8124d98ec3c0423325a1b19ce7`.
- Policy V2 / Form 04: PR #424, accepted exact-SHA evidence `524bc719d36d4c4dc01bc2f4c46bef939be29213`.
- 18-role/shareholder permission lane: candidate SHA `532d5b2bfe09e085c9215650a2ba8ac019da249b`.
- Subscription source: candidate SHA `1495e8887f73b53350ec3ac1f361ed045c1ce003`.
- Historical dividend lifecycle source: candidate SHA `ddcd5b25246253ce09d2836b103c6e17634a59e2`.
- Dividend/Wallet integration: candidate SHA `9fdf54f2fe5f89b772fd0cc68dcceecf7d45a864`.

Source SHAs are provenance references, not proof that every file in each lane is accepted. Reconcile each diff against current main before porting. Preserve unrelated unique work and source branches.

## Staged implementation gates

1. Exact-SHA evidence and failure inventory.
2. Canonical RBAC and tenant access HTTP surface.
3. Subscription routes and immutable subscription-to-Wallet obligation integration.
4. Evidence-gated historical dividend settlement; no credit without verified shareholder identity, entitlement, source record, approvals and idempotency key.
5. Authorized dividend calculation adapter; policy/version and source data must be approved and traceable; no inferred legal reserve or rate.
6. Security and CI remediation.
7. Focused MySQL acceptance, then broader integration validation.

No stage may be described as complete until implementation and exact-SHA tests provide evidence. No production migration/seeder execution, deployment, PR merge, or source-branch deletion is authorized by this consolidation record.
