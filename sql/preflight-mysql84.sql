-- Read-only checks to run against a COPY of production (PITR restore / snapshot) BEFORE the MySQL 8.0 -> 8.4 upgrade
-- and before setup:upgrade on 2.4.8. Run them again after the 2.4.8 setup:upgrade (still on 8.0): FKs and keys added by
-- 2.4.8 and by your own db_schema.xml only exist from then on. Rows are findings unless the check says INFO.
--   mysql --force --table -h <host> -u <user> -p --ssl-mode=REQUIRED <db> < preflight-mysql84.sql
-- Output: the first column of every result starts with the check number. Works on 8.0 and 8.4 with a user that only has
-- privileges on the application schema; --force keeps going if one check fails (e.g. a missing table with a table prefix).
-- Session settings only (nothing is written): exact sizes, GIPK columns visible, long GROUP_CONCAT lists.
SET NAMES utf8mb4; -- the checks compare with utf8mb4 collations: a latin1 client (distribution default) fails with ERROR 1253
SET SESSION information_schema_stats_expiry = 0;
SET SESSION group_concat_max_len = 1048576;
SET @s = IF((SELECT COUNT(*) FROM performance_schema.session_variables
             WHERE VARIABLE_NAME = 'show_gipk_in_create_table_and_information_schema') > 0,
            'SET SESSION show_gipk_in_create_table_and_information_schema = ON', 'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

-- 1. FKs whose referenced columns are not exactly a PRIMARY/UNIQUE key (non-unique index, leading part of a key, prefix).
--    why: 8.4 restrict_fk_on_non_standard_key=ON refuses to create them (ERROR 6125), also when a dump is restored.
SELECT '1 fk-non-standard-key' AS chk, f.TABLE_NAME AS child_table, f.CONSTRAINT_NAME, f.REFERENCED_TABLE_NAME AS parent_table,
       f.ref_cols
FROM (SELECT TABLE_NAME, CONSTRAINT_NAME, REFERENCED_TABLE_SCHEMA, REFERENCED_TABLE_NAME,
             GROUP_CONCAT(REFERENCED_COLUMN_NAME ORDER BY ORDINAL_POSITION) AS ref_cols
      FROM information_schema.KEY_COLUMN_USAGE
      WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL
      GROUP BY TABLE_NAME, CONSTRAINT_NAME, REFERENCED_TABLE_SCHEMA, REFERENCED_TABLE_NAME) f
LEFT JOIN (SELECT TABLE_SCHEMA, TABLE_NAME, INDEX_NAME, MAX(SUB_PART IS NOT NULL) AS has_prefix,
                  GROUP_CONCAT(IFNULL(COLUMN_NAME, '(expression)') ORDER BY SEQ_IN_INDEX) AS cols
           FROM information_schema.STATISTICS
           WHERE TABLE_SCHEMA = DATABASE() AND NON_UNIQUE = 0
           GROUP BY TABLE_SCHEMA, TABLE_NAME, INDEX_NAME) u
  ON u.TABLE_SCHEMA = f.REFERENCED_TABLE_SCHEMA AND u.TABLE_NAME = f.REFERENCED_TABLE_NAME AND u.cols = f.ref_cols
 AND u.has_prefix = 0
WHERE u.INDEX_NAME IS NULL
ORDER BY parent_table, child_table, f.CONSTRAINT_NAME;

-- 2. Parent tables of the FKs in check 1, with their child tables.
--    why: on 8.4.5+ with restrict_fk_on_non_standard_key=ON every ALTER of these tables fails with ERROR 1553 (MySQL bug
--    #118151), so a setup:upgrade that touches them needs the setting OFF (server parameter or per session).
SELECT '2 fk-non-standard-parent' AS chk, f.REFERENCED_TABLE_NAME AS parent_table,
       GROUP_CONCAT(DISTINCT f.TABLE_NAME ORDER BY f.TABLE_NAME) AS child_tables
FROM (SELECT TABLE_NAME, CONSTRAINT_NAME, REFERENCED_TABLE_SCHEMA, REFERENCED_TABLE_NAME,
             GROUP_CONCAT(REFERENCED_COLUMN_NAME ORDER BY ORDINAL_POSITION) AS ref_cols
      FROM information_schema.KEY_COLUMN_USAGE
      WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL
      GROUP BY TABLE_NAME, CONSTRAINT_NAME, REFERENCED_TABLE_SCHEMA, REFERENCED_TABLE_NAME) f
LEFT JOIN (SELECT TABLE_SCHEMA, TABLE_NAME, INDEX_NAME, MAX(SUB_PART IS NOT NULL) AS has_prefix,
                  GROUP_CONCAT(IFNULL(COLUMN_NAME, '(expression)') ORDER BY SEQ_IN_INDEX) AS cols
           FROM information_schema.STATISTICS
           WHERE TABLE_SCHEMA = DATABASE() AND NON_UNIQUE = 0
           GROUP BY TABLE_SCHEMA, TABLE_NAME, INDEX_NAME) u
  ON u.TABLE_SCHEMA = f.REFERENCED_TABLE_SCHEMA AND u.TABLE_NAME = f.REFERENCED_TABLE_NAME AND u.cols = f.ref_cols
 AND u.has_prefix = 0
WHERE u.INDEX_NAME IS NULL
GROUP BY f.REFERENCED_TABLE_NAME
ORDER BY parent_table;

-- 3. Duplicate eav_attribute_option_value (option_id, store_id). Add your table prefix if you use one.
--    why: 2.4.8 adds a UNIQUE key on (store_id, option_id) and ships no de-duplication, so setup:upgrade fails. Dedupe first.
SELECT '3 eav-option-value-dupes' AS chk, option_id, store_id, COUNT(*) AS n, GROUP_CONCAT(value_id) AS value_ids
FROM eav_attribute_option_value GROUP BY option_id, store_id HAVING n > 1;

-- 4. Tables and columns named MANUAL, PARALLEL, QUALIFY or TABLESAMPLE (new reserved words in 8.4).
--    why: unquoted use in custom SQL is a syntax error on 8.4 (https://dev.mysql.com/doc/refman/8.4/en/keywords.html).
SELECT '4 reserved-word-identifier' AS chk, TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND UPPER(COLUMN_NAME) IN ('MANUAL', 'PARALLEL', 'QUALIFY', 'TABLESAMPLE')
UNION ALL
SELECT '4 reserved-word-identifier', TABLE_NAME, NULL FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE() AND UPPER(TABLE_NAME) IN ('MANUAL', 'PARALLEL', 'QUALIFY', 'TABLESAMPLE');

-- 5. AUTO_INCREMENT on FLOAT/DOUBLE columns.
--    why: removed in 8.4 (ER_WRONG_FIELD_SPEC on any re-create or ALTER of the column).
SELECT '5 float-auto-increment' AS chk, TABLE_NAME, COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND EXTRA LIKE '%auto_increment%' AND DATA_TYPE IN ('float', 'double');

-- 6. Tables without a primary key.
--    why: with sql_generate_invisible_primary_key=ON (the Azure default) MySQL adds an invisible my_row_id PK to tables
--    created or re-created without one, and blocks some ALTERs on them. Keep that server parameter OFF.
SELECT '6 no-primary-key' AS chk, t.TABLE_NAME, ROUND((t.DATA_LENGTH + t.INDEX_LENGTH) / 1048576, 1) AS mb
FROM information_schema.TABLES t
LEFT JOIN information_schema.TABLE_CONSTRAINTS c
  ON c.TABLE_SCHEMA = t.TABLE_SCHEMA AND c.TABLE_NAME = t.TABLE_NAME AND c.CONSTRAINT_TYPE = 'PRIMARY KEY'
WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE' AND c.CONSTRAINT_NAME IS NULL
ORDER BY t.TABLE_NAME;

-- 7. Generated invisible primary keys (my_row_id) and other invisible columns.
--    why: tables created while sql_generate_invisible_primary_key was ON. A release that adds or changes the PK of such a
--    table cannot drop my_row_id while GIPK is ON; decide per table before setup:upgrade.
SELECT '7 invisible-primary-key' AS chk, TABLE_NAME, COLUMN_NAME, COLUMN_KEY, EXTRA FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND (COLUMN_NAME = 'my_row_id' OR EXTRA LIKE '%INVISIBLE%')
ORDER BY TABLE_NAME;

-- 8. Triggers not created by Magento's mview (those are named trg_*).
--    why: custom triggers are unsupported, get in the way of mview, and their DEFINER must exist on the target server.
SELECT '8 custom-trigger' AS chk, TRIGGER_NAME, EVENT_OBJECT_TABLE, DEFINER FROM information_schema.TRIGGERS
WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME NOT LIKE 'trg\_%'
ORDER BY EVENT_OBJECT_TABLE, TRIGGER_NAME;

-- 9. INFO: tables still on utf8mb3 (table default or columns), largest first, with a TOTAL row.
--    why: 2.4.8 rebuilds every declared table (custom ones too) with utf8mb4 varchar/text columns; this sizes that rebuild.
SELECT '9 utf8mb3-rebuild-size' AS chk, x.TABLE_NAME, x.TABLE_COLLATION, x.utf8mb3_columns, x.mb FROM (
  SELECT 0 AS total, t.TABLE_NAME, t.TABLE_COLLATION, COUNT(c.COLUMN_NAME) AS utf8mb3_columns,
         ROUND((t.DATA_LENGTH + t.INDEX_LENGTH) / 1048576, 1) AS mb
  FROM information_schema.TABLES t
  LEFT JOIN information_schema.COLUMNS c ON c.TABLE_SCHEMA = t.TABLE_SCHEMA AND c.TABLE_NAME = t.TABLE_NAME
   AND (c.CHARACTER_SET_NAME = 'utf8mb3' OR c.CHARACTER_SET_NAME = 'utf8')
  WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE'
  GROUP BY t.TABLE_NAME, t.TABLE_COLLATION, t.DATA_LENGTH, t.INDEX_LENGTH
  HAVING utf8mb3_columns > 0 OR t.TABLE_COLLATION LIKE 'utf8mb3%' OR t.TABLE_COLLATION LIKE 'utf8\_%'
  UNION ALL
  SELECT 1, 'TOTAL (tables with utf8mb3 columns)', NULL, COUNT(*), ROUND(SUM(t.DATA_LENGTH + t.INDEX_LENGTH) / 1048576, 1)
  FROM information_schema.TABLES t
  WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE' AND EXISTS (
    SELECT 1 FROM information_schema.COLUMNS c WHERE c.TABLE_SCHEMA = t.TABLE_SCHEMA AND c.TABLE_NAME = t.TABLE_NAME
     AND (c.CHARACTER_SET_NAME = 'utf8mb3' OR c.CHARACTER_SET_NAME = 'utf8'))
) x ORDER BY x.total, x.mb DESC, x.TABLE_NAME;

-- 10. Indexes with utf8mb3 columns that are too long once those columns are utf8mb4 (4 bytes per character): over
--     3072 bytes, or a key part over 767 bytes on a COMPACT/REDUNDANT table. Non-string columns count as 8 bytes.
--     why: the utf8mb4 conversion of such a table fails with ERROR 1071 (Specified key was too long).
SELECT '10 utf8mb4-index-too-long' AS chk, i.TABLE_NAME, i.INDEX_NAME, i.ROW_FORMAT, i.bytes_after, i.max_part_after FROM (
  SELECT s.TABLE_NAME, s.INDEX_NAME, t.ROW_FORMAT,
         SUM(CASE WHEN c.CHARACTER_SET_NAME IS NULL THEN 8
                  ELSE IFNULL(s.SUB_PART, c.CHARACTER_MAXIMUM_LENGTH) * IF(c.CHARACTER_SET_NAME IN ('utf8mb3', 'utf8', 'utf8mb4'), 4,
                       c.CHARACTER_OCTET_LENGTH / c.CHARACTER_MAXIMUM_LENGTH) END) AS bytes_after,
         MAX(CASE WHEN c.CHARACTER_SET_NAME IS NULL THEN 8
                  ELSE IFNULL(s.SUB_PART, c.CHARACTER_MAXIMUM_LENGTH) * IF(c.CHARACTER_SET_NAME IN ('utf8mb3', 'utf8', 'utf8mb4'), 4,
                       c.CHARACTER_OCTET_LENGTH / c.CHARACTER_MAXIMUM_LENGTH) END) AS max_part_after,
         SUM(c.CHARACTER_SET_NAME IN ('utf8mb3', 'utf8')) AS mb3_parts
  FROM information_schema.STATISTICS s
  JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = s.TABLE_SCHEMA AND t.TABLE_NAME = s.TABLE_NAME
  JOIN information_schema.COLUMNS c ON c.TABLE_SCHEMA = s.TABLE_SCHEMA AND c.TABLE_NAME = s.TABLE_NAME AND c.COLUMN_NAME = s.COLUMN_NAME
  WHERE s.TABLE_SCHEMA = DATABASE() AND s.INDEX_TYPE = 'BTREE'
  GROUP BY s.TABLE_NAME, s.INDEX_NAME, t.ROW_FORMAT
) i
WHERE i.mb3_parts > 0
  AND (i.bytes_after > 3072 OR (i.ROW_FORMAT IN ('Compact', 'Redundant') AND i.max_part_after > 767))
ORDER BY i.TABLE_NAME, i.INDEX_NAME;

-- 11. FK column pairs with a utf8mb3 string column on either side (or different charsets/collations already).
--     why: the conversion ALTERs one table at a time; until both sides match, the FK is between incompatible columns
--     (ERROR 3780 / 1822, magento/magento2#40808), and an undeclared side is never converted at all.
SELECT '11 fk-charset-pair' AS chk, k.TABLE_NAME AS child_table, k.COLUMN_NAME AS child_column, cc.COLLATION_NAME AS child_collation,
       k.REFERENCED_TABLE_NAME AS parent_table, k.REFERENCED_COLUMN_NAME AS parent_column, pc.COLLATION_NAME AS parent_collation
FROM information_schema.KEY_COLUMN_USAGE k
JOIN information_schema.COLUMNS cc ON cc.TABLE_SCHEMA = k.TABLE_SCHEMA AND cc.TABLE_NAME = k.TABLE_NAME AND cc.COLUMN_NAME = k.COLUMN_NAME
JOIN information_schema.COLUMNS pc ON pc.TABLE_SCHEMA = k.REFERENCED_TABLE_SCHEMA AND pc.TABLE_NAME = k.REFERENCED_TABLE_NAME
 AND pc.COLUMN_NAME = k.REFERENCED_COLUMN_NAME
WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME IS NOT NULL AND cc.CHARACTER_SET_NAME IS NOT NULL
  AND (cc.CHARACTER_SET_NAME IN ('utf8mb3', 'utf8') OR pc.CHARACTER_SET_NAME IN ('utf8mb3', 'utf8')
       OR NOT (cc.COLLATION_NAME <=> pc.COLLATION_NAME))
ORDER BY parent_table, child_table;

-- 12. Accounts that still use mysql_native_password (or sha256_password). Needs SELECT on mysql.user (an admin user);
--     without it the check prints one 'skipped' row instead of failing.
--     why: 8.4 disables mysql_native_password by default (Azure keeps it on) and 9.0 removes it; move to caching_sha2_password.
SET @s = IF((SELECT COUNT(*) FROM information_schema.USER_PRIVILEGES
             WHERE GRANTEE = CONCAT('''', SUBSTRING_INDEX(CURRENT_USER(), '@', 1), '''@''', SUBSTRING_INDEX(CURRENT_USER(), '@', -1), '''')
               AND PRIVILEGE_TYPE = 'SELECT')
          + (SELECT COUNT(*) FROM information_schema.SCHEMA_PRIVILEGES
             WHERE GRANTEE = CONCAT('''', SUBSTRING_INDEX(CURRENT_USER(), '@', 1), '''@''', SUBSTRING_INDEX(CURRENT_USER(), '@', -1), '''')
               AND TABLE_SCHEMA = 'mysql' AND PRIVILEGE_TYPE = 'SELECT') > 0,
  'SELECT ''12 auth-plugin'' AS chk, user, host, plugin FROM mysql.user
   WHERE plugin IN (''mysql_native_password'', ''sha256_password'') AND user NOT LIKE ''mysql.%'' ORDER BY user, host',
  'SELECT ''12 auth-plugin'' AS chk, CURRENT_USER() AS user, NULL AS host, ''skipped: no SELECT on mysql.user, run as an admin user'' AS plugin');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;

-- 13. INFO: server settings that matter for Magento on 8.4. status CHANGE = set the server parameter to 'want'.
--     why: Magento needs these on 8.4 (triggers without SUPER, timestamps, no GIPK, non-standard FKs); n/a = not on this version.
SELECT '13 server-variable' AS chk, w.name, v.VARIABLE_VALUE AS value, w.want,
       CASE WHEN v.VARIABLE_VALUE IS NULL THEN 'n/a' WHEN w.want = '' THEN 'info' WHEN UPPER(v.VARIABLE_VALUE) = w.want THEN 'ok'
            ELSE 'CHANGE' END AS status
FROM (SELECT 1 AS n, 'version' AS name, '' AS want
      UNION ALL SELECT 2, 'log_bin_trust_function_creators', 'ON'
      UNION ALL SELECT 3, 'explicit_defaults_for_timestamp', 'ON'
      UNION ALL SELECT 4, 'sql_generate_invisible_primary_key', 'OFF'
      UNION ALL SELECT 5, 'restrict_fk_on_non_standard_key', 'OFF'
      UNION ALL SELECT 6, 'innodb_default_row_format', 'DYNAMIC'
      UNION ALL SELECT 7, 'lower_case_table_names', ''
      UNION ALL SELECT 8, 'character_set_server', ''
      UNION ALL SELECT 9, 'collation_server', ''
      UNION ALL SELECT 10, 'default_authentication_plugin', ''
      UNION ALL SELECT 11, 'authentication_policy', '') w
LEFT JOIN performance_schema.global_variables v ON v.VARIABLE_NAME = w.name COLLATE utf8mb4_0900_ai_ci
ORDER BY w.n;

-- 14. 8.4 only: can THIS user switch the FK restriction off for its own session? (8.0: prints n/a, nothing is set.)
--     why: if yes, Magento can do it per connection from env.php db/connection/*/initStatements even when the managed
--     service does not expose the global parameter. A plain SET SESSION of this variable is rejected by 8.0 (ERROR
--     1193, on every connection). Two forms run on both versions, so they can ship before the server upgrade:
--       SET NAMES utf8mb4 /*!80400 , SESSION restrict_fk_on_non_standard_key = OFF */;           (bin/infra.php prints this one)
--       SET /*!80400 SESSION restrict_fk_on_non_standard_key = OFF, */ @upgrade_kit_noop = 0;    (appended to the SET NAMES you have)
SET @s = IF((SELECT COUNT(*) FROM performance_schema.session_variables WHERE VARIABLE_NAME = 'restrict_fk_on_non_standard_key') > 0,
            'SET SESSION restrict_fk_on_non_standard_key = OFF', 'DO 0');
PREPARE s FROM @s; EXECUTE s; DEALLOCATE PREPARE s;
SELECT '14 session-restrict-fk-off' AS chk, IFNULL(MAX(VARIABLE_VALUE), 'n/a (not 8.4)') AS session_value_off_means_ok
FROM performance_schema.session_variables WHERE VARIABLE_NAME = 'restrict_fk_on_non_standard_key';

-- 15. String columns whose collation is not *_general_ci (for example *_bin, *_unicode_ci), with the unique keys they are in.
--     why: 2.4.8 writes CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci into every MODIFY of a declared varchar/text
--     column. For a general_ci column that changes the storage only; for these it also changes how values compare
--     (case, accents), and a unique key over one can then collide (ERROR 1062 stops setup:upgrade at that table).
SELECT '15 collation-not-general-ci' AS chk, c.TABLE_NAME, c.COLUMN_NAME, c.COLUMN_TYPE, c.COLLATION_NAME,
       (SELECT GROUP_CONCAT(DISTINCT s.INDEX_NAME) FROM information_schema.STATISTICS s
         WHERE s.TABLE_SCHEMA = c.TABLE_SCHEMA AND s.TABLE_NAME = c.TABLE_NAME AND s.COLUMN_NAME = c.COLUMN_NAME AND s.NON_UNIQUE = 0) AS unique_keys
FROM information_schema.COLUMNS c
JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME AND t.TABLE_TYPE = 'BASE TABLE'
WHERE c.TABLE_SCHEMA = DATABASE() AND c.DATA_TYPE IN ('varchar', 'char', 'tinytext', 'text', 'mediumtext', 'longtext')
  AND c.COLLATION_NAME NOT IN ('utf8mb3_general_ci', 'utf8_general_ci', 'utf8mb4_general_ci')
ORDER BY c.TABLE_NAME, c.ORDINAL_POSITION;

-- 16. Tables whose row would be over 65,535 bytes once their utf8mb3 varchar columns are utf8mb4 (4 bytes per character).
--     Text/blob columns count as 12 bytes, other non-string columns as 8.
--     why: the conversion of such a table fails with ERROR 1118 (Row size too large). A flat or grid index table of
--     that width is not converted but re-created by its indexer, and fails at the next full reindex instead.
SELECT '16 utf8mb4-row-too-large' AS chk, x.TABLE_NAME, x.utf8mb3_varchar_columns, x.bytes_now, x.bytes_after FROM (
  SELECT c.TABLE_NAME,
         SUM(c.DATA_TYPE IN ('varchar', 'char') AND c.CHARACTER_SET_NAME IN ('utf8mb3', 'utf8')) AS utf8mb3_varchar_columns,
         SUM(CASE WHEN c.DATA_TYPE IN ('varchar', 'char', 'varbinary', 'binary') THEN c.CHARACTER_OCTET_LENGTH + 2
                  WHEN c.DATA_TYPE LIKE '%text' OR c.DATA_TYPE LIKE '%blob' OR c.DATA_TYPE IN ('json', 'geometry') THEN 12
                  ELSE 8 END) AS bytes_now,
         SUM(CASE WHEN c.DATA_TYPE IN ('varchar', 'char') AND c.CHARACTER_SET_NAME IN ('utf8mb3', 'utf8') THEN c.CHARACTER_MAXIMUM_LENGTH * 4 + 2
                  WHEN c.DATA_TYPE IN ('varchar', 'char', 'varbinary', 'binary') THEN c.CHARACTER_OCTET_LENGTH + 2
                  WHEN c.DATA_TYPE LIKE '%text' OR c.DATA_TYPE LIKE '%blob' OR c.DATA_TYPE IN ('json', 'geometry') THEN 12
                  ELSE 8 END) AS bytes_after
  FROM information_schema.COLUMNS c
  JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME AND t.TABLE_TYPE = 'BASE TABLE'
  WHERE c.TABLE_SCHEMA = DATABASE()
  GROUP BY c.TABLE_NAME
) x
WHERE x.bytes_after > 65535 AND x.utf8mb3_varchar_columns > 0
ORDER BY x.bytes_after DESC;
