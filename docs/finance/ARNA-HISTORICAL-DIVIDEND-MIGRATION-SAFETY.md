# ARNA historical dividend migration safety

## Scope

This note covers the dividend calculation-mode migration and the append-only historical payment/adjustment ledger introduced by A3.1.

## Data-preservation guarantees

- Historical manual entitlement source values remain preserved. The original gross amount is stored separately and is not overwritten by an approved adjustment.
- Approved payment and adjustment records are append-only. Database triggers reject mutation or deletion after final approval/rejection.
- Unknown historical share quantity, withholding or net values remain unknown. They are not inferred or backfilled from current holdings or tax rules.
- The historical ledger records actual payment dates, references, methods, evidence, maker/checker identities and reconciliation snapshots.
- Cross-tenant reads are scoped by the trusted tenant context; a record belonging to another tenant is returned as not found.

## Rollback policy

The migration `down()` methods deliberately refuse destructive rollback when historical dividend data has been recorded. This is intentional: removing the new columns or ledger tables would destroy source entitlements, payment evidence, adjustment history or reconciliation state.

After historical imports or payment/adjustment records exist:

1. Do not run a routine migration rollback or manually drop the new tables/columns.
2. Prefer a forward-only corrective migration for application defects.
3. If a full rollback is unavoidable, restore a verified full database backup from before the migration/import, during an approved maintenance window. A partial table restore is not sufficient because distributions, items, payments, adjustments, audit rows and related finance records must remain consistent.
4. Reconcile the restored database against the backup manifest and record the recovery decision/evidence.

## Production readiness gate

Before any production migration:

- Confirm all exact-SHA PHPUnit, MySQL 8.0.32 Finance/dividend, clean-install and concurrency gates pass.
- Take a full Plesk-managed database backup and verify that it is readable and restorable in a non-production environment.
- Capture the production migration inventory and current database version before applying the release.
- Deploy the exact reviewed API artifact through the approved Plesk manual process; do not deploy from an unverified branch head.
- Apply migrations only through the approved Plesk-supported application task mechanism, then verify migration status, historical distribution reads, payment/adjustment authorization, tenant isolation and audit evidence.
- Keep the backup until post-deployment reconciliation and the agreed observation period are complete.

No production migration, seed, historical import or deployment is authorized by this document. It defines safeguards only.
