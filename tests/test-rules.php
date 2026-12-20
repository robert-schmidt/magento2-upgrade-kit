<?php
/**
 * Regression test for rules/m248.php and rules/m249.php. Runs bin/scan.php as a subprocess on a temp copy of
 * tests/fixtures/rules/tree (scan.php skips paths containing /tests/), first report-only, then with --fix the way
 * steps 20/30 run it, then --fix again (must change nothing).
 *   php tests/test-rules.php        exit 0 = pass
 */
$kit = dirname(__DIR__);
$fx = __DIR__ . '/fixtures/rules';
$fail = 0;
$check = function (bool $ok, string $msg) use (&$fail): void {
    if (!$ok) { $fail++; fwrite(STDERR, "FAIL $msg\n"); }
};

// The rules under test and their levels: their hits must match $expected exactly (anything else is a must-not-hit).
$levels = ['m248.monolog.write-array' => 'fatal', 'm248.monolog.typed-property' => 'fatal', 'm248.monolog.processor-invoke' => 'fatal',
    'm248.monolog.plugin-record-param' => 'fatal', 'm248.monolog.record-custom-key' => 'behavior', 'm248.monolog.record-write' => 'fatal', 'm248.db.set-names-utf8' => 'behavior',
    'm249.symfony.isEnabled-bool' => 'fatal', 'm249.symfony.isEnabled-indirect' => 'fatal', 'm249.zend-cache' => 'review',
    'm249.cache-backend' => 'review', 'm249.cache-backend-class' => 'behavior', 'm249.redis-database' => 'behavior',
    'm249.redis-flush-keys' => 'behavior', 'm249.pdo-attr-int' => 'behavior'];
$owned = array_keys($levels);
$autofix = ['m248.monolog.write-array', 'm248.monolog.typed-property', 'm248.monolog.processor-invoke',
    'm248.monolog.plugin-record-param', 'm248.monolog.record-custom-key', 'm248.monolog.record-write', 'm249.symfony.isEnabled-bool']; // every other rule above is report-only
foreach (['m248', 'm249'] as $file) {
    foreach ((function ($f) { return require $f; })("$kit/rules/$file.php") as $r) {
        if (!isset($levels[$r['id']])) continue;
        $check(($r['level'] ?? 'review') === $levels[$r['id']], "level of {$r['id']} is not {$levels[$r['id']]}");
        $check(isset($r['fix']) === in_array($r['id'], $autofix, true), "{$r['id']}: only " . implode(', ', $autofix) . ' may have a fix');
    }
}
$expected = [
    'app/code/Acme/Cache/Model/CacheInspector.php' => ['m249.cache-backend' => [19, 20], 'm249.redis-database' => [14],
        'm249.redis-flush-keys' => [24, 25, 26], 'm249.zend-cache' => [22, 23, 27]],
    'app/code/Acme/Cache/etc/di.xml' => ['m249.cache-backend' => [3], 'm249.cache-backend-class' => [8], 'm249.zend-cache' => [16]],
    'app/code/Acme/CacheExt/etc/di.xml' => ['m249.redis-database' => [10]],
    'app/code/Acme/Cli/Console/BracelessIf.php' => ['m249.symfony.isEnabled-bool' => [11]],
    'app/code/Acme/Cli/Console/DirectAlias.php' => ['m249.symfony.isEnabled-bool' => [14]],
    'app/code/Acme/Cli/Console/DirectFalse.php' => ['m249.symfony.isEnabled-bool' => [17]],
    'app/code/Acme/Cli/Console/DirectFqcn.php' => ['m249.symfony.isEnabled-bool' => [16]],
    'app/code/Acme/Cli/Console/Fallthrough.php' => ['m249.symfony.isEnabled-bool' => [9]],
    'app/code/Acme/Cli/Console/Indirect.php' => ['m249.symfony.isEnabled-indirect' => [9]],
    'app/code/Acme/Cli/Console/SameNamespace.php' => ['m249.symfony.isEnabled-indirect' => [7]],
    'app/code/Acme/Cli/Console/TryCatch.php' => ['m249.symfony.isEnabled-bool' => [9]],
    'app/code/Acme/Db/Model/Connector.php' => ['m248.db.set-names-utf8' => [9], 'm249.pdo-attr-int' => [9, 10]],
    'app/code/Acme/Log/Logger/BaseAlias.php' => ['m248.monolog.write-array' => [11]],
    'app/code/Acme/Log/Logger/FqcnProcessing.php' => ['m248.monolog.write-array' => [8]],
    'app/code/Acme/Log/Logger/LevelConst.php' => ['m248.monolog.typed-property' => [6, 7]],
    'app/code/Acme/Log/Logger/StreamChild.php' => ['m248.monolog.write-array' => [10]],
    'app/code/Acme/Log/Plugin/HandlerPlugin.php' => ['m248.monolog.plugin-record-param' => [6], // custom-key: not before the file names LogRecord (after the fix of line 6)
        'm248.monolog.record-write' => [8, 9, 10, 11, 12, 13, 14, 22, 23]],
    'app/code/Acme/Log/Processor/Guid.php' => ['m248.monolog.processor-invoke' => [8]],
    'app/code/Acme/Log/Logger/TypedProps.php' => ['m248.monolog.typed-property' => [10, 11, 12, 14]],
    'app/etc/env.php' => ['m248.db.set-names-utf8' => [9], 'm249.cache-backend-class' => [21, 34],
        'm249.pdo-attr-int' => [12], 'm249.redis-database' => [33, 43]],
    'deploy/render-env.sh' => ['m248.db.set-names-utf8' => [12], 'm249.cache-backend-class' => [17, 32, 33],
        'm249.pdo-attr-int' => [13, 13], 'm249.redis-database' => [18, 38], 'm249.redis-flush-keys' => [4, 40, 41]],
    'deploy/make-env.php' => ['m249.cache-backend-class' => [3]],
];
ksort($expected); // same order as scan() returns
foreach ($expected as &$byRule) { ksort($byRule); foreach ($byRule as &$lines) sort($lines); }
unset($byRule, $lines);
// After --fix the report-only hits stay; the autofixed ones go. DirectFqcn's isEnabled() returns a config value
// (no provably-bool body), and Fallthrough/TryCatch/BracelessIf can run off the end (null), so they are not
// rewritten and stay listed. DocMention only names a Monolog handler in a docblock: its write(array) stays.
$expectedAfterFix = $expected;
foreach (['Cli/Console/DirectAlias', 'Cli/Console/DirectFalse', 'Log/Logger/BaseAlias', 'Log/Logger/FqcnProcessing', 'Log/Logger/StreamChild'] as $c) {
    unset($expectedAfterFix["app/code/Acme/$c.php"]);
}
// typed-property: a default that does not map 1:1 (a constant, none at all) is left for a person and stays listed
$expectedAfterFix['app/code/Acme/Log/Logger/LevelConst.php'] = ['m248.monolog.typed-property' => [7]];
$expectedAfterFix['app/code/Acme/Log/Logger/TypedProps.php'] = ['m248.monolog.typed-property' => [14]];
// record rules: only inside a function that declares "LogRecord $record" (beforeSave on lines 22-23 does not), and a write
// only as a plain statement on message/context/channel/datetime: level (12), a value with ";" (13) and an assignment
// inside an expression (14) stay for a person
unset($expectedAfterFix['app/code/Acme/Log/Processor/Guid.php']);
$expectedAfterFix['app/code/Acme/Log/Plugin/HandlerPlugin.php'] = ['m248.monolog.record-custom-key' => [22], 'm248.monolog.record-write' => [12, 13, 14, 22, 23]];

function copyTree(string $src): string
{
    $dst = sys_get_temp_dir() . '/kit-rules-' . getmypid() . '-' . bin2hex(random_bytes(3));
    mkdir($dst, 0777, true);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $f) {
        $to = $dst . '/' . substr($f->getPathname(), strlen($src) + 1);
        $f->isDir() ? mkdir($to) : copy($f->getPathname(), $to);
    }
    return $dst;
}

function rmTree(string $dir): void
{
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    rmdir($dir);
}

/** Runs scan.php; returns [relative file => [rule => [lines]]] for the owned rules, or null if scan.php broke. */
function scan(string $kit, string $root, array $flags, array $owned): ?array
{
    $json = "$root.json";
    $cmd = array_merge([PHP_BINARY, "$kit/bin/scan.php"], $flags, ["--json=$json", "$kit/rules/m248.php,$kit/rules/m249.php", $root]);
    exec(implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>&1', $out, $rc);
    $findings = is_file($json) ? json_decode(file_get_contents($json), true) : null;
    @unlink($json);
    if ($rc > 1 || !is_array($findings)) { fwrite(STDERR, implode("\n", $out) . "\n"); return null; }
    $hits = [];
    foreach ($findings as $x) if (in_array($x['rule'], $owned, true)) $hits[substr($x['file'], strlen($root) + 1)][$x['rule']][] = $x['line'];
    ksort($hits);
    foreach ($hits as &$byRule) { ksort($byRule); foreach ($byRule as &$lines) sort($lines); }
    return $hits;
}

function diffHits(array $want, ?array $got): string
{
    if ($got === null) return 'scan.php did not run';
    $out = '';
    foreach (array_unique(array_merge(array_keys($want), array_keys($got))) as $f) {
        foreach (array_unique(array_merge(array_keys($want[$f] ?? []), array_keys($got[$f] ?? []))) as $r) {
            $w = $want[$f][$r] ?? []; $g = $got[$f][$r] ?? [];
            if ($w !== $g) $out .= "\n    $f $r: want [" . implode(',', $w) . '] got [' . implode(',', $g) . ']';
        }
    }
    return $out;
}

// 1. report mode: must-hit and must-not-hit, with line numbers
$root = copyTree("$fx/tree");
$check(!preg_match('#/(Test|tests|\.git|node_modules)/#', "$root/"), "temp dir $root is skipped by scan.php: set TMPDIR");
$got = scan($kit, $root, [], $owned);
$check($got === $expected, 'report hits differ:' . diffHits($expected, $got));
rmTree($root);

// 2. --fix (all rules, as steps 20/30 run them): exact rewritten output, every other file untouched
$root = copyTree("$fx/tree");
$got = scan($kit, $root, ['--fix'], $owned);
$check($got === $expectedAfterFix, 'hits left after --fix differ:' . diffHits($expectedAfterFix, $got));
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$fx/tree", FilesystemIterator::SKIP_DOTS));
$snapshot = [];
foreach ($it as $f) {
    $rel = substr($f->getPathname(), strlen("$fx/tree") + 1);
    $want = file_get_contents(is_file("$fx/expected/$rel") ? "$fx/expected/$rel" : $f->getPathname());
    $snapshot[$rel] = file_get_contents("$root/$rel");
    $check($snapshot[$rel] === $want, "--fix output of $rel" . (is_file("$fx/expected/$rel") ? " != expected/$rel" : ' changed a file that must stay untouched'));
}

// 3. a second --fix changes nothing
scan($kit, $root, ['--fix'], $owned);
foreach ($snapshot as $rel => $code) $check(file_get_contents("$root/$rel") === $code, "second --fix changed $rel");
rmTree($root);

echo $fail ? "test-rules: $fail failure(s)\n" : "test-rules: ok\n";
exit($fail ? 1 : 0);
