-- ARNA M0 READ-ONLY DATABASE INSPECTION PACK
-- Repository: akefadaka-git/arna-api
-- API source baseline: e48bde4c4f753191f79aa82d6b14ab10bce0d3e6
-- Contract PR: #415 (draft)
-- Target: MySQL 8.0.x
--
-- SAFETY CONTRACT
-- * Run only through a specifically authorized READ-ONLY database account.
-- * Select the intended database before execution; verify DATABASE() below.
-- * All executable statements are SELECT-only. No DDL, DML, SET, CALL,
--   transaction control, temporary tables, or dynamic SQL execution.
-- * Section 5 generates SELECT statements as text; review before copying.
-- * Do not export personal/shareholder/financial row data. Checks return counts.
-- * Metadata permission failures or truncation mean INCOMPLETE, never zero.
-- * This is schema reconnaissance, not legal/accounting validation.
--
-- Capture exact API SHA, database name, server version, timestamp and
-- redacted account identity with the outputs.

-- 0. TARGET / SESSION IDENTITY
SELECT
  DATABASE() AS selected_schema,
  CURRENT_USER() AS authenticated_account,
  USER() AS connected_account,
  @@hostname AS server_host_label,
  @@version AS server_version,
  @@version_comment AS server_distribution,
  @@global.read_only AS global_read_only,
  @@global.super_read_only AS global_super_read_only,
  @@session.time_zone AS session_time_zone,
  @@global.time_zone AS global_time_zone,
  NOW(6) AS server_local_now,
  UTC_TIMESTAMP(6) AS server_utc_now;

-- Stop if selected_schema is NULL or not the approved database.
-- A read_only flag of 0 does not authorize writes; this pack remains SELECT-only.

-- 1. SCHEMA / COLUMN INVENTORY
SELECT
  TABLE_NAME, TABLE_TYPE, ENGINE, ROW_FORMAT,
  TABLE_ROWS AS estimated_rows, DATA_LENGTH, INDEX_LENGTH,
  CREATE_TIME, UPDATE_TIME, TABLE_COLLATION
FROM INFORMATION_SCHEMA.TABLES
WHERE TABLE_SCHEMA = DATABASE()
ORDER BY TABLE_TYPE, TABLE_NAME;

SELECT
  TABLE_NAME, ORDINAL_POSITION, COLUMN_NAME, COLUMN_TYPE,
  IS_NULLABLE, COLUMN_DEFAULT, EXTRA, GENERATION_EXPRESSION,
  CHARACTER_SET_NAME, COLLATION_NAME
FROM INFORMATION_SCHEMA.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
ORDER BY TABLE_NAME, ORDINAL_POSITION;

-- Candidate domain tables (name filter only; existence is not assumed).
SELECT TABLE_NAME, TABLE_TYPE, ENGINE, TABLE_ROWS AS estimated_rows
FROM INFORMATION_SCHEMA.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND (
    LOWER(TABLE_NAME) REGEXP 'share|holder|holding|capital|dividend|wallet'
    OR LOWER(TABLE_NAME) REGEXP 'finance|journal|ledger|payment|receipt|tax'
    OR LOWER(TABLE_NAME) REGEXP 'governance|meeting|resolution|person|profile'
    OR LOWER(TABLE_NAME) REGEXP 'migration|tenant|company'
  )
ORDER BY TABLE_NAME;

-- 2. LARAVEL MIGRATION HISTORY
-- First confirm the conventional migration repository and its columns.
SELECT
  t.TABLE_NAME, t.TABLE_TYPE, c.COLUMN_NAME, c.COLUMN_TYPE,
  c.IS_NULLABLE, c.COLUMN_DEFAULT, c.EXTRA
FROM INFORMATION_SCHEMA.TABLES t
LEFT JOIN INFORMATION_SCHEMA.COLUMNS c
  ON c.TABLE_SCHEMA = t.TABLE_SCHEMA AND c.TABLE_NAME = t.TABLE_NAME
WHERE t.TABLE_SCHEMA = DATABASE()
  AND LOWER(t.TABLE_NAME) = 'migrations'
ORDER BY c.ORDINAL_POSITION;

-- CONDITIONAL: execute only if the previous result confirms these columns:
-- SELECT migration, batch FROM migrations ORDER BY batch, migration;
-- SELECT batch, COUNT(*) AS applied_count,
--        MIN(migration) AS first_migration, MAX(migration) AS last_migration
-- FROM migrations GROUP BY batch ORDER BY batch;
--
-- Compare applied names/batches against the 146 source migration files at
-- API SHA e48bde4c4f753191f79aa82d6b14ab10bce0d3e6. Classify source files as
-- applied / pending / absent-from-source. Pending does not mean safe to run.
-- If custom/prefixed migration repository exists, use only the exact
-- table/columns confirmed by INFORMATION_SCHEMA; do not guess its name.

-- 3. FOREIGN-KEY INVENTORY
-- Ordered column map preserves composite FK relationships.
SELECT
  k.CONSTRAINT_NAME,
  k.TABLE_NAME AS child_table,
  k.COLUMN_NAME AS child_column,
  k.ORDINAL_POSITION,
  k.POSITION_IN_UNIQUE_CONSTRAINT,
  k.REFERENCED_TABLE_NAME AS parent_table,
  k.REFERENCED_COLUMN_NAME AS parent_column,
  r.UPDATE_RULE, r.DELETE_RULE, r.MATCH_OPTION
FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE k
LEFT JOIN INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS r
  ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA
 AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
 AND r.TABLE_NAME = k.TABLE_NAME
WHERE k.TABLE_SCHEMA = DATABASE()
  AND k.REFERENCED_TABLE_NAME IS NOT NULL
ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.ORDINAL_POSITION;

-- FK summary by child constraint.
SELECT
  k.TABLE_NAME AS child_table, k.CONSTRAINT_NAME,
  COUNT(*) AS fk_column_count,
  GROUP_CONCAT(k.COLUMN_NAME ORDER BY k.ORDINAL_POSITION) AS child_columns,
  MAX(k.REFERENCED_TABLE_NAME) AS parent_table,
  GROUP_CONCAT(k.REFERENCED_COLUMN_NAME ORDER BY k.ORDINAL_POSITION) AS parent_columns,
  MAX(r.UPDATE_RULE) AS update_rule, MAX(r.DELETE_RULE) AS delete_rule
FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE k
LEFT JOIN INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS r
  ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA
 AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
 AND r.TABLE_NAME = k.TABLE_NAME
WHERE k.TABLE_SCHEMA = DATABASE()
  AND k.REFERENCED_TABLE_NAME IS NOT NULL
GROUP BY k.TABLE_NAME, k.CONSTRAINT_NAME
ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME;

-- Review queue: both sides have tenant_id, but tenant_id is not in the FK.
-- These may be intentionally global relations; this is not itself a defect.
SELECT
  k.TABLE_NAME AS child_table, k.CONSTRAINT_NAME,
  k.REFERENCED_TABLE_NAME AS parent_table
FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE k
WHERE k.TABLE_SCHEMA = DATABASE()
  AND k.REFERENCED_TABLE_NAME IS NOT NULL
  AND EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS c
    WHERE c.TABLE_SCHEMA = k.TABLE_SCHEMA
      AND c.TABLE_NAME = k.TABLE_NAME AND c.COLUMN_NAME = 'tenant_id'
  )
  AND EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS p
    WHERE p.TABLE_SCHEMA = k.TABLE_SCHEMA
      AND p.TABLE_NAME = k.REFERENCED_TABLE_NAME
      AND p.COLUMN_NAME = 'tenant_id'
  )
GROUP BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.REFERENCED_TABLE_NAME
HAVING SUM(k.COLUMN_NAME = 'tenant_id') = 0
ORDER BY child_table, k.CONSTRAINT_NAME;

-- 4. INDEX / UNIQUE-CONSTRAINT INVENTORY
SELECT
  TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME,
  EXPRESSION, SUB_PART, COLLATION, INDEX_TYPE, IS_VISIBLE,
  NULLABLE, CARDINALITY
FROM INFORMATION_SCHEMA.STATISTICS
WHERE TABLE_SCHEMA = DATABASE()
ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX;

-- Candidate duplicate signatures. Review manually; never auto-drop an index.
SELECT
  s.TABLE_NAME, s.NON_UNIQUE, sig.signature,
  COUNT(DISTINCT s.INDEX_NAME) AS indexes_with_signature,
  GROUP_CONCAT(DISTINCT s.INDEX_NAME ORDER BY s.INDEX_NAME) AS index_names
FROM INFORMATION_SCHEMA.STATISTICS s
JOIN (
  SELECT TABLE_SCHEMA, TABLE_NAME, INDEX_NAME,
    GROUP_CONCAT(
      CONCAT(COALESCE(COLUMN_NAME, CONCAT('EXPR:', EXPRESSION)),
             ':', COALESCE(SUB_PART, 0), ':', COALESCE(COLLATION, ''))
      ORDER BY SEQ_IN_INDEX SEPARATOR '|'
    ) AS signature
  FROM INFORMATION_SCHEMA.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
  GROUP BY TABLE_SCHEMA, TABLE_NAME, INDEX_NAME
) sig
  ON sig.TABLE_SCHEMA = s.TABLE_SCHEMA
 AND sig.TABLE_NAME = s.TABLE_NAME AND sig.INDEX_NAME = s.INDEX_NAME
WHERE s.TABLE_SCHEMA = DATABASE()
GROUP BY s.TABLE_NAME, s.NON_UNIQUE, sig.signature
HAVING COUNT(DISTINCT s.INDEX_NAME) > 1
ORDER BY s.TABLE_NAME, sig.signature;

-- Unique indexes and primary keys.
SELECT
  TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME,
  EXPRESSION, SUB_PART, NULLABLE
FROM INFORMATION_SCHEMA.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND NON_UNIQUE = 0
ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX;

-- 5. GENERATE SELECT-ONLY ORPHAN / TENANT-MISMATCH CHECKS
-- The following queries GENERATE SQL TEXT only. They do not execute it.
-- Review generated statements and run only through the authorized read-only
-- channel. Counts only; no shareholder or financial row values are returned.

-- 5.1 Generate one composite-key anti-join count per declared FK.
SELECT CONCAT(
  'SELECT ', QUOTE(CONCAT(k.TABLE_NAME, '.', k.CONSTRAINT_NAME, ' orphan_count')),
  ' AS check_name, COUNT(*) AS violation_count FROM ',
  CHAR(96), REPLACE(k.TABLE_SCHEMA, CHAR(96), CONCAT(CHAR(96),CHAR(96))), CHAR(96), '.',
  CHAR(96), REPLACE(k.TABLE_NAME, CHAR(96), CONCAT(CHAR(96),CHAR(96))), CHAR(96), ' c LEFT JOIN ',
  CHAR(96), REPLACE(k.TABLE_SCHEMA, CHAR(96), CONCAT(CHAR(96),CHAR(96))), CHAR(96), '.',
  CHAR(96), REPLACE(k.REFERENCED_TABLE_NAME, CHAR(96), CONCAT(CHAR(96),CHAR(96))), CHAR(96), ' p ON ',
  j.join_predicate, ' WHERE ', n.child_not_null_predicate,
  ' AND p.', CHAR(96), REPLACE(k.REFERENCED_COLUMN_NAME, CHAR(96), CONCAT(CHAR(96),CHAR(96))),
  CHAR(96), ' IS NULL;'
) AS generated_read_only_orphan_check
FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE k
JOIN (
  SELECT x.TABLE_SCHEMA, x.TABLE_NAME, x.CONSTRAINT_NAME,
    GROUP_CONCAT(CONCAT(
      'c.', CHAR(96), REPLACE(x.COLUMN_NAME, CHAR(96), CONCAT(CHAR(96),CHAR(96))),
      CHAR(96), ' = p.', CHAR(96),
      REPLACE(x.REFERENCED_COLUMN_NAME, CHAR(96), CONCAT(CHAR(96),CHAR(96))),
      CHAR(96)
    ) ORDER BY x.ORDINAL_POSITION SEPARATOR ' AND ') AS join_predicate
  FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE x
  WHERE x.TABLE_SCHEMA = DATABASE() AND x.REFERENCED_TABLE_NAME IS NOT NULL
  GROUP BY x.TABLE_SCHEMA, x.TABLE_NAME, x.CONSTRAINT_NAME
) j ON j.TABLE_SCHEMA = k.TABLE_SCHEMA
   AND j.TABLE_NAME = k.TABLE_NAME AND j.CONSTRAINT_NAME = k.CONSTRAINT_NAME
JOIN (
  SELECT x.TABLE_SCHEMA, x.TABLE_NAME, x.CONSTRAINT_NAME,
    GROUP_CONCAT(CONCAT(
      'c.', CHAR(96), REPLACE(x.COLUMN_NAME, CHAR(96), CONCAT(CHAR(96),CHAR(96))),
      CHAR(96), ' IS NOT NULL'
    ) ORDER BY x.ORDINAL_POSITION SEPARATOR ' AND ') AS child_not_null_predicate
  FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE x
  WHERE x.TABLE_SCHEMA = DATABASE() AND x.REFERENCED_TABLE_NAME IS NOT NULL
  GROUP BY x.TABLE_SCHEMA, x.TABLE_NAME, x.CONSTRAINT_NAME
) n ON n.TABLE_SCHEMA = k.TABLE_SCHEMA
   AND n.TABLE_NAME = k.TABLE_NAME AND n.CONSTRAINT_NAME = k.CONSTRAINT_NAME
WHERE k.TABLE_SCHEMA = DATABASE()
  AND k.REFERENCED_TABLE_NAME IS NOT NULL
  AND k.ORDINAL_POSITION = 1
ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME;

-- 5.2 Generate tenant mismatch counts where both tables have tenant_id and
-- the FK omits tenant_id. Treat nonzero results as investigation candidates.
SELECT CONCAT(
  'SELECT ', QUOTE(CONCAT(k.TABLE_NAME, '.', k.CONSTRAINT_NAME, ' tenant_mismatch_count')),
  ' AS check_name, COUNT(*) AS violation_count FROM ',
  CHAR(96), REPLACE(k.TABLE_SCHEMA, CHAR(96), CONCAT(CHAR(96),CHAR(96))), CHAR(96), '.',
  CHAR(96), REPLACE(k.TABLE_NAME, CHAR(96), CONCAT(CHAR(96),CHAR(96))), CHAR(96), ' c JOIN ',
  CHAR(96), REPLACE(k.TABLE_SCHEMA, CHAR(96), CONCAT(CHAR(96),CHAR(96))), CHAR(96), '.',
  CHAR(96), REPLACE(k.REFERENCED_TABLE_NAME, CHAR(96), CONCAT(CHAR(96),CHAR(96))), CHAR(96), ' p ON ',
  j.join_predicate,
  ' WHERE c.tenant_id IS NOT NULL AND p.tenant_id IS NOT NULL',
  ' AND c.tenant_id <> p.tenant_id;'
) AS generated_read_only_tenant_check
FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE k
JOIN (
  SELECT x.TABLE_SCHEMA, x.TABLE_NAME, x.CONSTRAINT_NAME,
    MAX(x.REFERENCED_TABLE_NAME) AS parent_table,
    SUM(x.COLUMN_NAME = 'tenant_id') AS tenant_id_in_fk,
    GROUP_CONCAT(CONCAT(
      'c.', CHAR(96), REPLACE(x.COLUMN_NAME, CHAR(96), CONCAT(CHAR(96),CHAR(96))),
      CHAR(96), ' = p.', CHAR(96),
      REPLACE(x.REFERENCED_COLUMN_NAME, CHAR(96), CONCAT(CHAR(96),CHAR(96))),
      CHAR(96)
    ) ORDER BY x.ORDINAL_POSITION SEPARATOR ' AND ') AS join_predicate
  FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE x
  WHERE x.TABLE_SCHEMA = DATABASE() AND x.REFERENCED_TABLE_NAME IS NOT NULL
  GROUP BY x.TABLE_SCHEMA, x.TABLE_NAME, x.CONSTRAINT_NAME
) j ON j.TABLE_SCHEMA = k.TABLE_SCHEMA
   AND j.TABLE_NAME = k.TABLE_NAME AND j.CONSTRAINT_NAME = k.CONSTRAINT_NAME
WHERE k.TABLE_SCHEMA = DATABASE()
  AND k.REFERENCED_TABLE_NAME IS NOT NULL
  AND k.ORDINAL_POSITION = 1
  AND j.tenant_id_in_fk = 0
  AND EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS c
    WHERE c.TABLE_SCHEMA = k.TABLE_SCHEMA AND c.TABLE_NAME = k.TABLE_NAME
      AND c.COLUMN_NAME = 'tenant_id'
  )
  AND EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS p
    WHERE p.TABLE_SCHEMA = k.TABLE_SCHEMA
      AND p.TABLE_NAME = k.REFERENCED_TABLE_NAME
      AND p.COLUMN_NAME = 'tenant_id'
  )
ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME;

-- 5.3 Candidate tenant / *_id columns with no declared FK. Inventory only;
-- this does not prove orphan rows or imply every *_id requires an FK.
SELECT c.TABLE_NAME, c.COLUMN_NAME, c.COLUMN_TYPE, c.IS_NULLABLE
FROM INFORMATION_SCHEMA.COLUMNS c
WHERE c.TABLE_SCHEMA = DATABASE()
  AND (c.COLUMN_NAME = 'tenant_id'
       OR c.COLUMN_NAME REGEXP '(^|_)tenant(_|$)'
       OR c.COLUMN_NAME REGEXP '(_id)$')
  AND NOT EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE k
    WHERE k.TABLE_SCHEMA = c.TABLE_SCHEMA
      AND k.TABLE_NAME = c.TABLE_NAME
      AND k.COLUMN_NAME = c.COLUMN_NAME
      AND k.REFERENCED_TABLE_NAME IS NOT NULL
  )
ORDER BY c.TABLE_NAME, c.ORDINAL_POSITION;

-- 6. MANUAL REVIEW / M0 EVIDENCE
-- [ ] Confirm selected database and read-only account with DBA.
-- [ ] Record server version, capture time, exact source SHA and schema name.
-- [ ] Compare applied Laravel migration names/batches with source inventory.
-- [ ] Reconcile composite FK definitions with domain ownership and tenant rules.
-- [ ] Inspect generated orphan and tenant-mismatch SQL before executing.
-- [ ] Review duplicate index signatures; do not drop or alter indexes in M0.
-- [ ] Treat denied/truncated metadata as INCOMPLETE, not as empty results.
-- [ ] Record counts and query output hashes; avoid exporting personal data.
--
-- M0 exit means evidence is classified. It does NOT authorize migrations,
-- seeders, backfills, repairs, dividend postings, Wallet writes, or M1-M11.
