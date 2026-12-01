# ARNA API — A4 Exact-SHA Verification Record

**Record status:** Preserved verification evidence  
**Verification decision:** The recorded gates passed. This record does **not** decide deployment readiness or authorize merge/deployment.  
**Repository:** `akefadaka-git/arna-api`  
**Branch:** `fix/exact-sha-phpunit-regressions`  
**Candidate SHA (all listed runs):** `b5252174ccd348772db25291d832f276083786e4`  
**Verification date:** 2026-12-01 (UTC run timestamps)

## 1. Exact-SHA run results

| Gate | Run / job | Result | Evidence |
|---|---|---|---|
| Full PHPUnit (Unit, Feature, Domain) | [Run #46558520410](https://github.com/akefadaka-git/arna-api/actions/runs/46558520410), job `142339643970` | Passed | Exact candidate SHA checked out; full suite and report upload completed successfully |
| Fresh disposable MySQL migration test | [Run #46558520372](https://github.com/akefadaka-git/arna-api/actions/runs/46558520372), job `142339643642` | Passed | Terminal job status `completed / success`; all 145 job steps completed successfully |
| Wallet migration compatibility — MySQL | [Run #46558520401](https://github.com/akefadaka-git/arna-api/actions/runs/46558520401), job `142339643872` | Passed | Migration compatibility and tenant-integrity regressions/rollback |
| Wallet migration compatibility — MariaDB | [Run #46558520401](https://github.com/akefadaka-git/arna-api/actions/runs/46558520401), job `142339644085` | Passed | Migration compatibility and tenant-integrity regressions/rollback |
| TOTP MFA migration — MariaDB | [Run #46558520103](https://github.com/akefadaka-git/arna-api/actions/runs/46558520103), job `142339642716` | Passed | TOTP migration tests and rollback |
| TOTP MFA migration — MySQL | [Run #46558520103](https://github.com/akefadaka-git/arna-api/actions/runs/46558520103), job `142339642947` | Passed | TOTP migration tests and rollback |

The run records above were checked against the exact candidate SHA. The compatibility runs were pull-request-triggered; they were not manually dispatched using `workflow_dispatch`.

## 2. Clean-install checks

Run #46558520372 verified the exact checkout (`Expected SHA` and `Actual SHA` both equal the candidate SHA), PHP syntax, locked Composer dependencies, and the disposable MySQL migration lifecycle. The terminal job summary reports every step completed successfully, including:

- All registered migrations on an empty disposable MySQL database.
- Second migration execution (idempotence).
- Fresh migration and seed verification.
- Non-destructive ARNA baseline repeatability and Owner grant preservation.
- Organization table verification after fresh migration and seed.
- Document workflow, signature, immutable evidence, and independent-session issuance concurrency regressions.
- Executive Overview frozen-audience, role-grant, Finance widget contract, fresh-authorization, and tenant-isolation tests.
- No pending migrations and stable migration record count.
- Independent-connection Loan repayment concurrency regression.
- Composer security advisory gate: `No security vulnerability advisories found.`
- Synthetic posted financial fixture and isolated synthetic-data MySQL backup/restore rehearsal.
- Migration-status and verification-evidence artifact uploads.

The artifact's migration status lists all 115 migrations as `Ran`. The evidence records 161 tables and 543 foreign keys.

## 3. Backup/restore evidence

The isolated CI rehearsal used a synthetic posted journal with two balanced lines: debit `125.2500` and credit `125.2500` (ETB). Source and restored manifests match on all recorded fields:

- `table_count=161`
- `migration_count=115`
- `journal_count=1`, `posted_journal_count=1`
- `journal_line_count=2`, `posted_journal_line_count=2`
- debit and credit totals both `125.2500`
- `finance_audit_count=2`, `outbox_count=1`, `inbox_count=0`
- `foreign_key_count=543`
- Journal-row and journal-line SHA-256 manifest values match between source and restored databases.

**Synthetic SQL backup SHA-256:** `d2926320448ef0440cc61645be4469adb822c0b3c87408cc31a845a07eedc65f`  
**Scope:** disposable CI MySQL data only; no production data, secrets, hosts, or production backups.

## 4. Preserved artifact

GitHub Actions artifact: [`arna-clean-install-evidence-46558520372`](https://github.com/akefadaka-git/arna-api/actions/runs/46558520372/artifacts/15445676356)  
Artifact ID: `15445676356`  
Artifact ZIP SHA-256: `110ba58c520eb5634bcefef429a10bf04669f7bda040229141ce1b150106a4ee`  
Artifact contents (7 files):

1. `clean-install-evidence.txt`
2. `migration-status.txt`
3. `arna-a4-synthetic-backup.sql`
4. `arna-a4-backup-sha256.txt`
5. `arna-a4-source-manifest.txt`
6. `arna-a4-restored-manifest.txt`
7. `arna-a4-restore-evidence.txt`

The artifact was downloaded and inspected. Its archive digest was independently checked after download and matches the digest reported by GitHub Actions. The original ZIP remains preserved as the GitHub Actions artifact linked above; it is not converted or re-encoded in this repository record.

## 5. Scope boundary and disposition

- This is an **A4 verification record** for the exact candidate SHA above.
- No source changes were made during this verification.
- No merge, deployment, or production mutation was performed or authorized by this record.
- **Deployment readiness remains explicitly UNDECIDED.** Passing the listed CI gates is evidence, not a deployment-readiness decision or deployment authorization.
