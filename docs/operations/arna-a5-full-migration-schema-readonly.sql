-- ARNA A5 full production migration and schema reconciliation
-- READ ONLY. Intended for phpMyAdmin on the production database.
-- Target schema is explicitly `arna`; confirm it is the correct production schema.
-- Use a dedicated database account with metadata-only visibility where possible.
-- STOP if SHOW GRANTS reveals write, DDL, administrative, or unnecessary application-row privileges.
-- No application rows are selected. No DDL/DML, procedures, temporary tables, or session changes are issued.
--
-- Purpose:
--   1. Capture the production migration ledger (migration names and batches only).
--   2. Capture schema metadata for comparison with the exact reviewed Git commit.
--   3. Identify table/column/index/foreign-key/trigger/event inventory and storage footprint.
--
-- Important:
--   - Run each statement and export/save every result set as CSV or JSON.
--   - Do not post credentials, APP_KEY, personal data, or application table contents.
--   - A migration-history row does not prove that its schema change still exists.
--   - A table count does not prove schema equivalence.
--   - Do not run migrations, seeders, repairs, or any write query as part of this audit.

-- 1. Connection identity and server characteristics.
SELECT
    DATABASE() AS selected_schema,
    CURRENT_USER() AS authenticated_account,
    USER() AS connected_as,
    @@hostname AS database_server,
    VERSION() AS mysql_version,
    @@version_comment AS mysql_distribution,
    @@read_only AS server_read_only;

-- 2. Inspect grants for the account executing this audit.
SHOW GRANTS;

-- 3. Confirm that the target schema and Laravel migration ledger exist.
SELECT
    SCHEMA_NAME
FROM information_schema.SCHEMATA
WHERE SCHEMA_NAME = 'arna';

SELECT
    TABLE_NAME,
    TABLE_TYPE,
    ENGINE,
    TABLE_COLLATION,
    CREATE_OPTIONS
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = 'arna'
  AND TABLE_NAME = 'migrations';

-- 4. Migration ledger: names and batches only.
-- Run only if section 3 confirms the migrations table exists.
SELECT
    migration,
    batch
FROM `arna`.`migrations`
ORDER BY batch, migration;

SELECT
    COUNT(*) AS recorded_migration_rows,
    COUNT(DISTINCT migration) AS distinct_migration_names,
    COUNT(*) - COUNT(DISTINCT migration) AS duplicate_migration_name_rows,
    MIN(batch) AS first_batch,
    MAX(batch) AS latest_batch,
    COUNT(DISTINCT batch) AS batch_count
FROM `arna`.`migrations`;

SELECT
    migration,
    COUNT(*) AS occurrences,
    MIN(batch) AS first_batch,
    MAX(batch) AS last_batch
FROM `arna`.`migrations`
GROUP BY migration
HAVING COUNT(*) > 1
ORDER BY migration;

-- 5. Complete table/view inventory. TABLE_ROWS is an estimate for InnoDB.
SELECT
    TABLE_NAME,
    TABLE_TYPE,
    ENGINE,
    TABLE_ROWS AS estimated_rows,
    AVG_ROW_LENGTH,
    DATA_LENGTH,
    INDEX_LENGTH,
    DATA_FREE,
    TABLE_COLLATION,
    CREATE_TIME,
    UPDATE_TIME
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = 'arna'
ORDER BY TABLE_TYPE, TABLE_NAME;

SELECT
    COUNT(*) AS total_objects,
    SUM(TABLE_TYPE = 'BASE TABLE') AS base_tables,
    SUM(TABLE_TYPE = 'VIEW') AS views,
    SUM(ENGINE = 'InnoDB') AS innodb_tables,
    SUM(ENGINE IS NULL AND TABLE_TYPE = 'BASE TABLE') AS base_tables_without_engine
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = 'arna';

-- 6. Full column inventory, including types, defaults and generated-column metadata.
SELECT
    TABLE_NAME,
    ORDINAL_POSITION,
    COLUMN_NAME,
    DATA_TYPE,
    COLUMN_TYPE,
    IS_NULLABLE,
    COLUMN_DEFAULT,
    CHARACTER_SET_NAME,
    COLLATION_NAME,
    COLUMN_KEY,
    EXTRA,
    GENERATION_EXPRESSION
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = 'arna'
ORDER BY TABLE_NAME, ORDINAL_POSITION;

-- 7. Full index inventory, including uniqueness and column order.
SELECT
    TABLE_NAME,
    INDEX_NAME,
    NON_UNIQUE,
    SEQ_IN_INDEX,
    COLUMN_NAME,
    COLLATION,
    CARDINALITY,
    SUB_PART,
    INDEX_TYPE,
    NULLABLE
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = 'arna'
ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX;

-- 8. Foreign-key constraints and their referenced columns.
SELECT
    kcu.TABLE_NAME,
    kcu.CONSTRAINT_NAME,
    kcu.COLUMN_NAME,
    kcu.ORDINAL_POSITION,
    kcu.REFERENCED_TABLE_NAME,
    kcu.REFERENCED_COLUMN_NAME,
    rc.UPDATE_RULE,
    rc.DELETE_RULE
FROM information_schema.KEY_COLUMN_USAGE AS kcu
LEFT JOIN information_schema.REFERENTIAL_CONSTRAINTS AS rc
    ON rc.CONSTRAINT_SCHEMA = kcu.CONSTRAINT_SCHEMA
   AND rc.TABLE_NAME = kcu.TABLE_NAME
   AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME
WHERE kcu.TABLE_SCHEMA = 'arna'
  AND kcu.REFERENCED_TABLE_NAME IS NOT NULL
ORDER BY kcu.TABLE_NAME, kcu.CONSTRAINT_NAME, kcu.ORDINAL_POSITION;

-- 9. Triggers, events, routines and views: names and execution metadata only.
SELECT
    TRIGGER_NAME,
    EVENT_MANIPULATION,
    EVENT_OBJECT_TABLE,
    ACTION_TIMING,
    ACTION_ORIENTATION,
    SQL_MODE,
    DEFINER
FROM information_schema.TRIGGERS
WHERE TRIGGER_SCHEMA = 'arna'
ORDER BY EVENT_OBJECT_TABLE, TRIGGER_NAME;

SELECT
    EVENT_NAME,
    STATUS,
    EVENT_TYPE,
    EXECUTE_AT,
    INTERVAL_VALUE,
    INTERVAL_FIELD,
    STARTS,
    ENDS,
    TIME_ZONE,
    DEFINER
FROM information_schema.EVENTS
WHERE EVENT_SCHEMA = 'arna'
ORDER BY EVENT_NAME;

SELECT
    ROUTINE_NAME,
    ROUTINE_TYPE,
    DATA_TYPE,
    SECURITY_TYPE,
    SQL_DATA_ACCESS,
    IS_DETERMINISTIC,
    DEFINER
FROM information_schema.ROUTINES
WHERE ROUTINE_SCHEMA = 'arna'
ORDER BY ROUTINE_TYPE, ROUTINE_NAME;

SELECT
    TABLE_NAME AS view_name,
    DEFINER,
    SECURITY_TYPE,
    CHECK_OPTION,
    IS_UPDATABLE
FROM information_schema.VIEWS
WHERE TABLE_SCHEMA = 'arna'
ORDER BY TABLE_NAME;

-- 10. Schema size summary (bytes).
SELECT
    TABLE_SCHEMA,
    COUNT(*) AS object_count,
    SUM(COALESCE(DATA_LENGTH, 0)) AS data_bytes,
    SUM(COALESCE(INDEX_LENGTH, 0)) AS index_bytes,
    SUM(COALESCE(DATA_LENGTH, 0) + COALESCE(INDEX_LENGTH, 0)) AS total_bytes
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = 'arna'
GROUP BY TABLE_SCHEMA;

-- End of read-only capture. No migration or deployment action is authorized.
