# Production identity and shareholder initialization

## Status

A3 implementation specification. This document does not authorize or perform production writes.
The reference-only `ArnaBaselineSeeder`, demo seeders, and demo register remain unchanged.

## Non-negotiable boundaries

- Never invoke `ArnaCoreSeeder`, `AdminUserSeeder`, `ShareholderSeeder`, `UserFactory`, or the static `ShareholderRegister` for production initialization.
- Never delete, truncate, detach, overwrite, deactivate, or reset an existing user, Person, shareholder, tenant membership, role, permission, holding, certificate, credential, or audit record.
- Never generate a password, PIN, OTP, recovery code, or email-verification state as part of identity import.
- Never create an account merely because a person or shareholder is present in the statutory register.
- Never infer a Person-to-User, Person-to-shareholder, representative, tenant, role, or ownership relationship from names, email similarity, row order, or demo identifiers.
- Share classes, par value, share quantity, paid-up amount, voting rights, and holdings are outside this workflow and require their own approved authority and ledger process.
- No production write is performed by A3 development or its CI tests.

## Required import manifest

Every proposed record must carry:

- `source_reference`: immutable source document/register identifier and revision/date;
- `source_record_key`: exact source row identifier;
- `record_type`: `individual` or one of the approved legal-entity ShareholderType values;
- the exact bilingual name fields present in the source;
- `tenant_id`: explicit, previously established tenant identifier;
- `shareholder_number`: exact statutory register identifier, never generated;
- optional `existing_user_id`, `existing_person_id`, and `representative_user_id`, each explicitly reconciled to a persisted record;
- `disposition`: `insert`, `link`, or `skip`, with a reason and evidence reference.

The manifest must be reviewed before execution. A missing source key, source reference, tenant, register identifier, valid type, or disposition is a hard error. Duplicate source keys or duplicate shareholder numbers are hard errors. The same natural person appearing in multiple source rows must be resolved by an authoritative identity key; names are not a matching key.

## Execution order

1. Read-only preflight: verify the deployed schema, migration state, current main/deployed SHA, tenant, and required tables/columns.
2. Snapshot existing users, people, shareholders, account links, tenant access, memberships, and relevant audit records. Produce stable counts and duplicate reports.
3. Validate the manifest and resolve every source record to exactly one explicit disposition.
4. Create missing canonical Person records only from authoritative natural-person source rows. Use the existing Person identity lifecycle service so tenant visibility and mandatory audit events are recorded.
5. Link an existing account only when the manifest supplies the exact user ID and the authorized account-link lifecycle operation accepts it. Account provisioning and credential establishment are separate workflows.
6. Create shareholder identity rows from the authoritative register only. Individual rows represent natural persons; legal-entity rows must never receive a Person link or direct user link. Legal entities require an explicitly verified representative under the shareholder domain contract.
7. Link individual shareholder rows to Person only through the audited Person identity lifecycle operation, with explicit source reference and reason. A direct User association must be consistent with the Person's account association.
8. Do not create tenant memberships, roles, permissions, share classes, holdings, certificates, or financial ledger entries in this workflow.
9. Reconcile post-state read-only against the manifest and pre-state. Every inserted or linked row must map to one source record and an audit event. Every pre-existing row outside the approved delta must remain unchanged.

## Transaction and idempotency requirements

- Each source record is processed in a transaction with row-level locks for existing identity and register rows.
- The importer is insert/link/skip only. It has no update, delete, detach, deactivate, or reset path.
- A repeat run must detect the same source record and persisted target and return `already_applied`; it must not rewrite names, credentials, account links, memberships, or shareholder state.
- A conflicting existing identifier, a target already linked elsewhere, a tenant mismatch, an ambiguous identity, a missing audit event, or any failed invariant aborts that record's transaction and marks the batch incomplete.
- Database uniqueness constraints remain the final concurrency guard. A uniqueness conflict is reconciled as a conflict, not silently retried as an update.
- Batch execution must report inserted, linked, skipped, already-applied, and rejected counts plus source keys and reasons. No secrets or credential material may appear in logs.

## Required verification before any separately authorized production execution

- Disposable MySQL clean-install and upgrade-path tests.
- Idempotent second-run test with byte-for-byte unchanged existing identity/account fields.
- Duplicate source key and shareholder number rejection.
- Concurrent duplicate import test against MySQL uniqueness constraints.
- Tenant-isolation and cross-tenant-link denial tests.
- Individual/legal-entity separation tests.
- Account-link consistency and representative validation tests.
- Mandatory audit-event failure rollback test.
- Partial-batch failure and recovery/replay tests.
- Read-only pre/post reconciliation proving no unrelated records or financial tables changed.

## Production boundary

A3 and A4 may implement and verify code and tests only. Production import, seeding, migration execution, or any live database mutation requires a separate A5 instruction that identifies the exact approved manifest, exact target, backup/recovery evidence, and permitted delta. Plesk deployment remains the user's responsibility.

## Implemented A3 importer contract

The A3 code path is an explicitly invoked application service, not a seeder, Artisan command, HTTP endpoint, scheduled task, or deployment hook:

- `App\\Domain\\Identity\\ProductionIdentityManifest` performs side-effect-free structural validation.
- `App\\Domain\\Identity\\ProductionIdentityImporter` processes each record in its own transaction and returns inserted, linked, skipped, already-applied, and rejected counts.
- `production_identity_import_records` stores the tenant, immutable source reference/key, canonical record hash, disposition, resulting Person/shareholder IDs, actor, evidence reference, reason, and timestamps. A unique tenant/source/key constraint prevents duplicate application.
- Exact replay with the same hash returns `already_applied`. Reuse of a source key with changed content is rejected; it is never treated as an update.
- Shareholder creation uses `ShareholderService::registerWithStatutoryNumber`, which reuses the domain's type/name/account validation and domain event lifecycle while preserving the exact supplied statutory number.
- Individual inserts require an existing active User with active membership in the target tenant. Person creation and account association use `PersonIdentityService`; the importer cannot create an account or credential.
- Legal-entity inserts require an existing active representative User with active membership. They create no Person and no direct user link.
- Existing individual Person/shareholder linking requires both explicit IDs and matching existing User associations; `PersonIdentityService::linkShareholder` enforces the tenant, permission, and audit lifecycle.
- The actor must be active, an active member of the target tenant, and hold tenant-scoped `people.manage`. New shareholder rows additionally require tenant-scoped `shareholder.create`. Account association changes additionally pass the existing global `people.account-link.manage` check in `PersonIdentityService`.
- Statutory shareholder numbers are accepted exactly in the established `SH-<digits>` form. The importer does not allocate or rewrite them. It reserves the numeric sequence permanently and advances the tenant sequence monotonically. Import fails closed while any existing shareholder in the tenant remains unnumbered.
- Each successful insert/link/skip requires a persisted security event in the same transaction. Audit failure rolls the record back.
- The importer does not write tenant memberships, role/permission pivots, account credentials, share classes, holdings, certificates, or financial ledgers. It is not wired into baseline/demo seeders.

## A3 test coverage added

`ProductionIdentityImporterTest` covers individual insertion using an existing account, replay idempotency, changed-source conflict rejection, legal-entity representation without Person creation, explicit linking of an existing Person/shareholder pair, and mandatory-audit rollback. Unit tests cover manifest validation, duplicate keys/numbers, legal-entity name requirements, explicit existing-account/link requirements, and JSON-root validation. Feature tests cover tenant membership denial, missing `shareholder.create` authority, skip-only provenance, legacy-number reconciliation blocking, and monotonic preservation of existing number reservations.

These tests are source additions only until executed by CI. The MySQL-specific concurrency, clean-install, migration-upgrade, and full regression gates remain required in A4 against the final exact commit SHA.
