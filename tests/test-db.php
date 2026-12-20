<?php
/**
 * Regression checks for the DB tools and the lint helpers. No database, network or docker needed.
 *   php tests/test-db.php
 * - bin/db-snapshot.php: selftest, CLI diff on snapshots taken from MySQL 8.0/8.4 (fixtures/db/snap-*.json), required
 *   as a function library
 * - sql/preflight-mysql84.sql: statement count, numbered headers with a 'why', first column = check number
 * - bin/lint-fix.php on a fixed lint output, bin/lint.sh with the running PHP (symlinked paths, empty paths, no PHP)
 *
 * The snap-*.json fixtures are real snapshots (--hash) of a synthetic schema on throwaway MySQL 8.0 / 8.4
 * containers: snap-upgrade-* before and after an in-place 8.0 -> 8.4 upgrade, snap-conversion-* before and after
 * utf8mb4 conversions, dropped index/check/partitioning/triggers, a changed value, a lost sequence row and an added
 * column (acme_frontend_action.is_active).
 */
$kit = dirname(__DIR__);
$fx = __DIR__ . '/fixtures/db';
$php = escapeshellarg(PHP_BINARY);
$failures = 0;

function ok(bool $cond, string $what): void
{
    global $failures;
    echo ($cond ? 'ok   ' : 'FAIL ') . $what . "\n";
    $failures += $cond ? 0 : 1;
}

/** @return array{0: int, 1: string} exit code, stdout (+stderr when $err) */
function run(string $cmd, bool $err = false): array
{
    exec($cmd . ($err ? ' 2>&1' : ' 2>/dev/null'), $out, $rc);
    return [$rc, implode("\n", $out)];
}

// ---- db-snapshot.php
$snap = "$php " . escapeshellarg("$kit/bin/db-snapshot.php");
[$rc, $out] = run("$snap selftest", true);
ok($rc === 0 && $out === 'selftest ok', "db-snapshot selftest ($out)");

[$rc, $out] = run("$snap diff $fx/snap-conversion-before.json $fx/snap-conversion-after.json");
// exec() drops the trailing blank of a column definition without EXTRA ("default=1 "): compare lines right-trimmed
ok($rc === 1 && $out === implode("\n", array_map('rtrim', file("$fx/diff-conversion-expected.txt", FILE_IGNORE_NEW_LINES))),
    'diff: utf8mb4 conversion, rename, lost index/check/partitioning, sequence, hash, triggers, added column (exit 1)');
foreach (['TABLE acme_code (custom Acme/Core): charset/collation only:', 'INFO acme_wide: index ACME_WIDE_ABCD renamed to ACME_WIDE_A_B_C_D',
          'FAIL acme_compact: index ACME_COMPACT_NAME dropped', 'FAIL sequence_order_1: AUTO_INCREMENT went down 4 => 3',
          'INFO store.code: charset', 'TABLE legacy_undeclared (custom packages/legacy): DATA: content hash changed in column v',
          'WARN acme_frontend_action.is_active: column added: smallint null=NO default=1',
          'TABLE acme_frontend_action (custom Acme/Core): STRUCTURE: column is_active added'] as $line) {
    ok(str_contains($out, $line), "diff has: $line");
}
// a release that adds a column to one of your tables is not a content change of its other columns
ok(!str_contains($out, 'FAIL acme_frontend_action') && !str_contains($out, 'acme_frontend_action (custom Acme/Core): STRUCTURE: column is_active added | DATA'),
    'diff: added column on a protected table is WARN, the content hash of the other columns still matches');
[$rc, $out] = run("$snap diff $fx/snap-conversion-before.json $fx/snap-conversion-after.json --volatile='/^(legacy_undeclared|sequence_order_1)$/'");
ok($rc === 1 && !str_contains($out, 'content hash') && !str_contains($out, 'FAIL sequence_order_1'), 'diff --volatile skips rows/hash/AUTO_INCREMENT');
[$rc, $out] = run("$snap diff $fx/snap-upgrade-80.json $fx/snap-upgrade-84.json");
ok($rc === 0 && $out === '==== FAIL 0  WARN 0  INFO 0  (0 of your tables changed)', 'diff: in-place MySQL 8.0 -> 8.4 upgrade is clean');
$old = tempnam(sys_get_temp_dir(), 'snap');
file_put_contents($old, json_encode(['meta' => ['format' => 2, 'taken' => 'x'], 'tables' => [], 'triggers' => [], 'routines' => []]));
[$rc] = run("$snap diff $old $fx/snap-upgrade-84.json");
ok($rc === 2, 'diff refuses a snapshot of another format (format 2: one hash per table) (exit 2)');
unlink($old);
[$rc] = run("$snap");
ok($rc === 2, 'usage (exit 2)');
// required as a library (bin/guarded-upgrade.php does): runs nothing, and its function names do not clash with the caller's
$lib = '$argv = [__FILE__]; function classify() {} function selftest() {} require ' . var_export("$kit/bin/db-snapshot.php", true)
     . '; echo function_exists("diff") && function_exists("connect") && function_exists("schemaSets") ? "lib ok" : "missing";';
[$rc, $out] = run("$php -r " . escapeshellarg($lib), true);
ok($rc === 0 && $out === 'lib ok', "db-snapshot.php required as a library ($out)");

// ---- preflight-mysql84.sql
$sql = (string)file_get_contents("$kit/sql/preflight-mysql84.sql");
$stmts = [];
$cur = '';
for ($i = 0, $n = strlen($sql); $i < $n; $i++) {  // split on ';' outside comments and quotes
    $ch = $sql[$i];
    if ($ch === '-' && substr($sql, $i, 3) === '-- ') {
        $i = ($e = strpos($sql, "\n", $i)) === false ? $n : $e;
        $cur .= "\n";
        continue;
    }
    if ($ch === "'" || $ch === '"' || $ch === '`') {
        $j = $i + 1;
        while ($j < $n && !($sql[$j] === $ch && ($sql[$j + 1] ?? '') !== $ch)) {
            $j += $sql[$j] === $ch ? 2 : 1;
        }
        $cur .= substr($sql, $i, $j - $i + 1);
        $i = $j;
        continue;
    }
    if ($ch === ';') {
        $stmts[] = trim($cur);
        $cur = '';
        continue;
    }
    $cur .= $ch;
}
ok(trim($cur) === '', 'preflight: last statement is terminated');
ok(count($stmts) === 30, 'preflight: 30 statements (' . count($stmts) . ')');
preg_match_all('/^-- (\d+)\. .+(?:\n--  .*)*/m', $sql, $m);
$nums = array_map('intval', $m[1]);
ok($nums === range(1, 16), 'preflight: headers numbered 1..16 (' . implode(',', $nums) . ')');
ok(count(array_filter($m[0], fn($h) => (bool)preg_match('/\n--\s+why: /', $h))) === 16, "preflight: every header has a 'why:' line");
$firstCols = [];
foreach ($stmts as $s) {
    if (preg_match('/^SELECT\b/i', $s)) {
        ok((bool)preg_match("/^SELECT '(\\d+) [a-z0-9-]+'/", $s, $c), 'preflight: first column is the check number: ' . substr($s, 0, 40));
        $firstCols[] = (int)($c[1] ?? 0);
    }
    if (preg_match("/^SET @s = /", $s) && preg_match_all("/'SELECT ''(\\d+) [a-z0-9-]+''/", $s, $c)) {
        array_push($firstCols, ...array_map('intval', $c[1]));
    }
}
ok(array_values(array_unique($firstCols)) === range(1, 16), 'preflight: every check prints rows tagged with its number');
ok(!preg_match('/\b(INSERT|UPDATE|DELETE|REPLACE|ALTER|CREATE|DROP|TRUNCATE|GRANT|RENAME)\b\s+(INTO|TABLE|FROM|USER|IGNORE|\w+\s)/i',
    implode("\n", $stmts)), 'preflight: read-only (no DML/DDL)');

// ---- lint-fix.php on fixture lint output
$tmp = sys_get_temp_dir() . '/kit-test-db-' . getmypid();
mkdir("$tmp/src", 0777, true);
foreach (glob("$fx/lint/*.php") as $f) {
    copy($f, "$tmp/src/" . basename($f));
}
[$rc, $out] = run("$php " . escapeshellarg("$kit/bin/lint-fix.php") . " $fx/lint/lint.txt $tmp/src", true);
ok($rc === 1 && str_contains($out, 'lint-driven fixes applied: 17'), 'lint-fix: 17 fixes, exit 1 for the manual:/missing: lines');
ok(file_get_contents("$tmp/src/Nullable.php") === file_get_contents("$fx/lint/Nullable.expected.php") && str_contains($out, "manual: $tmp/src/Nullable.php:8 \$i")
    && str_contains($out, 'in vendor/ left alone: 1'), 'lint-fix: implicit nullable -> ?Type / A|B|null; intersection stays manual; vendor/ left alone');
ok(file_get_contents("$tmp/src/Params.php") === file_get_contents("$fx/lint/Params.expected.php"), 'lint-fix: optional-before-required (one line, multi-line on 8.5)');
ok(file_get_contents("$tmp/src/Params2.php") === file_get_contents("$fx/lint/Params2.expected.php"),
    'lint-fix: multi-line signature reported on its first line (8.3/8.4); what the lint after an edit shows (one()) is fixed too');
ok(file_get_contents("$tmp/src/Nullable2.php") === file_get_contents("$fx/lint/Nullable2.expected.php"),
    'lint-fix: ?Type $x = null before a required parameter -> ?Type $x in the same run; only the parameter of that exact name; '
    . 'a method and a closure of one line; a closure with use(...) reported on its use line (8.4)');
$refused = ['4 $x (implicit', '7 $entity (implicit', '12 $item (implicit', '15 $z (after the edit'];
ok(file_get_contents("$tmp/src/Refused.php") === file_get_contents("$fx/lint/Refused.php")
    && count(array_filter($refused, fn($r) => str_contains($out, "manual: $tmp/src/Refused.php:$r"))) === 4,
    'lint-fix: DNF type, union wrapped over lines, a refused parameter (not a later one of that name) stay manual; an edit that does not lint is put back');
ok(file_get_contents("$tmp/src/Cmd.php") === file_get_contents("$fx/lint/Cmd.expected.php"), 'lint-fix: bare return in execute(): int -> return 1');
ok(file_get_contents("$tmp/src/Flag.php") === file_get_contents("$fx/lint/Flag.php") && str_contains($out, 'manual: ' . "$tmp/src/Flag.php:7"),
    'lint-fix: bare return in a bool method stays manual (PHP 8.3 wording)');
ok(file_get_contents("$tmp/src/Closure.php") === file_get_contents("$fx/lint/Closure.expected.php"),
    'lint-fix: closure before the bare return in execute(): int -> return 1 (enclosing function found by brace nesting)');
ok(file_get_contents("$tmp/src/IsEnabled.php") === file_get_contents("$fx/lint/IsEnabled.php") && str_contains($out, "manual: $tmp/src/IsEnabled.php:14"),
    'lint-fix: bare return in a bool method after an inner closure declared : int stays manual');
ok(str_contains($out, "missing: $tmp/src/Missing.php"), 'lint-fix: missing file reported');
foreach (['Params', 'Params2', 'Cmd', 'Closure', 'Nullable2'] as $f) {
    [$rc, $o] = run("$php -d error_reporting=E_ALL -d display_errors=stderr -l " . escapeshellarg("$tmp/src/$f.php"), true);
    ok($rc === 0 && !preg_match('/Deprecated|Fatal/', $o), "lint-fix: $f.php lints clean on PHP " . PHP_VERSION);
}

// ---- lint.sh with the running PHP: symlinked CUSTOM_PATHS entry is followed, empty paths and missing PHP fail clearly
$ver = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
mkdir("$tmp/root/app/code/Acme", 0777, true);
mkdir("$tmp/root/packages/real", 0777, true);
mkdir("$tmp/root/vendor/acme", 0777, true);
copy("$fx/lint/Params.php", "$tmp/root/app/code/Acme/Params.php");
file_put_contents("$tmp/root/packages/real/Opt.php", "<?php\nfunction opt(\$a = null, \$b) {}\n");
symlink('../../packages/real', "$tmp/root/vendor/acme/linked");
$env = 'env -u KIT_ENV_FILE MAGENTO_ROOT=' . escapeshellarg("$tmp/root");
$lint = 'bash ' . escapeshellarg("$kit/bin/lint.sh");
[$rc, $o] = run("$env CUSTOM_PATHS='app/code vendor/acme/linked nope' PHP_BIN_" . str_replace('.', '', $ver) . "=$php $lint $ver $tmp/lint.txt", true);
$lintOut = (string)@file_get_contents("$tmp/lint.txt");
ok($rc === 0 && str_contains($lintOut, 'Params.php on line 5') && str_contains($lintOut, 'vendor/acme/linked/Opt.php on line 2'),
    "lint.sh $ver: lints CUSTOM_PATHS incl. a symlinked package" . ($rc ? " ($o)" : ''));
[$rc, $o] = run("$php " . escapeshellarg("$kit/bin/lint-fix.php") . " $tmp/lint.txt $tmp/root", true);
ok(file_get_contents("$tmp/root/app/code/Acme/Params.php") === file_get_contents("$fx/lint/Params.expected.php"),
    "lint-fix on this PHP's ($ver) own lint output, line numbers as $ver reports them");
// a CUSTOM_PATHS dir whose packages are symlinks (composer path repositories): relative and absolute, followed at any depth
mkdir("$tmp/outside/pkg", 0777, true);
file_put_contents("$tmp/outside/pkg/Abs.php", "<?php\nfunction abs2(\$a = null, \$b) {}\n");
file_put_contents("$tmp/root/packages/real/Opt2.php", "<?php\nfunction opt2(\$a = null, \$b) {}\n"); // Opt.php is fixed above
symlink("$tmp/outside/pkg", "$tmp/root/vendor/acme/abs");
[$rc, $o] = run("$env CUSTOM_PATHS='app/code vendor/acme' PHP_BIN_" . str_replace('.', '', $ver) . "=$php $lint $ver $tmp/lint4.txt", true);
$lintOut = (string)@file_get_contents("$tmp/lint4.txt");
ok($rc === 0 && str_contains($lintOut, 'vendor/acme/linked/Opt2.php on line 2') && str_contains($lintOut, 'vendor/acme/abs/Abs.php on line 2'),
    "lint.sh $ver: follows path-repository symlinks below a CUSTOM_PATHS dir" . ($rc ? " ($o)" : ''));
[$rc, $o] = run("$env CUSTOM_PATHS='nope' $lint $ver $tmp/lint2.txt", true);
ok($rc === 1 && str_contains($o, 'nothing to lint'), 'lint.sh: no existing CUSTOM_PATHS -> clear error, exit 1');
[$rc] = run('env PATH=/usr/bin:/bin sh -c "command -v docker"');
if ($rc !== 0) {
    [$rc, $o] = run("$env PATH=/usr/bin:/bin CUSTOM_PATHS=app/code $lint 9.9 $tmp/lint3.txt", true);
    ok($rc === 3 && str_contains($o, 'no PHP 9.9 to lint with'), 'lint.sh: no PHP binary and no docker -> clear error, exit 3');
}
exec('rm -rf ' . escapeshellarg($tmp));

echo $failures ? "test-db: $failures FAILED\n" : "test-db: all passed\n";
exit($failures ? 1 : 0);
