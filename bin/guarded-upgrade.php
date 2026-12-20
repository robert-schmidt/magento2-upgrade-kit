#!/usr/bin/env php
<?php
/**
 * Guard around the database upgrade a container start script runs (setup:upgrade or a project variant of it).
 * Put it in front of the command, nothing else changes:
 *
 *   php guarded-upgrade.php <magento-root> -- php bin/magento setup:upgrade --keep-generated
 *   php guarded-upgrade.php classify <dry-run-installation.log> <fingerprint.json>   (rehearsal: verdict on a SQL log)
 *   php guarded-upgrade.php selftest
 *
 * UPGRADE_GUARD   off      (default, also when unset or empty) run the command as is; the exit code is the command's
 *                 warn     run all checks and log the verdict, change nothing else: the exit code is the command's and
 *                          the maintenance flag is removed again whatever the verdict
 *                 enforce  a FAIL leaves maintenance mode on and BLOCKS the container start: crons and queue
 *                          consumers must not start against a database nobody has looked at
 *                 Any other value (a typo) blocks before anything runs: it must not mean "unguarded".
 * UPGRADE_RETRY   any value. A failed or interrupted attempt is not repeated by a restart (no restart loop on a
 *                 half-migrated database): change this value to allow one more attempt. If the earlier attempt had
 *                 started the command, the new one is compared with the fingerprint taken before the FIRST attempt.
 * GUARD_REVIEWED  the current UPGRADE_RETRY value: "a person has looked at the database since the failed attempt"
 *                 (restored it, or read the diff and found it right). Only then does a new attempt start from a new
 *                 fingerprint. It stops matching at the next UPGRADE_RETRY, so it cannot be left on by mistake.
 * GUARD_CHARSET   block    (default) a charset/collation change on one of YOUR tables counts as "definition changed"
 *                 allow    accept it (2.4.8 converts every declared table from utf8mb3 to utf8mb4); the content hash
 *                          must still be identical. A MODIFY that also changes type, NULL or default is never "charset"
 * GUARD_VOLATILE  regex of your tables whose rows may legitimately change while the upgrade runs (queues, logs)
 * GUARD_STATE     directory for fingerprints and the log (default <root>/var/upgrade-guard). Put it on storage that
 *                 outlives the container: the fingerprint of a failed attempt is what the next attempt is compared with.
 * GUARD_DRY_RUN   option that makes the command print its SQL instead of running it (default --dry-run=1, '' = skip)
 * GUARD_CONFIG_IMPORT  block (default) | allow. Only for stock setup:upgrade, which ends with app:config:import even in a
 *                 dry run: when app/etc/config.php has scopes/themes/system that differ from the last import
 *                 (app:config:status exit 2), websites, stores and settings would be created, changed and DELETED
 *                 to match the file. block refuses before any change; a project command without the import
 *                 (templates/SetupUpgradeNoImport.php) is not checked
 * GUARD_ACCEPT    the code the guard prints next to a refused dry run (set it together with a new UPGRADE_RETRY):
 *                 accepts exactly those statements. What they do to the columns, indexes and keys they name is then a
 *                 WARN. Rows, content hashes, other objects of the same table and every other table stay enforced.
 * DB_PDO_NUMBERING 84 | 85: which PHP wrote env.php, when its driver_options keys are integers and this PHP is 8.5
 * GUARD_SNAP_ARGS options for the fingerprints (default "--hash"; on a large database e.g. "--hash --rows-max-mb=20000")
 *
 * Order: 1 lock (one upgrade at a time across all instances, MySQL GET_LOCK)   2 setup:db:status "up to date" -> done
 *        3 earlier failure with the same UPGRADE_RETRY -> block               4 fingerprint before (db-snapshot.php)
 *        5 dry run: DROP / CHANGE / RENAME, and a MODIFY that changes more than the charset, on your tables stops
 *          here, before any table definition or row has changed
 *        6 maintenance flag, the command, fingerprint after, diff              7 verdict, kept in the `flag` table
 * "Your tables" = declared under CUSTOM_PATHS or declared nowhere (see db-snapshot.php). Core tables are only listed.
 * The dry run is not free of side effects: Magento cleans the cache and re-creates the indexer (mview) triggers in it.
 */

require __DIR__ . '/db-snapshot.php'; // as a library: connect() (same TLS options as the application), diff(), PROTECTED_CLASSES

/**
 * What one "MODIFY COLUMN `c` <definition>" does, given the column as the fingerprint has it ([definition, charset]):
 * 'destructive' (type, NULL or default differs, or the column is unknown), 'charset' (only that), '' (nothing we track).
 * Magento runs DDL with a non-strict SQL_MODE: a shorter type truncates and NOT NULL rewrites NULLs, without an error.
 *
 * @return array{0: string, 1: string} class, reason
 */
function classifyModify(string $name, string $def, ?array $col, string $tableCollation): array
{
    if ($col === null) {
        return ['destructive', "`$name` is not in the fingerprint"];
    }
    $type = fn(string $t) => preg_replace(['/\s+/', '/\s*([(,])\s*/', '/\b(tinyint|smallint|mediumint|int|bigint)\(\d+\)/', '/^bool(ean)?\b/', '/^integer\b/'],
        [' ', '$1', '$1', 'tinyint', 'int'], strtolower(trim($t)));
    preg_match('/^([a-z]+(?:\s*\([^)]*\))?(?:\s+unsigned)?(?:\s+zerofill)?)/i', $def, $m);
    [$was, $tail] = array_pad(explode(' null=', $col[0], 2), 2, '');
    $new = $type($m[1] ?? '');
    if ($new !== $type($was)) {
        return ['destructive', "`$name` type $was => " . ($m[1] ?? '?')];
    }
    $null = preg_match('/\bNOT\s+NULL\b/i', $def) ? 'NO' : 'YES';
    if (!str_starts_with($tail, "$null ")) {
        return ['destructive', "`$name` null=" . strtok($tail, ' ') . " => null=$null"];
    }
    // default: absent = NULL. The fingerprint holds the bare value, followed by a space and EXTRA
    $d = preg_match('/\bDEFAULT\s+(\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"(?:[^"\\\\]|\\\\.)*"|\S+)/i', $def, $dm) ? $dm[1] : 'NULL';
    $d = in_array($d[0], ['"', "'"], true) ? stripslashes(substr($d, 1, -1)) : $d;
    $wasDefault = substr($tail, strlen("$null default="));
    $same = str_starts_with($wasDefault, "$d ") || str_starts_with(strtolower($wasDefault), strtolower($d) . '(') // CURRENT_TIMESTAMP(6)
        || (is_numeric($d) && is_numeric($n = strtok($wasDefault, ' ')) && (float)$d == (float)$n);
    if (!$same) {
        return ['destructive', "`$name` default " . rtrim($wasDefault) . " => $d"];
    }
    if ($col[1] === 'NULL/NULL') {
        return ['', ''];
    }
    [$cs, $coll] = explode('/', $col[1]);
    $to = [preg_match('/\bCHARACTER\s+SET\s+(\w+)/i', $def, $c) ? norm($c[1]) : null, preg_match('/\bCOLLATE\s+(\w+)/i', $def, $c) ? norm($c[1]) : null];
    if ($to === [null, null]) {
        $to[1] = $tableCollation; // no charset written: the column takes the table default
    }
    return ($to[0] !== null && $to[0] !== $cs) || ($to[1] !== null && $to[1] !== $coll) ? ['charset', ''] : ['', ''];
}

/**
 * Statements of a dry-run SQL log that touch your tables (or your columns on core tables), by what they do.
 * $tables: the `tables` of a db-snapshot.php fingerprint.
 * rebuild = an index dropped and added again under the same name, of the same kind, with the same columns (a
 * db_schema.xml that declares indexType="hash" on InnoDB does this on every run): slow on a big table, but the
 * definition does not change. A destructive statement ends with " -- why: ..." when a MODIFY is the reason.
 *
 * @return array{destructive: string[], charset: string[], rebuild: string[], additive: string[]}
 */
function classifySql(string $sqlLog, array $tables): array
{
    $r = ['destructive' => [], 'charset' => [], 'rebuild' => [], 'additive' => []];
    foreach (preg_split('/\n\s*\n/', $sqlLog) as $st) {
        $st = trim($st);
        if (!preg_match('/^(ALTER|DROP|CREATE|RENAME|TRUNCATE)\s+TABLE\s+(?:IF\s+(?:NOT\s+)?EXISTS\s+)?`?([A-Za-z0-9_$]+)`?/i', $st, $m)) {
            continue;
        }
        $t = $tables[$m[2]] ?? null;
        $own = $t && in_array($t['class'], PROTECTED_CLASSES, true);
        $mine = $t['custom_columns'] ?? [];
        if (!$own && !$mine) {
            continue;
        }
        $one = preg_replace('/\s+/', ' ', $st);
        if (strcasecmp($m[1], 'ALTER') !== 0) {
            $r[strcasecmp($m[1], 'CREATE') === 0 ? 'additive' : 'destructive'][] = $one;
            continue;
        }
        $rest = $one;
        foreach (preg_match_all('/\bDROP (?:INDEX|KEY) `([^`]+)`/i', $one, $d) ? $d[1] : [] as $ix) {
            $q = preg_quote($ix, '/');
            $add = "/,?\s*\bADD ((?:UNIQUE |FULLTEXT )?(?:INDEX|KEY)|CONSTRAINT) `$q` (UNIQUE KEY )?\(([^)]*)\)/i";
            if (preg_match($add, $one, $a)) {
                $kind = (stripos($a[1] . $a[2], 'UNIQUE') !== false ? 'UNIQUE ' : '') . (stripos($a[1], 'FULLTEXT') !== false ? 'FULLTEXT' : 'BTREE');
                if (($t['indexes'][$ix] ?? null) === $kind . '(' . str_replace(['`', ' '], '', $a[3]) . ')') {
                    $rest = preg_replace([$add, "/,?\s*\bDROP (?:INDEX|KEY) `$q`/i"], '', $rest);
                }
            }
        }
        $col = $own ? '`[^`]+`' : '`(?:' . implode('|', array_map('preg_quote', $mine)) . ')`';
        // string literals out of the way (a comment may hold commas and keywords), kept for the DEFAULT comparison
        $lits = [];
        $bare = preg_replace_callback('/\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"(?:[^"\\\\]|\\\\.)*"/', function ($l) use (&$lits) {
            $lits[] = $l[0];
            return "'\x01" . (count($lits) - 1) . "\x01'";
        }, $rest);
        $kinds = $why = [];
        preg_match_all("/\bMODIFY\s+COLUMN\s+($col)\s+(.*?)(?=,\s*(?:MODIFY|ADD|DROP|CHANGE|RENAME|DEFAULT\s+CHAR|DEFAULT\s+COLLATE|COMMENT\s*=|ENGINE\b)|$)/i", $bare, $mods, PREG_SET_ORDER);
        foreach ($mods as $mod) {
            $def = preg_replace_callback("/'\x01(\d+)\x01'/", fn($l) => $lits[(int)$l[1]], $mod[2]);
            [$k, $reason] = classifyModify(trim($mod[1], '`'), $def, $t['columns'][trim($mod[1], '`')] ?? null, (string)($t['collation'] ?? ''));
            $kinds[$k] = true;
            $reason !== '' && $why[] = $reason;
        }
        if (preg_match("/\b(?:DROP|CHANGE)\s+COLUMN\s+$col/i", $bare) || isset($kinds['destructive'])
            || ($own && preg_match('/\b(?:DROP\s+(?:FOREIGN\s+KEY|INDEX|KEY|PRIMARY\s+KEY|CONSTRAINT)|RENAME)\b/i', $bare))) {
            $r['destructive'][] = $one . ($why ? ' -- why: ' . implode('; ', $why) : '');
        } elseif (isset($kinds['charset']) || ($own && preg_match('/\b(CHARSET|CHARACTER\s+SET|COLLATE)\s*=/i', $bare))) {
            $r['charset'][] = $one;
        } elseif ($rest !== $one) {
            $r['rebuild'][] = $one;
        } elseif ($own) {
            $r['additive'][] = $one;
        }
    }
    return $r;
}

/**
 * GUARD_ACCEPT: a FAIL line of the diff becomes "WARN (accepted)" only when an accepted statement names that very
 * column, index or key (or drops the table / sets its charset). Rows, content and counters never do: data patches are
 * not in the dry-run log, so nobody has accepted what they did.
 */
function acceptLines(array $verdict, array $statements): array
{
    $ids = [];
    foreach ($statements as $s) {
        if (preg_match('/^(\w+)\s+TABLE\s+(?:IF\s+EXISTS\s+)?`?([A-Za-z0-9_$]+)`?(.*)$/is', $s, $m)) {
            preg_match_all('/`([^`]+)`/', $m[3], $n);
            $ids[$m[2]] = array_merge($ids[$m[2]] ?? [], $n[1], strcasecmp($m[1], 'DROP') === 0 ? ['<table>'] : [],
                preg_match('/\b(CHARSET|CHARACTER\s+SET|COLLATE)\b/i', $m[3]) ? ['<charset>'] : []);
        }
    }
    return preg_replace_callback('/^FAIL (([A-Za-z0-9_$]+)(?:\.([^:]+))?: (.*))$/', function ($m) use ($ids) {
        $names = $ids[$m[2]] ?? null;
        if ($names === null || preg_match('/^rows |content hash changed|AUTO_INCREMENT went down|not compared/', $m[4])) {
            return $m[0];
        }
        $ok = $m[3] !== '' ? in_array($m[3], $names, true)
            : (preg_match('/^(?:index|foreign key|check constraint) (\S+) /', $m[4], $o) ? in_array($o[1], $names, true)
            : (str_starts_with($m[4], 'table dropped') ? in_array('<table>', $names, true)
            : (str_starts_with($m[4], 'table collation') && in_array('<charset>', $names, true))));
        return $ok ? "WARN (accepted) $m[1]" : $m[0];
    }, $verdict);
}

/**
 * PID 1's stdout: in a container that is the log an operator without a shell can read (docker logs, the platform's log
 * stream). Through a shell redirect: PHP's own fopen() resolves /proc/1/fd/1 to "pipe:[n]" and fails with ENOENT.
 *
 * @return resource|null
 */
function pid1()
{
    return (@is_writable('/proc/1/fd/1') && @readlink('/proc/1/fd/1') !== @readlink('/proc/self/fd/1'))
        ? (@popen('exec cat > /proc/1/fd/1 2>/dev/null', 'w') ?: null) : null;
}

function selftest(): void
{
    $u = 'utf8mb3/utf8mb3_general_ci';
    $cols = ['a' => ['varchar(255) null=YES default=NULL ', $u], 'b' => ['text null=YES default=NULL ', $u], 'sku' => ['varchar(255) null=YES default=NULL ', $u],
        'qty' => ['decimal(12,4) null=NO default=0.0000 ', 'NULL/NULL'], 'n' => ['int unsigned null=NO default=0 ', 'NULL/NULL'],
        'code' => ['varchar(8) null=NO default=abc ', $u], 'at' => ['timestamp null=NO default=CURRENT_TIMESTAMP DEFAULT_GENERATED', 'NULL/NULL']];
    $tables = ['my_t' => ['class' => 'custom', 'collation' => 'utf8mb3_general_ci', 'columns' => $cols, 'indexes' => ['I_SKU' => 'BTREE(sku)', 'I_AB' => 'UNIQUE BTREE(a,b)']],
        'my_old' => ['class' => 'undeclared'], 'my_u' => ['class' => 'custom'], 'my_v' => ['class' => 'custom'],
        'core_t' => ['class' => 'core'], 'sales_order' => ['class' => 'core', 'collation' => 'utf8mb3_general_ci', 'custom_columns' => ['my_col'],
            'columns' => ['my_col' => ['varchar(64) null=YES default=NULL ', $u]], 'indexes' => ['I_MY' => 'BTREE(my_col)']]];
    $mb4 = 'CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci';
    $log = "ALTER TABLE `my_t` MODIFY COLUMN `a` varchar(255) $mb4 NULL  COMMENT \"a, DROP COLUMN `x`\", MODIFY COLUMN `b` text $mb4 NULL\n\n"
         . "ALTER TABLE `my_t` ADD COLUMN `c` int NULL\n\nDROP TABLE `my_old`\n\nALTER TABLE `core_t` DROP COLUMN `x`\n\n"
         . "ALTER TABLE `my_u`\n  DROP FOREIGN KEY `FK_1`,\n  ADD INDEX `I` (`a`)\n\nALTER TABLE `my_v` DEFAULT CHARSET='utf8mb4', DEFAULT COLLATE='utf8mb4_general_ci'\n\n"
         . "CREATE TABLE IF NOT EXISTS `my_new` (`id` int)\n\nINSERT INTO `my_t` VALUES (1)\n\n"
         . "ALTER TABLE `my_t` DROP INDEX `I_SKU`, ADD INDEX `I_SKU` (`sku`)\n\n"                           // same kind and columns: rebuild
         . "ALTER TABLE `my_t` DROP INDEX `I_AB`, ADD CONSTRAINT `I_AB` UNIQUE KEY (`a`)\n\n"                // other columns: destructive
         . "ALTER TABLE `my_t` DROP INDEX `I_SKU`, ADD INDEX `I_SKU` (`sku`), DEFAULT CHARSET='utf8mb3'\n\n" // rebuild + charset
         . "ALTER TABLE `sales_order` DROP INDEX `I_MY`, ADD INDEX `I_MY` (`my_col`), DROP COLUMN `core_col`\n\n" // not your column
         . "ALTER TABLE `sales_order` MODIFY COLUMN `my_col` varchar(64) $mb4 NULL\n\nALTER TABLE `sales_order` DROP COLUMN `my_col`\n\n"
         . "ALTER TABLE `my_t` DROP INDEX `I_SKU`, ADD CONSTRAINT `I_SKU` UNIQUE KEY (`sku`)\n\n"            // same columns, now UNIQUE: destructive
         . "ALTER TABLE `my_t` MODIFY COLUMN `sku` varchar(64) $mb4 NULL\n\n"                                // shorter: destructive, not charset
         . "ALTER TABLE `my_t` MODIFY COLUMN `a` varchar(255) $mb4 NOT NULL\n\n"                             // NULL -> NOT NULL
         . "ALTER TABLE `my_t` MODIFY COLUMN `qty` decimal(12,2) NOT NULL DEFAULT 0\n\n"                      // scale
         . "ALTER TABLE `my_t` MODIFY COLUMN `code` varchar(8) $mb4 NOT NULL DEFAULT \"xyz\"\n\n"             // default
         . "ALTER TABLE `sales_order` MODIFY COLUMN `my_col` varchar(32) $mb4 NULL\n\n"                       // your column on a core table, shorter
         . "ALTER TABLE `my_t` MODIFY COLUMN `qty` decimal(12,4) NOT NULL DEFAULT 0 COMMENT \"Qty\", MODIFY COLUMN `n` INT(10) UNSIGNED NOT NULL DEFAULT 0,"
         . " MODIFY COLUMN `at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP, MODIFY COLUMN `code` varchar(8) CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci NOT NULL DEFAULT \"abc\"";
    $r = classifySql($log, $tables);
    $in = fn(string $kind) => count($r[$kind]) . ': ' . implode(' | ', array_map(fn($x) => substr($x, 12, 34), $r[$kind]));
    check(classifySql('ALTER TABLE `my_t` DROP COLUMN `a`', $tables)['destructive'] !== [], 'own column dropped');
    check(count($r['destructive']) === 10 && str_starts_with($r['destructive'][0], 'DROP TABLE `my_old`') && str_contains($r['destructive'][1], 'my_u')
        && str_contains($r['destructive'][2], 'I_AB') && str_ends_with($r['destructive'][3], 'DROP COLUMN `my_col`') && str_contains($r['destructive'][4], 'UNIQUE KEY (`sku`)')
        && str_ends_with($r['destructive'][5], '-- why: `sku` type varchar(255) => varchar(64)') && str_ends_with($r['destructive'][6], '-- why: `a` null=YES => null=NO')
        && str_ends_with($r['destructive'][7], '-- why: `qty` type decimal(12,4) => decimal(12,2)') && str_ends_with($r['destructive'][8], '-- why: `code` default abc => xyz')
        && str_ends_with($r['destructive'][9], '-- why: `my_col` type varchar(64) => varchar(32)'), $in('destructive'));
    check(count($r['charset']) === 4 && str_contains($r['charset'][0], 'COMMENT "a, DROP COLUMN `x`"') && str_contains($r['charset'][1], 'my_v')
        && str_contains($r['charset'][2], "utf8mb3") && str_contains($r['charset'][3], 'sales_order'), $in('charset'));
    check(count($r["rebuild"]) === 2 && str_contains($r['rebuild'][1], 'sales_order'), $in('rebuild'));
    // a MODIFY that changes nothing the fingerprint tracks (a comment, an int display width) is not a definition change
    check(count($r['additive']) === 2 && $r['additive'][0] === 'ALTER TABLE `my_t` ADD COLUMN `c` int NULL' && str_contains($r['additive'][1], 'COMMENT "Qty"'), $in('additive'));
    check(array_filter(classifySql('', $tables)) === [], 'empty log');

    $lines = ['FAIL my_t.a: column dropped', 'FAIL my_t.b: column dropped', 'FAIL my_t: rows 9 => 0', 'FAIL my_t: content hash changed in column a',
        'FAIL my_t: index I_SKU dropped: BTREE(sku)', 'FAIL my_t: index I_AB dropped: UNIQUE BTREE(a,b)', 'FAIL my_t: AUTO_INCREMENT went down 9 => 1 (ids can be reused)',
        'FAIL my_v: table collation utf8mb3_general_ci => utf8mb4_general_ci', 'FAIL my_u: table dropped (custom)', 'FAIL my_old: table dropped (undeclared)',
        'FAIL trigger my_trigger: dropped', 'TABLE my_t (custom): STRUCTURE: column a dropped'];
    $got = acceptLines($lines, ['ALTER TABLE `my_t` DROP COLUMN `a`, DROP INDEX `I_SKU`', "ALTER TABLE `my_v` DEFAULT CHARSET='utf8mb4'", 'DROP TABLE `my_old`']);
    check(preg_grep('/^WARN \(accepted\) /', $got) === [0 => 'WARN (accepted) my_t.a: column dropped', 4 => 'WARN (accepted) my_t: index I_SKU dropped: BTREE(sku)',
        7 => 'WARN (accepted) my_v: table collation utf8mb3_general_ci => utf8mb4_general_ci', 9 => 'WARN (accepted) my_old: table dropped (undeclared)'],
        "GUARD_ACCEPT covers the named objects only:\n" . implode("\n", $got));
    echo "selftest ok\n";
}

if (($argv[1] ?? '') === 'selftest') { // check() from db-snapshot.php: assert() is compiled out on production php.ini
    selftest();
    exit(0);
}
if (($argv[1] ?? '') === 'classify') { // what the guard would say about a dry-run SQL log, given a fingerprint
    $c = classifySql((string)file_get_contents($argv[2]), json_decode((string)file_get_contents($argv[3]), true)['tables']);
    foreach ($c as $kind => $list) {
        echo implode('', array_map(fn($x) => strtoupper($kind) . ": $x\n", $list));
    }
    exit($c['destructive'] ? 1 : 0);
}
$sep = array_search('--', $argv, true);
$root = rtrim((string)($argv[1] ?? ''), '/');
$cmd = $sep ? array_slice($argv, $sep + 1) : [];
if (!$cmd || !is_file("$root/bin/magento")) {
    fwrite(STDERR, "usage: guarded-upgrade.php <magento-root> -- <upgrade command ...>\n"
        . "       guarded-upgrade.php classify <dry-run-installation.log> <fingerprint.json>   |   guarded-upgrade.php selftest\n");
    exit(64);
}
$line = implode(' ', array_map('escapeshellarg', $cmd));
$mode = strtolower(trim((string)getenv('UPGRADE_GUARD')));
if ($mode === '' || $mode === 'off') {
    // one line in the container log even when off: "no guard line" then always means "the upgrade command was not reached"
    $log = pid1() ?: STDOUT;
    @fwrite($log, '[upgrade-guard ' . gmdate('H:i:s') . "] UPGRADE_GUARD=off: running unguarded: $line\n");
    passthru($line, $rc);
    @fwrite($log, '[upgrade-guard ' . gmdate('H:i:s') . "] command exit $rc (unguarded)\n");
    exit($rc);
}
$typo = in_array($mode, ['warn', 'enforce'], true) ? null : $mode;
$mode = $typo === null ? $mode : 'enforce'; // "enforced", "on", "true": somebody wanted the guard. Never run unguarded on a typo

$state = getenv('GUARD_STATE') ?: "$root/var/upgrade-guard";
@mkdir($state, 0775, true);
$stamp = gmdate('Ymd-His');
$pid1 = pid1();
// every line also goes to PID 1's stdout: in a container that is the only output an operator without a shell can read
$out = function (string $msg) use ($state, $stamp, $pid1): void {
    $l = '[upgrade-guard ' . gmdate('H:i:s') . "] $msg\n";
    echo $l;
    @file_put_contents("$state/guard-$stamp.log", $l, FILE_APPEND);
    if ($pid1) {
        @fwrite($pid1, $l);
    }
};
$alive = null; // set once connected: keeps the guard's own session (it holds the lock) from idling out during a long command
$run = function (string $command, ?string $cwd = null, ?string &$seen = null) use ($out, &$alive): int {
    $p = proc_open("$command 2>&1", [1 => ['pipe', 'w']], $pipes, $cwd);
    $last = time();
    while (!feof($pipes[1])) {
        $r = [$pipes[1]];
        $w = $e = null;
        if (@stream_select($r, $w, $e, 30) && ($l = fgets($pipes[1])) !== false) {
            $out('  | ' . rtrim($l));
            $seen .= $l;
        }
        if ($alive && time() - $last >= 30) {
            $alive();
            $last = time();
        }
    }
    return proc_close($p);
};
$flagFile = "$root/var/.maintenance.flag";
$hadFlag = is_file($flagFile);
$touched = false; // true once the upgrade command has started, in this attempt or in the one this attempt continues
$dryNote = '';
$dryTables = 0; // table definitions the dry run itself changed (never yours: that case is a failure of its own)
$block = function (string $why) use ($out, $mode, $flagFile, &$touched, &$dryNote, &$dryTables): void {
    $when = $touched ? 'AFTER the upgrade command started (the database may be changed)'
                     : 'BEFORE any change (' . ($dryTables ? 'none of your table definitions' : 'no table definition')
                       . " and no row was changed: the previous image can start on this database$dryNote)";
    if ($mode !== 'enforce') {
        $out("WARN (not enforced), $when: $why");
        return;
    }
    @touch($flagFile);
    while (true) { // deliberate: nothing after the upgrade in the start script may run
        $out("BLOCKED $when, maintenance mode is on: $why");
        $out($touched
            ? 'to go on: restore the database, or read the diff and decide it is right; then set a new UPGRADE_RETRY and GUARD_REVIEWED to the same value. '
              . 'A new UPGRADE_RETRY alone repeats the upgrade and compares with the fingerprint taken before the first attempt. To start without the guard: UPGRADE_GUARD=off.'
            : 'to retry: change UPGRADE_RETRY and restart. To start without the guard: UPGRADE_GUARD=off. To roll back: deploy the previous image (no restore needed).');
        sleep(300);
    }
};
// warn mode only (enforce never returns from $block): when the checks cannot be made, the start is what it would have been
$bare = function (string $why) use ($out, $line): never {
    $out("warn mode: $why: running the command as the start script would, without the checks");
    passthru($line, $rc);
    $out("command exit $rc (unchecked)");
    exit($rc);
};
if ($typo !== null) {
    $block("UPGRADE_GUARD='$typo' is not one of off, warn, enforce: nothing was run");
}

try {
    [$pdo, $db, $prefix] = connect($root, false); // a plain session: the lock and the status row need it
} catch (Throwable $e) { // nothing has run yet. Typical on PHP 8.5: env.php driver_options with integer keys (DB_PDO_NUMBERING)
    $block('no database connection for the guard: ' . $e->getMessage());
    $bare('no database connection for the guard');
}
if (getenv('DB_HOST')) { // the fingerprints would be of DB_HOST/DB_NAME, the upgrade command changes the database of env.php
    $app = (is_file("$root/app/etc/env.php") ? require "$root/app/etc/env.php" : [])['db']['connection']['default'] ?? [];
    if (($app['host'] ?? '') !== getenv('DB_HOST') || ($app['dbname'] ?? '') !== $db) {
        $block('DB_HOST/DB_NAME (' . getenv('DB_HOST') . "/$db) is not the database of app/etc/env.php (" . ($app['host'] ?? '?') . '/' . ($app['dbname'] ?? '?')
            . '), which is the one the upgrade command changes: unset DB_HOST for the container start');
        $bare('the guard would look at another database');
    }
}
$one = fn(string $sql, array $p = []) => (function () use ($pdo, $sql, $p) {
    $s = $pdo->prepare($sql);
    $s->execute($p);
    return $s->fetchColumn();
})();
$token = (string)getenv('UPGRADE_RETRY');
$reviewed = $token !== '' && getenv('GUARD_REVIEWED') === $token;
/** read: the row, [] when there is none. write: false when it could not be written (said in the log) */
$status = function (?array $set = null) use ($pdo, $prefix, $one, $token, $out) {
    try { // the `flag` table is core Magento: one row, visible to every instance, survives the container
        if ($set === null) {
            return json_decode((string)$one("SELECT flag_data FROM `{$prefix}flag` WHERE flag_code='upgrade_guard'"), true) ?: [];
        }
        $d = json_encode($set + ['token' => $token, 'host' => gethostname(), 'at' => gmdate('c')]);
        $pdo->prepare("DELETE FROM `{$prefix}flag` WHERE flag_code='upgrade_guard'")->execute();
        $pdo->prepare("INSERT INTO `{$prefix}flag` (flag_code, state, flag_data) VALUES ('upgrade_guard', 0, ?)")->execute([$d]);
        return true;
    } catch (PDOException $e) {
        $out('!! guard state NOT ' . ($set === null ? 'read from' : 'written to') . ' the flag table (' . ($set['status'] ?? 'read') . '): ' . $e->getMessage());
        return $set === null ? [] : false;
    }
};

$lock = substr("upgrade_guard:$db", 0, 64);
if (!$one('SELECT GET_LOCK(?, 0)', [$lock])) {
    $out('another instance is running the upgrade: waiting for it');
    while (!$one('SELECT GET_LOCK(?, 60)', [$lock])) { // in steps: one long wait is an idle session
    }
}
$alive = function () use ($pdo, $out, &$alive): void {
    try {
        $pdo->query('SELECT 1');
    } catch (PDOException $e) { // ponytail: said once, no reconnect; the lock is gone with the session either way
        $out('!! the guard lost its database session, and the lock with it: ' . $e->getMessage());
        $alive = null;
    }
};
$st = $status();
if (!empty($st['own_flag'])) {
    $hadFlag = false; // the maintenance flag is a leftover of the guard's own earlier attempt, not somebody else's
}
$open = in_array($st['status'] ?? '', ['failed', 'running'], true);
$dirty = $open && !empty($st['touched']); // an earlier attempt started the command and did not end OK
$earlier = $open ? "the attempt of {$st['at']} on {$st['host']} " . ($st['status'] === 'running' ? 'was interrupted' : "failed: {$st['why']}") : '';
$volatile = getenv('GUARD_VOLATILE') ?: null;
$beforeFile = '';
$refused = false; // warn mode goes on after a refusal: the final verdict must not turn it into an OK
$fail = function (string $why) use ($status, $block, &$touched, &$hadFlag, &$refused, &$beforeFile): void {
    $refused = true;
    $status(['status' => 'failed', 'why' => $why, 'touched' => $touched, 'own_flag' => !$hadFlag, 'before' => $beforeFile]);
    $block($why);
};
$snap = fn(string $file, string $more = '') => $run(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/db-snapshot.php') . ' snap '
    . escapeshellarg($root) . ' ' . escapeshellarg($file) . ' ' . (getenv('GUARD_SNAP_ARGS') ?: '--hash') . " $more");
// a fingerprint that is missing, cut short, empty or of another format is no fingerprint: null
$load = function (string $file): ?array {
    $j = json_decode((string)@file_get_contents($file), true);
    return ($j['meta']['format'] ?? null) === FORMAT && !empty($j['tables']) && isset($j['triggers'], $j['routines']) ? $j : null;
};
/** fingerprint now and compare with $before: [FAIL lines, number of WARN lines] */
$judge = function (array $before, string $beforeFile, array $accepted) use ($snap, $load, $state, $stamp, &$volatile, $out): array {
    // --like: count and hash what the first fingerprint counted and hashed, whatever the upgrade did to the table sizes
    $after = $snap("$state/after-$stamp.json", '--like=' . escapeshellarg($beforeFile)) === 0 ? $load("$state/after-$stamp.json") : null;
    $verdict = $after ? diff($before, $after, $volatile) : ['FAIL could not take the fingerprint after the upgrade'];
    if (getenv('GUARD_CHARSET') !== 'allow') {
        $verdict = preg_replace('/^WARN (.*(?:charset|collation) .*=>.*)$/', 'FAIL $1', $verdict);
    }
    $verdict = acceptLines($verdict, $accepted); // after the charset rule: an accepted column may fail for either reason
    file_put_contents("$state/diff-$stamp.txt", implode("\n", $verdict) . "\n");
    foreach (preg_grep('/^(FAIL|WARN) /', $verdict) as $l) {
        $out($l);
    }
    $fails = preg_grep('/^FAIL /', $verdict);
    $warns = count(preg_grep('/^WARN /', $verdict));
    $cs = count(preg_grep('/(?:charset|collation) .*=>/', $fails)); // what GUARD_CHARSET=allow would accept: say so, hundreds of such lines hide the others
    $out(sprintf('diff: %d FAIL%s, %d WARN, %d INFO (%s)', count($fails), $cs ? " ($cs of them charset/collation only)" : '', $warns,
        count(preg_grep('/^INFO /', $verdict)), "$state/diff-$stamp.txt"));
    return [$fails, $warns];
};

$php = preg_match('/^php[\d.]*$/', basename($cmd[0])) ? $cmd[0] : PHP_BINARY;
$rc = $run(escapeshellarg($php) . ' bin/magento setup:db:status', $root, $said);
// exit 0 alone proves nothing: a CLI that cannot start (a die() in a class loader, a broken autoloader) also exits 0
$cliBroken = $rc === 0 && stripos((string)$said, 'up to date') === false;
if ($rc === 0 && !$cliBroken) {
    if ($dirty && !$reviewed) {
        // the earlier attempt started the command and did not end OK: "up to date" says nothing about your tables
        [$touched, $beforeFile] = [true, (string)($st['before'] ?? '')];
        $base = $load($beforeFile);
        if (!$base) {
            $fail("$earlier. The database is up to date now, but the fingerprint taken before that attempt is gone (GUARD_STATE must outlive the container): nothing to compare with");
            exit(0);
        }
        $out("setup:db:status: up to date. $earlier: comparing the database with the fingerprint taken before it ($beforeFile)");
        [$fails] = $judge($base, $beforeFile, []);
        if ($fails) {
            $fail(count($fails) . " protected definitions or contents differ from the fingerprint taken before the attempt of {$st['at']}");
            exit(0);
        }
    }
    if ($open) {
        if (!empty($st['own_flag'])) {
            @unlink($flagFile);
        }
        $status(['status' => 'ok', 'why' => 'up to date at start; ' . (!$dirty ? "the attempt of {$st['at']} had not started the command"
            : ($reviewed ? "GUARD_REVIEWED: a person has looked at the database since the attempt of {$st['at']}" : "compared with the fingerprint taken before the attempt of {$st['at']}"))]);
    }
    $out('setup:db:status: up to date, nothing to do');
    exit(0);
}
$out("setup:db:status exit $rc: " . ($cliBroken ? 'no verdict' : 'upgrade needed') . ". mode=$mode server=" . $one('SELECT @@version') . ' now=' . $one('SELECT NOW(6)')
    . ' (restore point: any time before this line)');
if ($open && ($st['token'] ?? '') === $token) { // not repeated by a restart
    $touched = $dirty;
    $block($earlier);
    $bare("$earlier (same UPGRADE_RETRY)");
}
$before = null;
if ($dirty && $reviewed) {
    $out("GUARD_REVIEWED matches: $earlier, and a person has looked at the database since: this attempt starts from a new fingerprint");
} elseif ($dirty) {
    // fix forward: whatever this attempt does, the verdict is about everything since the fingerprint of the first one
    [$touched, $beforeFile] = [true, (string)($st['before'] ?? '')];
    $before = $load($beforeFile);
    if (!$before) {
        $fail("$earlier, and the fingerprint taken before it is gone (GUARD_STATE must outlive the container): nothing to compare this attempt with");
        $bare('no fingerprint to compare with');
    }
    $out("$earlier. This attempt is compared with the fingerprint taken before that one ($beforeFile)");
}
$status(['status' => 'running', 'touched' => $touched, 'own_flag' => !empty($st['own_flag']), 'before' => $beforeFile]);
if ($cliBroken) {
    $fail('setup:db:status exited 0 without saying "up to date": bin/magento does not start (its output is above); nothing has been changed');
}
if ($volatile !== null && @preg_match($volatile, '') === false) {
    $fail("GUARD_VOLATILE '$volatile' is not a delimited regex (e.g. /_queue\$|_log\$/): nothing has been changed");
    $volatile = null; // warn mode goes on: every table is compared
}
if (!$before) {
    $beforeFile = "$state/before-$stamp.json";
    $before = $snap($beforeFile) === 0 ? $load($beforeFile) : null;
    if (!$before) {
        $beforeFile = '';
        $fail('could not take the fingerprint before the upgrade (output above): nothing has been changed');
        $bare('no fingerprint to compare with');
    }
}
$out(count(array_filter($before['tables'], fn($t) => in_array($t['class'], PROTECTED_CLASSES, true))) . ' of your tables (custom, declared nowhere, sequences), '
    . count(array_filter($before['tables'], fn($t) => !empty($t['custom_columns']))) . ' core tables with your columns, ' . count($before['tables']) . ' tables in total');

$accepted = []; // the statements the operator accepted with GUARD_ACCEPT
$dry = getenv('GUARD_DRY_RUN') === false ? '--dry-run=1' : getenv('GUARD_DRY_RUN');
// stock setup:upgrade ends with app:config:import, in a dry run too: with scopes/themes/system in app/etc/config.php the
// "dry" run itself creates, changes and deletes websites, stores and settings until the database matches the file
if (in_array('setup:upgrade', $cmd, true) && getenv('GUARD_CONFIG_IMPORT') !== 'allow'
    && $run(escapeshellarg($php) . ' bin/magento app:config:status', $root) === 2) {
    $fail('app/etc/config.php differs from what was last imported, and setup:upgrade imports it at its end, dry run included '
        . '(websites, stores, themes and settings are created, changed and deleted to match the file): nothing has been changed. '
        . 'Use an upgrade command without the import (templates/SetupUpgradeNoImport.php) or accept it: GUARD_CONFIG_IMPORT=allow and a new UPGRADE_RETRY');
    $dry = ''; // warn mode goes on: without the dry run, which would import
}
if ($dry !== '') {
    $triggers = function () use ($pdo): ?array {
        try {
            return $pdo->query("SELECT CONCAT(TRIGGER_NAME, ' ', MD5(ACTION_STATEMENT)) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()")->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException $e) {
            return null;
        }
    };
    // table definitions as information_schema has them (columns, collations): no table is read, so this is cheap.
    // Magento 2.4.8+ converts setup_module, session, cache, cache_tag and flag to utf8mb4 before it looks at --dry-run.
    $defs = function () use ($pdo): ?array {
        try {
            $d = [];
            foreach ($pdo->query("SELECT TABLE_NAME, CONCAT_WS('|', COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, IFNULL(COLUMN_DEFAULT, '~'), IFNULL(COLLATION_NAME, ''), EXTRA) "
                . 'FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION')->fetchAll(PDO::FETCH_NUM) as [$t, $c]) {
                $d[$t] = ($d[$t] ?? '') . "$c\n";
            }
            foreach ($pdo->query("SELECT TABLE_NAME, IFNULL(TABLE_COLLATION, '') FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()")->fetchAll(PDO::FETCH_NUM) as [$t, $c]) {
                $d[$t] = md5(($d[$t] ?? '') . $c);
            }
            return $d;
        } catch (PDOException $e) {
            return null;
        }
    };
    $out("dry run: $line $dry");
    [$t0, $trgWas, $defWas] = [time(), $triggers(), $defs()];
    $rc = $run("$line " . escapeshellarg($dry), $root);
    [$trgNow, $defNow] = [$triggers(), $defs()];
    $dryMine = [];
    if ($defWas !== null && $defNow !== null) {
        $chg = array_keys(array_diff_assoc($defNow, $defWas) + array_diff_assoc($defWas, $defNow));
        sort($chg);
        $dryMine = array_values(array_filter($chg, fn($t) => isset($before['tables'][$t])
            && (in_array($before['tables'][$t]['class'], PROTECTED_CLASSES, true) || !empty($before['tables'][$t]['custom_columns']))));
        if ($dryTables = count($chg) - count($dryMine)) {
            $names = array_values(array_diff($chg, $dryMine));
            $names = implode(', ', array_slice($names, 0, 8)) . (count($names) > 8 ? ', ...' : '');
            $dryNote = "; the dry run did change $dryTables table definitions that are not yours: $names";
            $out("note: the dry run changed $dryTables table definitions that are not yours ($names): Magento's installer and upgrade command change some core tables before they look at --dry-run");
        }
    } else {
        $out('note: table definitions could not be read around the dry run: what the dry run itself changed is not known');
    }
    if ($trgWas !== null && $trgNow !== null && ($n = count(array_diff($trgWas, $trgNow)) + count(array_diff($trgNow, $trgWas)))) {
        // Magento's upgrade command cleans up and re-creates the indexer (mview) triggers before it looks at --dry-run
        $dryNote .= "; the dry run did re-create indexer triggers from this image's code, $n trigger definitions differ from before";
        $out("note: the dry run changed triggers ($n definitions differ from before it): Magento re-creates the indexer (mview) triggers in a dry run too");
    }
    clearstatcache();
    $fresh = (int)@filemtime("$root/var/log/dry-run-installation.log") >= $t0 - 300;
    if ($rc === 0 && !$fresh) {
        // Magento creates this file anew in every dry run, also when there is nothing to change
        $fail('the dry run exited 0 but did not write var/log/dry-run-installation.log: the command did not really run (its output is above); nothing has been changed');
    }
    $c = classifySql($fresh ? (string)@file_get_contents("$root/var/log/dry-run-installation.log") : '', $before['tables']);
    @copy("$root/var/log/dry-run-installation.log", "$state/dry-run-$stamp.sql");
    foreach ($c as $kind => $list) {
        foreach ($list as $s) {
            $out(strtoupper($kind) . ': ' . (strlen($s) > 400 ? substr($s, 0, 300) . ' ... ' . substr($s, -90) : $s));
        }
    }
    $bad = array_merge($c['destructive'], getenv('GUARD_CHARSET') === 'allow' ? [] : $c['charset']);
    $code = substr(sha1(implode("\n", $bad)), 0, 10);
    if ($dryMine) { // never seen; if it happens the database is no longer what the previous image left
        $touched = true;
        $fail('the dry run itself changed the definition of ' . count($dryMine) . ' of your tables (' . implode(', ', array_slice($dryMine, 0, 20))
            . "): compare with the fingerprint $beforeFile");
    } elseif ($rc !== 0) {
        $fail("the dry run failed with exit $rc: " . ($dryTables ? 'none of your tables has been changed' : 'nothing has been changed'));
    } elseif ($bad && getenv('GUARD_ACCEPT') !== $code) {
        $fail('the upgrade would change ' . count($bad) . ' of your table definitions (' . count($c['destructive']) . ' DESTRUCTIVE, ' . (count($bad) - count($c['destructive']))
            . " CHARSET statements above, full SQL in $state/dry-run-$stamp.sql): " . ($dryTables ? 'none of your tables has been changed' : 'nothing has been changed')
            . ". To accept exactly these statements: GUARD_ACCEPT=$code and a new UPGRADE_RETRY");
    } elseif ($bad) {
        $accepted = $bad;
        $out('GUARD_ACCEPT matches: ' . count($bad) . ' statements accepted by the operator. What they do to the objects they name becomes a WARN; rows and content stay enforced');
    }
}

@touch($flagFile);
$touched = true;
$status(['status' => 'running', 'touched' => true, 'own_flag' => !$hadFlag, 'before' => $beforeFile]);
$out("maintenance flag set; running: $line");
$t = microtime(true);
$rc = $run($line, $root);
$out(sprintf('command exit %d after %.0f s', $rc, microtime(true) - $t));
try {
    if ($alive && !$one('SELECT IS_USED_LOCK(?) <=> CONNECTION_ID()', [$lock])) {
        $out('!! the guard no longer holds its lock: another instance may have run the upgrade at the same time');
    }
} catch (PDOException $e) {
    $out('!! the guard lost its database session during the command: ' . $e->getMessage());
}
[$fails, $warns] = $judge($before, $beforeFile, $accepted);
if ($rc !== 0 || $fails || $refused) {
    if ($rc !== 0 || $fails) {
        $fail($rc !== 0 ? "the upgrade command failed with exit $rc" : count($fails) . ' protected definitions or contents changed');
    } else { // refused before the run, then ran with a clean diff: a final state, or a later enforce start reads "interrupted"
        $status(['status' => 'warned', 'why' => 'warn mode: a check before the run refused (see the log); the command ran, the diff is clean', 'touched' => true, 'before' => $beforeFile]);
    }
    $out('NOT OK (warn mode: the start goes on' . ($rc !== 0 ? ", the start script gets exit $rc and a restart runs the command again, unchecked" : '') . '): see the WARN lines above');
    if (!$hadFlag) { // warn mode only (enforce never returns from $fail): observe, leave the start as it would have been
        @unlink($flagFile);
    }
    exit($rc);
}
if ($status(['status' => 'ok', 'before' => $beforeFile]) === false) {
    $out('!! the verdict below is not recorded: the next start reads this attempt as interrupted. Then set a new UPGRADE_RETRY and GUARD_REVIEWED to the same value');
}
if (!$hadFlag) {
    @unlink($flagFile);
}
$out('OK: upgrade done, no protected definition or content changed' . ($warns ? " beyond the $warns WARN lines above" : '')
    . ($hadFlag ? ' (maintenance flag was already set before: left on)' : ', maintenance flag removed'));
exit(0);
