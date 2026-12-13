# ARNA Dashboard A3 W1.2 — Exact-SHA Acceptance Record

Date: 2026-12-13  
Repository: `akefadaka-git/arna-api`  
Branch: `feat/dashboard-a3-w0-w1-api-2026-12-13-r2`  
Accepted candidate SHA: `1cc05caea37ec38fae76002905c0bfa9e73c6fe1`  
Pull request: [#325](https://github.com/akefadaka-git/arna-api/pull/325) (open; not merged)

## Acceptance decision

**W1.2 API runtime contract implementation is accepted for progression to W1.3.** This is a development-stage acceptance record, not authorization to merge or deploy.

## Exact-SHA evidence

| Check | Run | Result |
|---|---:|---|
| Clean-install / fresh disposable MySQL migration verification | [49046045147](https://github.com/akefadaka-git/arna-api/actions/runs/49046045147) | Success |
| API exact-SHA verification | [49046045253](https://github.com/akefadaka-git/arna-api/actions/runs/49046045253) | Success (3 jobs) |
| Full PHPUnit suite | [49046045060](https://github.com/akefadaka-git/arna-api/actions/runs/49046045060) | Success; 2,432 tests, 10,273 assertions, 38 skipped |
| Document issuance / MySQL verification | [49046045200](https://github.com/akefadaka-git/arna-api/actions/runs/49046045200) | Success |

The clean-install run's job checked out and verified the exact candidate SHA above. It completed **80/80 steps**, with **zero failed steps and zero skipped steps**. Its complete job log was retrieved after completion (423,844 characters / 4,768 lines).

### Clean-install / migration evidence

- Fresh disposable MySQL service initialized successfully.
- The workflow verified the expected migration inventory and applied **140 migration records** after `migrate:fresh --seed`.
- The migration count remained **140** after the second migration run; the idempotence assertion passed.
- Fresh migration, default seeding, production-`APP_ENV` seeding, repeatable seeding, Owner-grant preservation, Organization table checks, and no-pending-migrations checks completed successfully.
- Executive Overview frozen-audience/role-grant, tenant/Finance widget contract, and fresh-authorization/tenant-isolation MySQL test groups completed successfully.
- Synthetic backup/restore rehearsal and evidence artifact publication completed successfully.

Artifact: `arna-clean-install-evidence-49046045147`  
Artifact ID: `16646834756`  
SHA-256: `d4052a938c6bef4a1ec7dd3bd4afe3f6754ee6718fbe48d127334f6eee8e55d8`

### Skipped-step accounting

For run `49046045147`, the completed job reported **no skipped workflow steps**. All 80 steps have a completed/success conclusion. The log contains environment-level MySQL zoneinfo import warnings for optional zoneinfo files; these are not skipped Actions steps and did not fail the job.

The separate full PHPUnit run `49046045060` reported 38 skipped tests while the suite itself passed. The individual skip reasons were not available in the evidence inspected for this acceptance record; they are therefore recorded as **not individually classified here**, not assumed harmless or treated as skipped workflow steps.

## W1.2 delivered contract boundary

The accepted API work establishes:
- Dashboard family/provider registry validation and composition contracts.
- Current-permission and active-tenant-membership enforcement.
- Composition status, freshness, lineage, and sanitized provider-failure handling.
- Authenticated read-only family discovery/composition endpoints with private no-store response behavior.
- Executive Overview family registration with an intentionally unconfigured provider returning `unavailable / PROVIDER_NOT_CONFIGURED`; no fabricated business data.
- Entity/currency-required widgets remain hidden until a trusted server-side scope resolver exists; client-supplied scope selection is not trusted.

## Gate and limitations

- The accepted SHA is the exact SHA tested by the clean-install job.
- No API repair was required after the successful run; no replacement candidate SHA was created.
- The 38 skipped PHPUnit tests from run `49046045060` require a separately classified skip audit before any claim that the entire test inventory has zero skips.
- This record authorizes the W1.3 implementation phase only. It does **not** authorize merge, production deployment, or production migrations/seeding.
