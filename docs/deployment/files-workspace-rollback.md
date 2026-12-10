# Files workspace rollback and recovery

## Production safety rule

The Files workspace migration is additive, but its down() operation is destructive after the feature has been used. It drops folder, permission, tag, favorite, share, and share-event tables and removes files.folder_id. Do not run php artisan migrate:rollback against a production database containing Files workspace data as a routine application rollback.

## Before first production deployment

1. In Plesk, open the maalearna.com.et subscription and select the arna database in phpMyAdmin.
2. Export the database using the SQL export format. Keep the export outside the web document root.
3. In Plesk File Manager, make a backup copy of the configured file-storage directory, including all tenant file objects.
4. Record the deployed API commit SHA, migration batch, and the timestamp of both backups.
5. Deploy the application and run the additive migration only after the database and storage backups are confirmed.

## If the application release must be rolled back after workspace use

1. Do not run the migration down() method.
2. Restore the previous application release while leaving the additive schema in place. The prior application release can ignore the new tables and nullable files.folder_id column.
3. Keep the database and storage backups intact until the previous release is verified.
4. If a full schema/data rollback is explicitly required, restore the database and storage backups together to a controlled recovery point. Restoring only the database or only storage can break file references.
5. Verify file counts, storage object availability, tenant ownership, and the latest migration state before reopening access.

## Pre-production migration verification

The CI clean-install MySQL gate must verify migration up, schema invariants, repeatability, and migration records. A separate disposable database may run migrate:rollback and re-apply the migration to verify structural reversibility. Never use a live production database for that rollback rehearsal.

## Tenant consistency

The migration uses composite tenant/resource foreign keys for folder parents, folder permissions, file-folder assignments, file-tag assignments, favorites, and shares. Share-event resource references remain nullable single-column foreign keys so audit events survive resource deletion; application writes must continue to derive both tenant and resource IDs from the same tenant-scoped record.