#!/usr/bin/env php
<?php
/**
 * Read-only fingerprint of a Magento database (definitions + row counts + optional content hash of YOUR tables),
 * and a diff of two fingerprints. Take one before and one after every `setup:upgrade` and every MySQL major upgrade:
 * the diff must not report a FAIL before you go on.
 *
 *   db-snapshot.php snap <magento-root> <out.json> [--hash] [--hash-max-mb=512] [--rows-max-mb=N] [--like=<before.json>]
 *   db-snapshot.php diff <before.json> <after.json> [--volatile=REGEX]
 *   db-snapshot.php selftest
 *
 * Run it against a restored copy (PITR/snapshot), not a busy primary: everything is read in one READ ONLY
 * consistent-snapshot transaction, and the COUNT(*) and hash scans keep that read view open, which holds back InnoDB
 * purge on the whole server for the duration, and every table it reads keeps a shared metadata lock until the snapshot
 * ends: DDL of another session on those tables waits that long. --rows-max-mb=N bounds the scans: tables above N MB get
 * the information_schema row estimate instead of COUNT(*), marked approximate; the diff never FAILs on an estimate.
 * Take the second fingerprint with --like=<first>: it then counts and hashes exactly the tables the first one counted and
 * hashed, whatever their size is now (an upgrade rebuilds tables, sizes move across the limits). Without it the diff
 * FAILs on a table that was compared in the first fingerprint and is not in the second.
 * Options are written --name=value; an unknown or malformed option is a usage error, not a silent default.
 * --hash keeps one content hash per column (each row's primary key + value; text as utf8mb4, so a charset conversion
 * keeps it), and the diff compares the columns both snapshots have: a column the upgrade adds is not a content change.
 * A table without a primary key hashes the values alone: a value that moved to another row is not seen there.
 *
 * Which tables are "yours" is derived, not listed: every table declared in an etc/db_schema.xml at any depth under
 * CUSTOM_PATHS (env, default "app/code"; add vendor dirs or path repositories you own, symlinks are followed) and not
 * declared by another vendor module is `custom`; `sequence_*` tables (order/invoice increment ids) are `sequence`; a
 * table that no db_schema.xml declares is `undeclared` (legacy install scripts, raw SQL). These three are protected.
 * Magento's own undeclared tables are not yours: flag and setup_module count as `core`; cache, cache_tag, session and
 * *_grid_flat as `generated`.
 * On a core table, your columns are tracked as custom columns: every column a db_schema.xml under CUSTOM_PATHS declares
 * (also one that only redefines a core column, e.g. a longer varchar) and every column no vendor db_schema.xml declares
 * (added by a legacy install script). Changelog/index/replica tables are `generated`, the rest is `core`.
 *
 * Connection: app/etc/env.php (same host, TLS options and user as the application), or DB_HOST, DB_NAME, DB_USER,
 * DB_PASSWORD [, DB_SSL_CA, DB_TABLE_PREFIX] from the environment. Take both snapshots as the same user: routine and
 * view definitions are only visible to some users. Integer keys in env.php driver_options carry the numbering of the PHP
 * that wrote them (PHP 8.5 renumbered the pdo_mysql attributes above 1003, e.g. SSL_CA is 1009 on 8.3/8.4 and 1008 on
 * 8.5). Below PHP 8.5 they are read as 8.3/8.4 numbers. On PHP 8.5 a raw key above 1003 is ambiguous and stops the run
 * unless DB_PDO_NUMBERING=84 (env.php written on PHP 8.3/8.4) or 85 (written on 8.5) says which; the setting applies on
 * any PHP. Mapped keys are reported on stderr. Keys written as \PDO::MYSQL_ATTR_* constants need none of this.
 *
 * Also a function library: required from another script, it defines its functions and runs nothing.
 *
 * diff levels: FAIL  a protected table/column/index/FK/check/partitioning or a custom trigger/routine/view/event
 *                    disappeared or changed, exact row count or content hash changed, AUTO_INCREMENT went down
 *              WARN  charset/collation-only change, comment change or new objects on a protected table (2.4.8 converts
 *                    every declared table and its varchar/text columns from utf8mb3 to utf8mb4, custom tables too)
 *              INFO  changes on core/generated tables, an index/FK renamed with the same definition, row estimates
 * After the detail lines, one `TABLE` line per protected table that changed: charset/collation only, STRUCTURE, DATA.
 * Exit code 1 when there is at least one FAIL, 2 on usage errors or snapshots of another format.
 */

const FORMAT = 3;
const GENERATED = '/(_cl|_replica|_tmp|_idx)$|_index_(store|website)\d*$|^inventory_stock_\d+$/';
const SEQUENCE = '/^sequence_/';
// Magento's own tables that no db_schema.xml declares (created by the installer, the DB cache/session backends and the
// grid indexers). Every upgrade writes to them: without this they would count as yours, and each run would end in FAIL.
const CORE_UNDECLARED = '/^(flag|setup_module)$/';
const GENERATED_UNDECLARED = '/^(cache|cache_tag|session|\w+_grid_flat)$/';
const PROTECTED_CLASSES = ['custom', 'undeclared', 'sequence'];
// pdo_mysql attribute numbers on PHP <= 8.4 (verified on 8.3 and 8.4). PHP 8.5 moved DIRECT_QUERY, so every number
// above 1003 is one lower there (verified on 8.5): 1009 (SSL_CA) becomes 1008, and 1014 means LOCAL_INFILE_DIRECTORY,
// not SSL_VERIFY_SERVER_CERT.
const PDO_MYSQL_84 = [1004 => 'DIRECT_QUERY', 1005 => 'FOUND_ROWS', 1006 => 'IGNORE_SPACE', 1007 => 'SSL_KEY', 1008 => 'SSL_CERT',
    1009 => 'SSL_CA', 1010 => 'SSL_CAPATH', 1011 => 'SSL_CIPHER', 1012 => 'SERVER_PUBLIC_KEY', 1013 => 'MULTI_STATEMENTS',
    1014 => 'SSL_VERIFY_SERVER_CERT', 1015 => 'LOCAL_INFILE_DIRECTORY'];

function arg(array $argv, string $name, ?string $default = null): ?string
{
    foreach ($argv as $a) {
        if ($a === "--$name") {
            return '1';
        }
        if (str_starts_with($a, "--$name=")) {
            return substr($a, strlen($name) + 3);
        }
    }
    return $default;
}

/** MySQL identifier quoting */
function qi(string $name): string
{
    return '`' . str_replace('`', '``', $name) . '`';
}

function pdoMysqlAttr(string $name): int
{
    return defined("Pdo\\Mysql::ATTR_$name") ? constant("Pdo\\Mysql::ATTR_$name") : constant("PDO::MYSQL_ATTR_$name");
}

/**
 * Re-keys driver_options written as integer literals in env.php ($source) to this PHP's pdo_mysql constants.
 * $numbering ('84' or '85', DB_PDO_NUMBERING) is the numbering of the PHP that wrote env.php; without it, raw keys are
 * read as 8.3/8.4 numbers on a PHP that has those, and refused on PHP 8.5, where they are ambiguous.
 * Keys written as constants are already this PHP's numbers and stay as they are.
 * @return array{0: array, 1: string[]} options, notes for stderr
 */
function driverOptions(array $opts, string $source, string|Closure $attr = 'pdoMysqlAttr', ?string $numbering = null): array
{
    $out = [];
    $notes = [];
    foreach ($opts as $k => $v) {
        if (!is_int($k) || $k < 1004 || !preg_match('/(?<![\w:\\\\$])([\'"]?)' . $k . '\1\s*=>/', $source)) {
            $out[$k] = $v;
            continue;
        }
        $use = 'write it as a \PDO::MYSQL_ATTR_* constant, or connect with DB_HOST/DB_NAME/DB_USER/DB_PASSWORD[/DB_SSL_CA]';
        $written = $numbering ?? ($attr('SSL_CA') === 1009 ? '84' : null);
        if (!in_array($written, ['84', '85'], true)) {
            throw new RuntimeException("env.php driver_options: raw key $k is ambiguous on PHP " . PHP_VERSION . ' (PHP 8.5 renumbered'
                . ' the pdo_mysql attributes: 1008 is SSL_CERT in an env.php written on PHP 8.3/8.4 and SSL_CA in one written'
                . " on 8.5). Set DB_PDO_NUMBERING=84 or DB_PDO_NUMBERING=85 to say which PHP wrote env.php, or $use");
        }
        // PHP 8.5: DIRECT_QUERY is gone from the pdo_mysql range, every attribute after it is one lower
        $table = $written === '84' ? PDO_MYSQL_84 : array_combine(range(1004, 1014), array_slice(PDO_MYSQL_84, 1));
        if (!isset($table[$k])) {
            throw new RuntimeException("env.php driver_options: raw key $k is not a pdo_mysql attribute of PHP "
                . ($written === '84' ? '8.3/8.4' : '8.5') . "; $use");
        }
        $out[$new = $attr($table[$k])] = $v;
        $notes[] = sprintf('env.php driver_options: raw key %d read as ATTR_%s (PHP %s numbering), passed as %d on PHP %s',
            $k, $table[$k], $written === '84' ? '8.3/8.4' : '8.5', $new, PHP_VERSION);
    }
    return [$out, $notes];
}

/** $snapshot: read everything in one READ ONLY consistent-snapshot transaction; false gives a plain connection */
function connect(string $root, bool $snapshot = true): array
{
    if (getenv('DB_HOST')) {
        if (!getenv('DB_NAME') || !getenv('DB_USER')) { // a DSN without a schema connects fine and sees no tables
            throw new RuntimeException('DB_HOST is set: DB_NAME and DB_USER must be set too (or unset DB_HOST to use app/etc/env.php)');
        }
        $c = ['host' => getenv('DB_HOST'), 'dbname' => getenv('DB_NAME'), 'username' => getenv('DB_USER'),
              'password' => (string)getenv('DB_PASSWORD'), 'driver_options' => []];
        if ($ca = getenv('DB_SSL_CA')) {
            $c['driver_options'][pdoMysqlAttr('SSL_CA')] = $ca;
        }
        $prefix = (string)getenv('DB_TABLE_PREFIX');
    } else {
        $file = "$root/app/etc/env.php";
        $env = require $file;
        $c = $env['db']['connection']['default'];
        [$c['driver_options'], $notes] = driverOptions($c['driver_options'] ?? [], (string)file_get_contents($file), 'pdoMysqlAttr',
            getenv('DB_PDO_NUMBERING') ?: null);
        foreach ($notes as $n) {
            fwrite(STDERR, "$n\n");
        }
        $prefix = (string)($env['db']['table_prefix'] ?? '');
    }
    [$host, $port] = array_pad(explode(':', $c['host'], 2), 2, null);
    $dsn = "mysql:host=$host;dbname={$c['dbname']};charset=utf8mb4" . ($port ? ";port=$port" : '');
    $pdo = new PDO($dsn, $c['username'], $c['password'], $c['driver_options'] + [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("SET SESSION time_zone='+00:00', SESSION group_concat_max_len=1048576");
    // current AUTO_INCREMENT/sizes instead of cached statistics; GIPK columns (my_row_id) visible. Older servers: skip.
    foreach (['information_schema_stats_expiry=0', 'show_gipk_in_create_table_and_information_schema=ON'] as $set) {
        try {
            $pdo->exec("SET SESSION $set");
        } catch (PDOException $e) {
        }
    }
    if ($snapshot) {
        $pdo->exec('START TRANSACTION READ ONLY, WITH CONSISTENT SNAPSHOT');
    }
    return [$pdo, $c['dbname'], $prefix];
}

/** etc/db_schema.xml files at any depth under $dir; hidden, Test, tests and node_modules dirs skipped, symlinks followed once */
function schemaFiles(string $dir): array
{
    $out = [];
    $seen = [];
    $stack = [$dir];
    while ($stack) {
        $d = array_pop($stack);
        $real = realpath($d);
        if ($real === false || isset($seen[$real])) {
            continue;
        }
        $seen[$real] = true;
        if (is_file("$d/etc/db_schema.xml")) {
            $out[] = "$d/etc/db_schema.xml";
        }
        foreach (scandir($d) ?: [] as $e) {
            if ($e[0] !== '.' && !in_array($e, ['Test', 'tests', 'node_modules'], true) && is_dir("$d/$e")) {
                $stack[] = "$d/$e";
            }
        }
    }
    sort($out);
    return $out;
}

/** table => ['modules' => [..], 'columns' => [name => true]] declared by the given db_schema.xml files */
function declared(array $files, string $prefix): array
{
    $out = [];
    foreach ($files as $file) {
        $xml = @simplexml_load_file($file);
        if (!$xml) {
            fwrite(STDERR, "unreadable db_schema.xml: $file\n");
            continue;
        }
        $module = basename(dirname($file, 3)) . '/' . basename(dirname($file, 2));
        foreach ($xml->table as $t) {
            $name = $prefix . (string)$t['name'];
            $out[$name]['modules'][] = $module;
            $out[$name]['columns'] ??= [];
            foreach ($t->column as $col) {
                if (!in_array((string)$col['disabled'], ['true', '1'], true)) {
                    $out[$name]['columns'][(string)$col['name']] = true;
                }
            }
        }
    }
    return $out;
}

/**
 * [custom, vendor] declarations. A db_schema.xml under a CUSTOM_PATHS entry is custom, also when it sits in vendor/,
 * directly or through a symlink below the entry (vendor/acme/module-x -> ../../packages/x of a path repository).
 */
function schemaSets(string $root, string $customPaths, string $prefix): array
{
    $customFiles = $mine = $customReal = [];
    foreach (preg_split('/\s+/', trim($customPaths)) as $dir) {
        if ($dir !== '' && is_dir("$root/$dir")) {
            $mine[] = rtrim((string)realpath("$root/$dir"), '/') . '/';
            array_push($customFiles, ...schemaFiles("$root/$dir"));
        } elseif ($dir !== '') { // a typo here turns your tables into core tables, which are only listed
            fwrite(STDERR, "WARN CUSTOM_PATHS entry not found under $root: $dir\n");
        }
    }
    foreach ($customFiles as $f) {
        $customReal[(string)realpath($f)] = true;
    }
    $vendorFiles = [];
    foreach (['/*/*', '/*/*/*', '/*/*/*/*'] as $depth) {
        foreach (glob("$root/vendor$depth/etc/db_schema.xml") ?: [] as $f) {
            $real = (string)realpath($f);
            if (!isset($customReal[$real]) && !array_filter($mine, fn($m) => str_starts_with($real, $m))) {
                $vendorFiles[] = $f;
            }
        }
    }
    return [declared($customFiles, $prefix), declared($vendorFiles, $prefix)];
}

function tableClass(string $table, string $prefix, array $vendor, array $custom): string
{
    $bare = $prefix !== '' && str_starts_with($table, $prefix) ? substr($table, strlen($prefix)) : $table;
    return match (true) {
        isset($vendor[$table]) => 'core',
        isset($custom[$table]) => 'custom',
        (bool)preg_match(SEQUENCE, $bare) => 'sequence',
        (bool)preg_match(GENERATED, $bare), (bool)preg_match(GENERATED_UNDECLARED, $bare) => 'generated',
        (bool)preg_match(CORE_UNDECLARED, $bare) => 'core',
        default => 'undeclared',
    };
}

/**
 * Your columns on a core table: what a db_schema.xml under CUSTOM_PATHS declares, also when it only redefines a core
 * column, plus what no vendor db_schema.xml declares (legacy install scripts): the rule for undeclared tables, per column.
 * $vendor null = a core table nobody declares (flag, setup_module): nothing there is yours.
 */
function customColumns(array $dbColumns, array $custom, ?array $vendor): array
{
    return array_keys(array_intersect_key($dbColumns, $custom + ($vendor === null ? [] : array_diff_key($dbColumns, $vendor))));
}

function norm(?string $s): string
{
    return $s === null ? 'NULL' : preg_replace('/\butf8(?!mb)/', 'utf8mb3', $s);
}

function snap(string $root, string $out, bool $hash, int $hashMaxMb, int $rowsMaxMb, ?string $likeFile = null): void
{
    $like = $likeFile === null ? null : (json_decode((string)@file_get_contents($likeFile), true)['tables'] ?? null);
    if ($likeFile !== null && !is_array($like)) {
        throw new RuntimeException("--like: $likeFile is not a readable fingerprint");
    }
    [$pdo, $db, $prefix] = connect($root);
    [$custom, $vendor] = schemaSets($root, getenv('CUSTOM_PATHS') ?: 'app/code', $prefix);

    $q = fn(string $sql) => $pdo->query($sql)->fetchAll(PDO::FETCH_NUM);
    $S = $pdo->quote($db);
    $tables = $estimate = [];
    foreach ($q("SELECT TABLE_NAME, ENGINE, ROW_FORMAT, TABLE_COLLATION, ROUND((DATA_LENGTH+INDEX_LENGTH)/1048576), TABLE_ROWS,
                        AUTO_INCREMENT, TABLE_COMMENT
                 FROM information_schema.TABLES WHERE TABLE_SCHEMA=$S AND TABLE_TYPE='BASE TABLE'") as [$t, $e, $rf, $coll, $mb, $est, $ai, $cm]) {
        $class = tableClass($t, $prefix, $vendor, $custom);
        $estimate[$t] = (int)$est;
        $tables[$t] = ['class' => $class, 'modules' => implode(',', array_unique($custom[$t]['modules'] ?? [])),
                       'engine' => $e, 'row_format' => $rf, 'collation' => norm($coll), 'comment' => (string)$cm, 'mb' => (int)$mb,
                       'auto_increment' => $ai === null ? null : (int)$ai, 'partitioning' => '',
                       'columns' => [], 'indexes' => [], 'fks' => [], 'checks' => [], 'custom_columns' => [],
                       'rows' => null, 'rows_approx' => false, 'hash' => null];
    }
    if (!$tables) { // a wrong DB_NAME, or a user without rights on the schema: an empty fingerprint would compare as "unchanged"
        throw new RuntimeException("no tables visible in schema '$db': nothing to fingerprint");
    }
    // after a server restart information_schema reports the persisted counter (one below the next id) until the table
    // is opened: open each one first, then read AUTO_INCREMENT again
    // (MySQL 8.4 reports NULL for a counter that was never used: the next id is 1 there, same as "1" on 8.0)
    $counters = array_column($q("SELECT TABLE_NAME, 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=$S AND EXTRA LIKE '%auto_increment%'"), 1, 0);
    foreach (array_keys(array_intersect_key($counters, $tables)) as $t) {
        $q('SELECT 1 FROM ' . qi($t) . ' LIMIT 1');
        $tables[$t]['auto_increment'] = 1;
    }
    foreach ($q("SELECT TABLE_NAME, AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA=$S AND AUTO_INCREMENT IS NOT NULL") as [$t, $ai]) {
        if (isset($tables[$t])) {
            $tables[$t]['auto_increment'] = max(1, (int)$ai);
        }
    }
    foreach ($q("SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, CHARACTER_SET_NAME, COLLATION_NAME,
                        GENERATION_EXPRESSION
                 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=$S ORDER BY TABLE_NAME, ORDINAL_POSITION") as $r) {
        if (isset($tables[$r[0]])) {
            // definition | charset: kept apart so a charset-only conversion can be told from a structural change
            $tables[$r[0]]['columns'][$r[1]] = [norm($r[2]) . ' null=' . $r[3] . ' default=' . norm($r[4]) . ' ' . $r[5]
                . ((string)$r[8] !== '' ? ' AS ' . norm($r[8]) : ''), norm($r[6]) . '/' . norm($r[7])];
        }
    }
    foreach ($tables as $t => &$info) {
        if ($info['class'] === 'core') {
            $info['custom_columns'] = customColumns($info['columns'], $custom[$t]['columns'] ?? [], isset($vendor[$t]) ? $vendor[$t]['columns'] : null);
        }
    }
    unset($info);
    foreach ($q("SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, INDEX_TYPE, MAX(IS_VISIBLE),
                        GROUP_CONCAT(CONCAT(IFNULL(COLUMN_NAME, CONCAT('(', EXPRESSION, ')')), IFNULL(CONCAT('(', SUB_PART, ')'), ''),
                                            IF(COLLATION = 'D', ' DESC', '')) ORDER BY SEQ_IN_INDEX)
                 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=$S GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE, INDEX_TYPE") as $r) {
        if (isset($tables[$r[0]])) {
            $tables[$r[0]]['indexes'][$r[1]] = ($r[2] ? '' : 'UNIQUE ') . "$r[3]($r[5])" . ($r[4] === 'NO' ? ' INVISIBLE' : '');
        }
    }
    foreach ($q("SELECT k.TABLE_NAME, k.CONSTRAINT_NAME, GROUP_CONCAT(k.COLUMN_NAME ORDER BY k.ORDINAL_POSITION), k.REFERENCED_TABLE_NAME,
                        GROUP_CONCAT(k.REFERENCED_COLUMN_NAME ORDER BY k.ORDINAL_POSITION), r.UPDATE_RULE, r.DELETE_RULE
                 FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r
                   ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME AND r.TABLE_NAME=k.TABLE_NAME
                 WHERE k.TABLE_SCHEMA=$S AND k.REFERENCED_TABLE_NAME IS NOT NULL
                 GROUP BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.REFERENCED_TABLE_NAME, r.UPDATE_RULE, r.DELETE_RULE") as $r) {
        if (isset($tables[$r[0]])) {
            $tables[$r[0]]['fks'][$r[1]] = "($r[2]) -> $r[3]($r[4]) on update $r[5] on delete $r[6]";
        }
    }
    foreach ($q("SELECT tc.TABLE_NAME, tc.CONSTRAINT_NAME, cc.CHECK_CLAUSE, tc.ENFORCED
                 FROM information_schema.TABLE_CONSTRAINTS tc JOIN information_schema.CHECK_CONSTRAINTS cc
                   ON cc.CONSTRAINT_SCHEMA=tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME=tc.CONSTRAINT_NAME
                 WHERE tc.TABLE_SCHEMA=$S AND tc.CONSTRAINT_TYPE='CHECK'") as $r) {
        if (isset($tables[$r[0]])) {
            $tables[$r[0]]['checks'][$r[1]] = norm($r[2]) . ($r[3] === 'NO' ? ' NOT ENFORCED' : '');
        }
    }
    foreach ($q("SELECT TABLE_NAME, CONCAT_WS(' ', PARTITION_METHOD, PARTITION_EXPRESSION, SUBPARTITION_METHOD, SUBPARTITION_EXPRESSION),
                        GROUP_CONCAT(CONCAT_WS(' ', PARTITION_NAME, SUBPARTITION_NAME, PARTITION_DESCRIPTION)
                                     ORDER BY PARTITION_ORDINAL_POSITION, SUBPARTITION_ORDINAL_POSITION SEPARATOR ', ')
                 FROM information_schema.PARTITIONS WHERE TABLE_SCHEMA=$S AND PARTITION_NAME IS NOT NULL
                 GROUP BY TABLE_NAME, PARTITION_METHOD, PARTITION_EXPRESSION, SUBPARTITION_METHOD, SUBPARTITION_EXPRESSION") as $r) {
        if (isset($tables[$r[0]])) {
            $tables[$r[0]]['partitioning'] = "$r[1]: $r[2]";
        }
    }
    $pk = [];
    foreach ($q("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=$S AND INDEX_NAME='PRIMARY'
                 ORDER BY TABLE_NAME, SEQ_IN_INDEX") as [$t, $c]) {
        $pk[$t][] = $c;
    }
    $skipped = $approx = [];
    foreach ($tables as $t => &$info) {
        if (!in_array($info['class'], PROTECTED_CLASSES, true)) {
            continue;
        }
        // --like: what the earlier fingerprint counted and hashed is counted and hashed again, whatever the size is now
        $was = $like[$t] ?? null;
        if ($was ? $was['rows_approx'] : ($rowsMaxMb > 0 && $info['mb'] > $rowsMaxMb)) {
            [$info['rows'], $info['rows_approx']] = [$estimate[$t], true];
            $approx[] = "$t ({$info['mb']} MB)";
        } else {
            $info['rows'] = (int)$q('SELECT COUNT(*) FROM ' . qi($t))[0][0];
        }
        if ($was ? $was['hash'] === null : !$hash) {
            continue;
        }
        if (!$was && $info['mb'] > $hashMaxMb) {
            $skipped[] = "$t ({$info['mb']} MB)";
            continue;
        }
        // one hash per column over (primary key, value) of every row, so a column added later leaves the others
        // comparable; text hashed as utf8mb4: the same text gives the same hash before and after a charset conversion
        $val = fn($c) => 'IFNULL(' . ($info['columns'][$c][1] === 'NULL/NULL' ? qi($c) : 'CONVERT(' . qi($c) . ' USING utf8mb4)') . ', 0x00)';
        $key = implode('', array_map(fn($c) => $val($c) . ', ', $pk[$t] ?? []));
        $cols = array_keys($info['columns']);
        $sel = array_map(function ($c) use ($val, $key) {
            $crc = "CAST(CRC32(CONCAT_WS(0x1F, $key" . $val($c) . ')) AS UNSIGNED)';
            return "COALESCE(BIT_XOR($crc), 0), COALESCE(SUM($crc), 0)";
        }, $cols);
        $h = $q('SELECT ' . implode(', ', $sel) . ' FROM ' . qi($t))[0];
        $info['hash'] = [];
        foreach ($cols as $n => $c) {
            $info['hash'][$c] = $h[2 * $n] . ':' . $h[2 * $n + 1];
        }
    }
    unset($info);
    $triggers = [];
    foreach ($q("SELECT TRIGGER_NAME, ACTION_TIMING, EVENT_MANIPULATION, EVENT_OBJECT_TABLE, MD5(ACTION_STATEMENT), DEFINER
                 FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=$S") as $r) {
        $triggers[$r[0]] = "$r[1] $r[2] ON $r[3] body=$r[4] definer=$r[5]";
    }
    $routines = [];
    foreach ($q("SELECT CONCAT(ROUTINE_TYPE, ' ', ROUTINE_NAME),
                        CONCAT(IFNULL(MD5(ROUTINE_DEFINITION), 'body-not-visible'), ' definer=', DEFINER, ' ', SECURITY_TYPE)
                 FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=$S
                 UNION ALL SELECT CONCAT('VIEW ', TABLE_NAME), CONCAT(MD5(VIEW_DEFINITION), ' definer=', DEFINER, ' ', SECURITY_TYPE)
                 FROM information_schema.VIEWS WHERE TABLE_SCHEMA=$S
                 UNION ALL SELECT CONCAT('EVENT ', EVENT_NAME), CONCAT(MD5(EVENT_DEFINITION), ' definer=', DEFINER, ' ', STATUS,
                                         ' every=', IFNULL(CONCAT(INTERVAL_VALUE, ' ', INTERVAL_FIELD), 'once'))
                 FROM information_schema.EVENTS WHERE EVENT_SCHEMA=$S") as $r) {
        $routines[$r[0]] = $r[1];
    }
    ksort($tables);
    ksort($triggers);
    ksort($routines);
    $meta = ['format' => FORMAT, 'taken' => gmdate('c'), 'server' => $q('SELECT @@version')[0][0], 'database' => $db,
             'hash' => $hash, 'hash_skipped' => $skipped, 'rows_approx' => $approx];
    $json = json_encode(compact('meta', 'tables', 'triggers', 'routines'),
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    // a full or missing directory must not look like a fingerprint: whole file or an error
    if (@file_put_contents("$out.tmp", $json) !== strlen($json) || !@rename("$out.tmp", $out)) {
        @unlink("$out.tmp");
        throw new RuntimeException("cannot write $out");
    }
    $n = array_count_values(array_column($tables, 'class'));
    printf("snapshot %s: mysql %s, schema %s, %d tables (%s)%s%s\n", $out, $meta['server'], $db, count($tables),
        implode(', ', array_map(fn($k, $v) => "$v $k", array_keys($n), $n)),
        $approx ? '; row estimates (' . ($like ? 'as in --like' : "> $rowsMaxMb MB") . '): ' . implode(', ', $approx) : '',
        $skipped ? "; hash skipped (> $hashMaxMb MB): " . implode(', ', $skipped) : '');
    if (!$custom) {
        fwrite(STDERR, "WARN no db_schema.xml found under CUSTOM_PATHS: every non-vendor table is 'undeclared' (still protected)\n");
    }
}

/** @return string[] "LEVEL table: message" lines, then one "TABLE table (class): ..." line per protected table that changed */
function diff(array $a, array $b, ?string $volatile): array
{
    $out = $summary = [];
    foreach ($a['tables'] as $t => $x) {
        $protected = in_array($x['class'], PROTECTED_CLASSES, true);
        $lvl = $protected ? 'FAIL' : 'INFO';
        $label = "TABLE $t ({$x['class']}" . (($x['modules'] ?? '') !== '' ? " {$x['modules']}" : '') . ')';
        $y = $b['tables'][$t] ?? null;
        if ($y === null) {
            // generated tables (changelogs, index replicas) come and go; anything else that is gone needs a look
            $mine = $protected || !empty($x['custom_columns']); // a core table that carries your columns is yours to lose
            $out[] = ($x['class'] === 'generated' ? 'INFO' : ($mine ? 'FAIL' : 'WARN')) . " $t: table dropped ({$x['class']})"
                . (!$protected && $mine ? ' with your columns ' . implode(', ', $x['custom_columns']) : '');
            if ($mine) {
                $summary[] = "$label: DROPPED";
            }
            continue;
        }
        $struct = $data = $charset = $charsetCols = [];
        // summary buckets: everything on a protected table; on a core table only your custom columns
        foreach ($x['columns'] as $c => [$def, $cs]) {
            $mine = $protected || in_array($c, $x['custom_columns'], true);
            $to = $y['columns'][$c] ?? null;
            if ($to === null) {
                $out[] = ($mine ? 'FAIL' : 'INFO') . " $t.$c: column dropped";
                $mine && $struct[] = "column $c dropped";
            } elseif ($to[0] !== $def) {
                $out[] = ($mine ? 'FAIL' : 'INFO') . " $t.$c: definition changed: $def => $to[0]" . ($to[1] !== $cs ? " (charset $cs => $to[1])" : '');
                $mine && $struct[] = "column $c changed";
            } elseif ($to[1] !== $cs) {
                $out[] = ($mine ? 'WARN' : 'INFO') . " $t.$c: charset $cs => $to[1]";
                $mine && $charsetCols["$cs => $to[1]"][] = $c;
            }
        }
        foreach (array_diff_key($y['columns'], $x['columns']) as $c => $v) {
            $out[] = ($protected ? 'WARN' : 'INFO') . " $t.$c: column added: $v[0]";
            $protected && $struct[] = "column $c added";
        }
        foreach (['indexes' => 'index', 'fks' => 'foreign key', 'checks' => 'check constraint'] as $k => $what) {
            $new = array_diff_key($y[$k], $x[$k]);
            foreach ($x[$k] as $n => $v) {
                if (isset($y[$k][$n])) {
                    if ($y[$k][$n] !== $v) {
                        $out[] = "$lvl $t: $what $n changed: $v => {$y[$k][$n]}";
                        $protected && $struct[] = "$what $n changed";
                    }
                } elseif ($n !== 'PRIMARY' && ($to = array_search($v, array_diff_key($new, ['PRIMARY' => 1]), true)) !== false) {
                    unset($new[$to]);
                    $out[] = "INFO $t: $what $n renamed to $to, same definition $v";
                    $protected && $struct[] = "$what $n renamed to $to";
                } else {
                    $out[] = "$lvl $t: $what $n dropped: $v";
                    $protected && $struct[] = "$what $n dropped";
                }
            }
            foreach ($new as $n => $v) {
                $out[] = ($protected ? 'WARN' : 'INFO') . " $t: $what $n added: $v";
                $protected && $struct[] = "$what $n added";
            }
        }
        foreach (['engine', 'row_format', 'partitioning'] as $k) {
            if ($x[$k] !== $y[$k]) {
                $out[] = "$lvl $t: $k " . ($x[$k] ?: 'none') . ' => ' . ($y[$k] ?: 'none');
                $protected && $struct[] = "$k changed";
            }
        }
        if ($x['comment'] !== $y['comment']) {
            $out[] = ($protected ? 'WARN' : 'INFO') . " $t: comment '{$x['comment']}' => '{$y['comment']}'";
            $protected && $struct[] = 'comment changed';
        }
        if ($x['collation'] !== $y['collation']) {
            $out[] = ($protected ? 'WARN' : 'INFO') . " $t: table collation {$x['collation']} => {$y['collation']}";
            $protected && $charset[] = "table default {$x['collation']} => {$y['collation']}";
        }
        $vol = $volatile && preg_match($volatile, $t);
        if (!$vol && $x['auto_increment'] !== null && ($y['auto_increment'] ?? 0) < $x['auto_increment']) {
            $out[] = ($protected ? 'FAIL' : ($x['class'] === 'generated' ? 'INFO' : 'WARN'))
                . " $t: AUTO_INCREMENT went down {$x['auto_increment']} => " . ($y['auto_increment'] ?? 'none') . ' (ids can be reused)';
            $protected && $data[] = 'AUTO_INCREMENT went down';
        }
        if ($protected && !$vol) {
            $exact = !$x['rows_approx'] && !$y['rows_approx'];
            // compared in the first fingerprint, not in the second (the table grew across --rows-max-mb / --hash-max-mb):
            // silence here would read as "unchanged"
            foreach ([[!$x['rows_approx'] && $y['rows_approx'], 'rows were counted'], [$x['hash'] !== null && $y['hash'] === null, 'content was hashed']] as [$lost, $what]) {
                if ($lost) {
                    $out[] = "FAIL $t: $what in the first fingerprint and not in the second: not compared (take the second with --like=<first>)";
                    $data[] = 'not compared';
                }
            }
            if ($exact && $x['rows'] !== $y['rows']) {
                $out[] = "FAIL $t: rows {$x['rows']} => " . ($y['rows'] ?? 'not counted');
                $data[] = "rows {$x['rows']} => " . ($y['rows'] ?? 'not counted');
            } else {
                if ($x['rows'] !== $y['rows']) {
                    $out[] = "INFO $t: rows ~{$x['rows']} => ~{$y['rows']} (information_schema estimate, not compared)";
                }
                // only the columns both snapshots have: a column added or dropped is reported above
                $changed = $x['hash'] !== null && $y['hash'] !== null
                    ? array_keys(array_diff_assoc(array_intersect_key($x['hash'], $y['hash']), $y['hash'])) : [];
                if ($changed) {
                    $in = 'content hash changed in column' . (count($changed) > 1 ? 's ' : ' ') . implode(', ', $changed);
                    $out[] = "FAIL $t: $in" . ($exact ? " with the same row count ({$x['rows']} rows)" : '');
                    $data[] = $in;
                }
            }
        }
        foreach ($charsetCols as $tr => $cols) {
            $charset[] = (count($cols) > 1 ? 'columns ' : 'column ') . implode(', ', $cols) . ": $tr";
        }
        $parts = [];
        if ($struct) {
            $parts[] = 'STRUCTURE: ' . implode(', ', $struct);
        }
        if ($charset) {
            $parts[] = ($struct || $data ? 'charset/collation: ' : 'charset/collation only: ') . implode('; ', $charset);
        }
        if ($data) {
            $parts[] = 'DATA: ' . implode(', ', $data);
        }
        if ($parts) {
            $summary[] = "$label: " . implode(' | ', $parts);
        }
    }
    foreach (array_diff_key($b['tables'], $a['tables']) as $t => $y) {
        $out[] = "INFO $t: table added ({$y['class']})";
    }
    foreach (['triggers' => 'trigger', 'routines' => 'routine/view/event'] as $k => $what) {
        foreach ($a[$k] as $n => $v) {
            // mview triggers (trg_*) are regenerated by setup:upgrade / indexer mode changes
            $l = ($k === 'triggers' && str_starts_with($n, 'trg_')) ? 'INFO' : 'FAIL';
            if (!isset($b[$k][$n])) {
                $out[] = "$l $what $n: dropped";
            } elseif ($b[$k][$n] !== $v) {
                $out[] = "$l $what $n: changed: $v => {$b[$k][$n]}";
            }
        }
        foreach (array_diff_key($b[$k], $a[$k]) as $n => $v) {
            $out[] = "INFO $what $n: added";
        }
    }
    sort($out);
    sort($summary);
    return array_merge($out, $summary);
}

function check(bool $ok, string $what): void
{
    if (!$ok) {
        fwrite(STDERR, "selftest FAILED: $what\n");
        exit(1);
    }
}

function snapshotSelftest(): void
{
    $t = fn(string $class, array $cols, array $more = []) => $more + ['class' => $class, 'modules' => '', 'engine' => 'InnoDB',
        'row_format' => 'Dynamic', 'collation' => 'utf8mb3_general_ci', 'comment' => '', 'auto_increment' => null, 'partitioning' => '',
        'columns' => $cols, 'indexes' => ['PRIMARY' => 'UNIQUE BTREE(id)'], 'fks' => [], 'checks' => [], 'custom_columns' => [],
        'rows' => $class === 'core' || $class === 'generated' ? null : 5, 'rows_approx' => false, 'hash' => null];
    $id = ['int null=NO default=NULL ', 'NULL/NULL'];
    $txt = ['varchar(10) null=YES default=NULL ', 'utf8mb3/utf8mb3_general_ci'];
    $mb4 = 'utf8mb4/utf8mb4_general_ci';
    $a = ['tables' => [
        'conv' => $t('custom', ['id' => $id, 'a' => $txt, 'b' => $txt], ['modules' => 'Acme/Foo']),
        'ren' => $t('custom', ['id' => $id, 'code' => $txt], ['indexes' => ['PRIMARY' => 'UNIQUE BTREE(id)', 'IDX_OLD' => 'BTREE(code)'],
            'fks' => ['FK_OLD' => '(code) -> conv(a) on update RESTRICT on delete CASCADE']]),
        'lost' => $t('custom', ['id' => $id, 'g' => ['int null=YES default=NULL VIRTUAL GENERATED AS (`id` * 2)', 'NULL/NULL']],
            ['indexes' => ['PRIMARY' => 'UNIQUE BTREE(id)', 'IDX_G' => 'BTREE(g)'], 'checks' => ['CHK_ID' => '(`id` > 0)'],
             'partitioning' => 'HASH `id`: p0, p1', 'comment' => 'mine', 'auto_increment' => 6, 'hash' => ['id' => '1:1', 'g' => '2:2']]),
        'gone' => $t('undeclared', ['id' => $id]),
        'core' => $t('core', ['id' => $id, 'x' => $id, 'my_col' => $txt, 'my_txt' => $txt], ['custom_columns' => ['my_col', 'my_txt'],
            'auto_increment' => 100]),
        'sequence_order_1' => $t('sequence', ['sequence_value' => $id], ['auto_increment' => 4, 'rows' => 3]),
        'beat' => $t('custom', ['id' => $id], ['auto_increment' => 9]),
        'big' => $t('custom', ['id' => $id], ['rows' => 1000, 'rows_approx' => true]),
        'grew' => $t('custom', ['id' => $id], ['rows' => 1000, 'hash' => ['id' => '7:7']]),
        'pk' => $t('custom', ['id' => $id]),
        'core_gone' => $t('core', ['id' => $id, 'my_col' => $txt], ['custom_columns' => ['my_col']]),
        'hashed' => $t('custom', ['id' => $id, 'a' => $txt, 'b' => $txt], ['hash' => ['id' => '1:1', 'a' => '2:2', 'b' => '3:3']]),
        'grown' => $t('custom', ['id' => $id, 'a' => $txt], ['hash' => ['id' => '1:1', 'a' => '2:2']]),
        'thing_cl' => $t('generated', ['id' => $id]),
    ], 'triggers' => ['trg_a' => 'x', 'my_trigger' => 'x'], 'routines' => ['VIEW v' => 'm1 definer=a@% DEFINER']];
    $b = $a;
    $B = &$b['tables'];
    $B['conv']['columns']['a'][1] = $B['conv']['columns']['b'][1] = $mb4;                 // WARN x2: charset only
    $B['conv']['collation'] = 'utf8mb4_general_ci';                                       // WARN: table default
    $B['ren']['indexes'] = ['PRIMARY' => 'UNIQUE BTREE(id)', 'IDX_NEW' => 'BTREE(code)']; // INFO: renamed
    $B['ren']['fks'] = ['FK_NEW' => $a['tables']['ren']['fks']['FK_OLD']];                // INFO: renamed
    unset($B['lost']['indexes']['IDX_G'], $B['lost']['checks']['CHK_ID']);                 // FAIL x2
    $B['lost']['columns']['g'][0] = 'int null=YES default=NULL VIRTUAL GENERATED AS (`id` * 3)'; // FAIL: generated expression
    $B['lost']['partitioning'] = '';                                                      // FAIL
    $B['lost']['comment'] = 'yours';                                                      // WARN
    $B['lost']['rows'] = 4;                                                               // FAIL: row lost
    $B['lost']['auto_increment'] = 1;                                                     // FAIL: AUTO_INCREMENT down
    unset($B['gone'], $B['thing_cl']);                                                    // FAIL undeclared, INFO generated
    unset($B['core']['columns']['x'], $B['core']['columns']['my_col']);                   // INFO core, FAIL custom column
    $B['core']['columns']['my_txt'][1] = $mb4;                                            // WARN custom column charset
    $B['core']['auto_increment'] = 1;                                                     // WARN core AUTO_INCREMENT down
    $B['sequence_order_1']['rows'] = 2;                                                   // FAIL sequence rows
    $B['sequence_order_1']['auto_increment'] = 1;                                         // FAIL sequence AUTO_INCREMENT
    $B['beat']['rows'] = 9;                                                               // volatile: ignored
    $B['beat']['auto_increment'] = 1;                                                     // volatile: ignored
    $B['big']['rows'] = 1200;                                                             // INFO: estimate both times
    [$B['grew']['rows'], $B['grew']['rows_approx'], $B['grew']['hash']] = [900, true, null]; // FAIL x2: compared before, not after
    $B['pk']['indexes'] = ['PK_UNQ' => 'UNIQUE BTREE(id)'];                               // FAIL: PRIMARY is never "renamed"
    unset($B['core_gone']);                                                               // FAIL: core table with your column
    $B['hashed']['hash']['b'] = '9:9';                                                    // FAIL: same rows, other content
    $B['hashed']['columns']['c'] = $id;                                                   // WARN: column added ...
    $B['hashed']['hash']['c'] = '4:4';                                                    // ... its hash is not compared
    $B['grown']['columns']['is_active'] = $id;                                            // WARN: column added, content
    $B['grown']['hash']['is_active'] = '5:5';                                             // of the other columns unchanged
    unset($B);
    unset($b['triggers']['trg_a'], $b['triggers']['my_trigger']);                         // INFO mview, FAIL custom
    $b['routines'] = ['VIEW v' => 'm2 definer=a@% DEFINER', 'EVENT e' => 'x'];            // FAIL changed, INFO added
    $got = diff($a, $b, '/^beat$/');
    $want = [
        'FAIL core.my_col: column dropped',
        'FAIL core_gone: table dropped (core) with your columns my_col',
        'FAIL gone: table dropped (undeclared)',
        'FAIL grew: content was hashed in the first fingerprint and not in the second: not compared (take the second with --like=<first>)',
        'FAIL grew: rows were counted in the first fingerprint and not in the second: not compared (take the second with --like=<first>)',
        'FAIL hashed: content hash changed in column b with the same row count (5 rows)',
        'FAIL lost.g: definition changed: int null=YES default=NULL VIRTUAL GENERATED AS (`id` * 2) => int null=YES default=NULL VIRTUAL GENERATED AS (`id` * 3)',
        'FAIL lost: AUTO_INCREMENT went down 6 => 1 (ids can be reused)',
        'FAIL lost: check constraint CHK_ID dropped: (`id` > 0)',
        'FAIL lost: index IDX_G dropped: BTREE(g)',
        'FAIL lost: partitioning HASH `id`: p0, p1 => none',
        'FAIL lost: rows 5 => 4',
        'FAIL pk: index PRIMARY dropped: UNIQUE BTREE(id)',
        'FAIL routine/view/event VIEW v: changed: m1 definer=a@% DEFINER => m2 definer=a@% DEFINER',
        'FAIL sequence_order_1: AUTO_INCREMENT went down 4 => 1 (ids can be reused)',
        'FAIL sequence_order_1: rows 3 => 2',
        'FAIL trigger my_trigger: dropped',
        'INFO big: rows ~1000 => ~1200 (information_schema estimate, not compared)',
        'INFO core.x: column dropped',
        'INFO grew: rows ~1000 => ~900 (information_schema estimate, not compared)',
        'INFO ren: foreign key FK_OLD renamed to FK_NEW, same definition (code) -> conv(a) on update RESTRICT on delete CASCADE',
        'INFO ren: index IDX_OLD renamed to IDX_NEW, same definition BTREE(code)',
        'INFO routine/view/event EVENT e: added',
        'INFO thing_cl: table dropped (generated)',
        'INFO trigger trg_a: dropped',
        'WARN conv.a: charset utf8mb3/utf8mb3_general_ci => utf8mb4/utf8mb4_general_ci',
        'WARN conv.b: charset utf8mb3/utf8mb3_general_ci => utf8mb4/utf8mb4_general_ci',
        'WARN conv: table collation utf8mb3_general_ci => utf8mb4_general_ci',
        'WARN core.my_txt: charset utf8mb3/utf8mb3_general_ci => utf8mb4/utf8mb4_general_ci',
        'WARN core: AUTO_INCREMENT went down 100 => 1 (ids can be reused)',
        'WARN grown.is_active: column added: int null=NO default=NULL ',
        'WARN hashed.c: column added: int null=NO default=NULL ',
        'WARN lost: comment \'mine\' => \'yours\'',
        'WARN pk: index PK_UNQ added: UNIQUE BTREE(id)',
        'TABLE conv (custom Acme/Foo): charset/collation only: table default utf8mb3_general_ci => utf8mb4_general_ci; columns a, b: utf8mb3/utf8mb3_general_ci => utf8mb4/utf8mb4_general_ci',
        'TABLE core (core): STRUCTURE: column my_col dropped | charset/collation: column my_txt: utf8mb3/utf8mb3_general_ci => utf8mb4/utf8mb4_general_ci',
        'TABLE core_gone (core): DROPPED',
        'TABLE gone (undeclared): DROPPED',
        'TABLE grew (custom): DATA: not compared, not compared',
        'TABLE grown (custom): STRUCTURE: column is_active added',
        'TABLE hashed (custom): STRUCTURE: column c added | DATA: content hash changed in column b',
        'TABLE lost (custom): STRUCTURE: column g changed, index IDX_G dropped, check constraint CHK_ID dropped, partitioning changed, comment changed | DATA: AUTO_INCREMENT went down, rows 5 => 4',
        'TABLE pk (custom): STRUCTURE: index PRIMARY dropped, index PK_UNQ added',
        'TABLE ren (custom): STRUCTURE: index IDX_OLD renamed to IDX_NEW, foreign key FK_OLD renamed to FK_NEW',
        'TABLE sequence_order_1 (sequence): DATA: AUTO_INCREMENT went down, rows 3 => 2',
    ];
    check($got === $want, "diff classification, got:\n" . implode("\n", $got));
    check(diff($a, $a, null) === [], 'identical snapshots must not differ');
    $b['tables']['hashed']['hash']['a'] = '8:8';
    check(array_values(preg_grep('/^FAIL hashed/', diff($a, $b, null))) === ['FAIL hashed: content hash changed in columns a, b with the same row count (5 rows)'],
        'two changed columns: ' . implode(' / ', preg_grep('/hashed/', diff($a, $b, null))));
    check(norm('utf8_general_ci') === 'utf8mb3_general_ci' && norm('utf8mb4_bin') === 'utf8mb4_bin' && norm(null) === 'NULL', 'norm');
    check(qi('a`b') === '`a``b`', 'identifier quoting');
    // your columns on a core table: declared by you (also a redefined core column), or declared by nobody
    $db = array_fill_keys(['id', 'core_col', 'redefined', 'my_col', 'legacy'], 1);
    check(customColumns($db, ['redefined' => true, 'my_col' => true, 'not_in_db' => true], ['id' => true, 'core_col' => true, 'redefined' => true])
        === ['redefined', 'my_col', 'legacy'], 'custom columns: declared by you + declared by nobody');
    check(customColumns($db, [], null) === [], 'a core table nobody declares has no custom columns');

    $v = ['m2_cpe' => []];
    $c = ['m2_cpe' => [], 'm2_acme' => [], 'm2_acme_idx' => []];
    $cls = array_map(fn($n) => tableClass($n, 'm2_', $v, $c), ['m2_cpe', 'm2_acme', 'm2_acme_idx', 'm2_sequence_order_1',
        'm2_catalog_product_entity_cl', 'm2_legacy', 'sequence_order_1', 'm2_flag', 'm2_setup_module', 'm2_customer_grid_flat', 'm2_session',
        'm2_my_flag']);
    check($cls === ['core', 'custom', 'custom', 'sequence', 'generated', 'undeclared', 'sequence', 'core', 'core', 'generated', 'generated',
        'undeclared'], 'classify: ' . implode(',', $cls));

    // pdo_mysql numbering of PHP 8.5 (numbers above 1004 one lower, DIRECT_QUERY moved to 20) and of 8.3/8.4
    $php85 = fn(string $name) => $name === 'DIRECT_QUERY' ? 20 : array_search($name, PDO_MYSQL_84, true) - 1;
    $php84 = fn(string $name) => array_search($name, PDO_MYSQL_84, true);
    $refused = function (array $opts, string $src, Closure $attr, ?string $numbering): bool {
        try {
            driverOptions($opts, $src, $attr, $numbering);
            return false;
        } catch (RuntimeException $e) {
            return true;
        }
    };
    $src = "<?php return ['db' => ['connection' => ['default' => ['driver_options' => [1009 => '/ca.pem', '1014' => false,"
         . " \\PDO::ATTR_TIMEOUT => 5, 1002 => 'SET NAMES utf8mb4']]]]];";
    $opts = [1009 => '/ca.pem', 1014 => false, 2 => 5, 1002 => 'SET NAMES utf8mb4'];
    // on PHP 8.5 a raw key is ambiguous: refused unless DB_PDO_NUMBERING says which PHP wrote env.php
    check($refused($opts, $src, $php85, null) && $refused($opts, $src, $php85, '8.4'), 'raw keys on PHP 8.5 without DB_PDO_NUMBERING=84|85');
    [$o, $notes] = driverOptions($opts, $src, $php85, '84');
    check($o === [1008 => '/ca.pem', 1013 => false, 2 => 5, 1002 => 'SET NAMES utf8mb4'] && count($notes) === 2,
        'env.php written on 8.3/8.4, read on 8.5: ' . json_encode($o));
    // env.php written by Magento on PHP 8.5 (\PDO::MYSQL_ATTR_SSL_CA exported as 1008)
    [$o] = driverOptions([1008 => '/ca.pem', 1013 => true], '[1008 => 1, 1013 => 1]', $php85, '85');
    check($o === [1008 => '/ca.pem', 1013 => true], 'env.php written on 8.5, read on 8.5: ' . json_encode($o));
    [$o] = driverOptions([1008 => '/ca.pem', 1013 => true], '[1008 => 1, 1013 => 1]', $php84, '85');
    check($o === [1009 => '/ca.pem', 1014 => true], 'env.php written on 8.5, read on 8.4: ' . json_encode($o));
    [$o, $notes] = driverOptions($opts, $src, $php84, null);
    check($o === $opts && count($notes) === 2, 'raw keys on 8.3/8.4 are 8.3/8.4 numbers: ' . json_encode($o));
    [$o, $notes] = driverOptions([1008 => '/ca.pem'], "['driver_options' => [\\Pdo\\Mysql::ATTR_SSL_CA => '/ca.pem']]", $php85);
    check($o === [1008 => '/ca.pem'] && $notes === [], 'constant driver_options keys are kept');
    check($refused([1099 => 1], '[1099 => 1]', $php85, '84') && $refused([1015 => 1], '[1015 => 1]', $php85, '85'),
        'unknown raw driver_options key must be refused');
    if (extension_loaded('pdo_mysql')) {  // the tables above match this PHP's numbering
        check(pdoMysqlAttr('SSL_CA') === (PHP_VERSION_ID >= 80500 ? 1008 : 1009)
            && pdoMysqlAttr('SSL_VERIFY_SERVER_CERT') === (PHP_VERSION_ID >= 80500 ? 1013 : 1014), 'pdo_mysql numbering of PHP ' . PHP_VERSION);
        [$o] = driverOptions([1009 => '/ca.pem'], '[1009 => 1]', 'pdoMysqlAttr', '84');
        check($o === [pdoMysqlAttr('SSL_CA') => '/ca.pem'], 'raw key mapped to this PHP');
    }

    $root = sys_get_temp_dir() . '/db-snapshot-selftest-' . getmypid();
    $xml = fn(string $table, string $cols) => "<schema><table name=\"$table\">$cols</table></schema>";
    $files = ['app/code/Acme/Foo/etc/db_schema.xml' => $xml('acme_foo', '<column name="id"/>'),
              'app/code/Acme/Foo/Test/Unit/etc/db_schema.xml' => $xml('acme_test_only', ''),
              'app/code/Deep/a/b/c/Mod/etc/db_schema.xml' => $xml('acme_deep', '') . '',
              'app/code/Acme/Ext/etc/db_schema.xml' => $xml('core_t', '<column name="my_col"/><column name="old" disabled="true"/>'),
              'vendor/magento/module-x/etc/db_schema.xml' => $xml('core_t', '<column name="id"/><column name="old"/>'),
              'vendor/acme/forked/etc/db_schema.xml' => $xml('acme_forked', ''),
              'packages/path-repo/etc/db_schema.xml' => $xml('acme_path', '')];
    foreach ($files as $f => $body) {
        @mkdir(dirname("$root/$f"), 0777, true);
        file_put_contents("$root/$f", $body);
    }
    // what composer creates for a path repository: vendor/acme/path-repo -> ../../packages/path-repo
    $linked = @symlink('../../packages/path-repo', "$root/vendor/acme/path-repo");
    $sets = [];
    foreach (['app/code vendor/acme packages', 'app/code vendor/acme'] as $paths) {
        $sets[$paths] = schemaSets($root, $paths, 'm2_');
    }
    exec('rm -rf ' . escapeshellarg($root));
    foreach ($sets as $paths => [$custom, $vendor]) {
        $ck = array_keys($custom);
        sort($ck);
        check($ck === ['m2_acme_deep', 'm2_acme_foo', 'm2_acme_forked', 'm2_acme_path', 'm2_core_t'] || (!$linked && !in_array('packages', explode(' ', $paths), true)),
            "custom tables with CUSTOM_PATHS='$paths': " . implode(',', $ck));
        check(array_keys($vendor) === ['m2_core_t'], "vendor tables with CUSTOM_PATHS='$paths': " . implode(',', array_keys($vendor)));
        check(!$linked || tableClass('m2_acme_path', 'm2_', $vendor, $custom) === 'custom', "path repository with CUSTOM_PATHS='$paths' is custom");
        check(array_keys($custom['m2_core_t']['columns']) === ['my_col'], 'custom columns of a core table');
    }
    echo "selftest ok\n";
}

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) !== __FILE__) {
    return; // required as a library
}
$cmd = $argv[1] ?? '';
if ($cmd === 'selftest') {
    snapshotSelftest();
} elseif (in_array($cmd, ['snap', 'diff'], true) && isset($argv[3])
    && ($bad = preg_grep($cmd === 'snap' ? '/^--(hash|(hash-max-mb|rows-max-mb)=\d+|like=.+)$/' : '/^--volatile=.+$/', array_slice($argv, 4), PREG_GREP_INVERT))) {
    // "--rows-max-mb 20000" used to read as 1 MB, and a typo as "option not given": both end in a fingerprint that compares nothing
    fwrite(STDERR, 'unknown or malformed option: ' . implode(' ', $bad) . " (write --name=value)\n");
    exit(2);
} elseif ($cmd === 'snap' && isset($argv[3])) {
    try {
        snap(rtrim($argv[2], '/'), $argv[3], (bool)arg($argv, 'hash'), (int)arg($argv, 'hash-max-mb', '512'), (int)arg($argv, 'rows-max-mb', '0'), arg($argv, 'like'));
    } catch (Throwable $e) { // one line and a non-zero exit: the caller must never take a failed run for a fingerprint
        fwrite(STDERR, 'snapshot FAILED: ' . $e->getMessage() . "\n");
        exit(1);
    }
} elseif ($cmd === 'diff' && isset($argv[3])) {
    [$a, $b] = [json_decode((string)@file_get_contents($argv[2]), true), json_decode((string)@file_get_contents($argv[3]), true)];
    if (($a['meta']['format'] ?? null) !== FORMAT || ($b['meta']['format'] ?? null) !== FORMAT) {
        fwrite(STDERR, 'diff needs two snapshots written by this version of db-snapshot.php (format ' . FORMAT . "): take both again\n");
        exit(2);
    }
    $volatile = arg($argv, 'volatile');
    if ($volatile !== null && @preg_match($volatile, '') === false) {
        fwrite(STDERR, "--volatile needs a delimited regex, e.g. --volatile='/_log$/'\n");
        exit(2);
    }
    $lines = diff($a, $b, $volatile);
    echo implode("\n", $lines), $lines ? "\n" : '';
    $n = ['FAIL' => 0, 'WARN' => 0, 'INFO' => 0, 'TABLE' => 0];
    foreach ($lines as $l) {
        $n[strtok($l, ' ')]++;
    }
    echo "==== FAIL {$n['FAIL']}  WARN {$n['WARN']}  INFO {$n['INFO']}  ({$n['TABLE']} of your tables changed)\n";
    exit($n['FAIL'] ? 1 : 0);
} else {
    fwrite(STDERR, "usage: db-snapshot.php snap <magento-root> <out.json> [--hash] [--hash-max-mb=512] [--rows-max-mb=N] [--like=<before.json>]\n"
        . "       db-snapshot.php diff <before.json> <after.json> [--volatile=REGEX]\n       db-snapshot.php selftest\n");
    exit(2);
}
