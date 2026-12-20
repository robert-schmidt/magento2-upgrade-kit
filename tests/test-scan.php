<?php
/**
 * Regression test for bin/scan.php and the autofixes in rules/php.php. Runs scan.php as a subprocess on a temp copy
 * of tests/fixtures/scan/in (scan.php skips Test/tests dirs below the path it is given):
 *   - report-only run changes nothing and reports only PHP code (no strings, comments, heredoc, inline HTML/JS), also
 *     after a string part or inline HTML that is a lone " or ` (Mask.php, mask.phtml);
 *   - --fix output equals tests/fixtures/scan/out exactly, and what is still reported is exactly what the fixes refused
 *     (unprovable setAccessible receivers, shadowed function names, null offsets outside a typed array, ...);
 *   - a second --fix changes nothing (two closers on one line, nested utf8_encode()); the fixed files lint (with this
 *     PHP and, if found, PHP 8.3: PHP_BIN_83 or php8.3);
 *   - string templates behave like preg_replace(), non-PHP files keep raw-text fixes, CRLF lines are removed whole,
 *     and a root path that itself contains /tests/ is still scanned.
 *   php tests/test-scan.php        exit 0 = pass
 */
$kit = dirname(__DIR__);
$fx = __DIR__ . '/fixtures/scan';
$php = escapeshellarg(PHP_BINARY);
$scan = $php . ' ' . escapeshellarg("$kit/bin/scan.php");
$rules = escapeshellarg("$kit/rules/php.php");
$tmp = sys_get_temp_dir() . '/kit-scan-' . getmypid();
$fail = 0;
$check = function (bool $ok, string $msg) use (&$fail): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $msg . "\n";
    if (!$ok) $fail++;
};
$run = function (string $cmd): array {
    exec($cmd . ' 2>&1', $out, $rc);
    return [$rc, implode("\n", $out)];
};
// rule => [line, ...] per file name, from a --json report
$hits = function (string $json): array {
    $o = [];
    foreach (json_decode(file_get_contents($json), true) as $f) $o[basename($f['file'])][$f['rule']][] = $f['line'];
    ksort($o);
    foreach ($o as &$r) ksort($r);
    return $o;
};
$rmrf = function (string $dir) use (&$rmrf): void {
    foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $p) is_dir("$dir/$p") ? $rmrf("$dir/$p") : unlink("$dir/$p");
    @rmdir($dir);
};

$work = "$tmp/work";
mkdir($work, 0777, true);
$names = array_map('basename', glob("$fx/in/*"));
foreach ($names as $n) copy("$fx/in/$n", "$work/$n");

// --- report only
[$rc] = $run("$scan --json=" . escapeshellarg("$tmp/before.json") . " $rules " . escapeshellarg($work));
$check($rc === 1, "report-only run exits 1 when there are findings (got $rc)");
$same = array_filter($names, fn($n) => file_get_contents("$work/$n") === file_get_contents("$fx/in/$n"));
$check(count($same) === count($names), 'report-only run changes no file');
$before = $hits("$tmp/before.json");
$check(($before['Cast.php']['php85.cast'] ?? []) === [16, 17, 18, 19], 'casts in strings, comments and nowdoc are not reported');
$check(($before['template.phtml'] ?? []) === ['php82.utf8_encode' => [10], 'php85.cast' => [3], 'php85.close-funcs' => [12]],
    'inline HTML/JS in .phtml is not reported for autofix rules: ' . json_encode($before['template.phtml'] ?? []));
$check(!in_array(68, $before['Close.php']['php85.close-funcs'] ?? [], true), 'heredoc body is not reported');
// a string part that is a lone ` or " (SQL "... `{$t}`", heredoc {$a}"{$b}) or inline HTML that is a lone " (the
// closing quote of an attribute around a short echo tag) does not flip the mask: the code after it is still
// reported, the string contents are not
$check(($before['Mask.php'] ?? []) === ['php82.utf8_encode' => [16], 'php85.cast' => [9, 13], 'php85.close-funcs' => [15]],
    'code after "...`{$t}`" and a heredoc {$a}"{$b} is reported, the strings are not: ' . json_encode($before['Mask.php'] ?? []));
$check(($before['mask.phtml'] ?? []) === ['php82.utf8_encode' => [3], 'php85.cast' => [6, 8]],
    'attr="<?= ?>"<?php and ?>"<?php in .phtml keep the mask: ' . json_encode($before['mask.phtml'] ?? []));
$check(array_count_values($before['Close.php']['php85.close-funcs'] ?? [])[76] === 2, 'two closers on one line are two findings');

// --- fix
[$rc, $out] = $run("$scan --fix --json=" . escapeshellarg("$tmp/after.json") . " $rules " . escapeshellarg($work));
$changed = count(array_filter($names, fn($n) => file_get_contents("$fx/in/$n") !== file_get_contents("$fx/out/$n")));
$check((bool)preg_match("/^files modified: $changed\$/m", $out), "files modified: $changed (every fixture whose out/ differs)");
foreach ($names as $n) {
    $ok = file_get_contents("$work/$n") === file_get_contents("$fx/out/$n");
    $check($ok, "--fix output of $n equals fixtures/scan/out/$n");
    if (!$ok) echo '     ' . str_replace("\n", "\n     ", $run('diff ' . escapeshellarg("$fx/out/$n") . ' ' . escapeshellarg("$work/$n"))[1]) . "\n";
}
// What stays reported: only the matches the fixes refused (plus the report-only *-expr rules).
$expected = [
    'Cast.php' => ['php85.socket_set_timeout' => [8]],                                   // a method of that name
    'Close.php' => ['php85.close-funcs' => [45, 48, 49, 50, 55],                         // ternary, side-effect args, for(;;) header, label
        'php85.close-funcs-expr' => [45, 46, 47, 55, 56]],
    // imported (use function Acme\..), namespace function, declarations; "use function utf8_encode;" is the global one
    'Imported.php' => ['php82.utf8_decode' => [16], 'php85.mysqli_execute' => [7, 18], 'php85.socket_set_timeout' => [23]],
    // not provably an array, or a literal; static::$p of a private static (20); after extract() (79); by-ref
    // param (80); written again later in the loop (87); $this->p typed array only in another class of the file (118)
    'Nul.php' => ['php85.null-offset' => [20, 39, 40, 41, 42, 43, 44, 45, 52, 61, 67, 79, 80, 87, 118]],
    // receiver not provably PHP's own Reflection* right there: $this->p (15), a static getter of the project (19, 107), typed
    // parameters (25, 63, 71), unknown (31-33), getter on a parameter (42), reassigned after the proof (45, 65), wrapped (47),
    // ternary (49), set in one branch (55), ?-> (57), a getter on another object or a method result (105, 109, 112);
    // foreach over a list that is written twice (91) or is a parameter (98); a local ReflectionClass passed to a call (133)
    // or written again later in the loop (137); a list passed to array_push(), destructured, written later in the loop (148-158)
    'Refl.php' => ['php85.setAccessible' => [15, 19, 25, 31, 32, 33, 42, 45, 47, 49, 55, 57, 63, 65, 71, 91, 98, 105, 107, 109, 112, 133, 137, 148, 153, 158],
        'php85.setAccessible-expr' => [34]],
    // in a namespace: a bare ReflectionProperty is the project's class (21, 27), a union type is not proof (32); the
    // imported "use ReflectionClass;" is PHP's (fixed)
    'ReflNs.php' => ['php85.setAccessible' => [21, 27, 32]],
    'Shadow.php' => ['php82.utf8_encode' => [11]],                                       // mb_convert_encoding imported from Acme\..
    'Utf.php' => ['php82.utf8_encode' => [24, 25, 26, 27, 29, 34]],                      // spread, named, method, namespaced, f(...)
];
$after = $hits("$tmp/after.json");
$check($after === $expected, 'after --fix exactly the refused matches are reported' . ($after === $expected ? '' : ': ' . json_encode($after)));

// --- idempotent
[, $out] = $run("$scan --fix $rules " . escapeshellarg($work));
$check(str_contains($out, 'files modified: 0'), 'second --fix modifies no file');

// --- fixed output still lints, on this PHP and on 8.3 when available (the R1 fixes must run on 8.3)
$bins = [PHP_BINARY];
foreach ([getenv('PHP_BIN_83') ?: '', trim((string)shell_exec('command -v php8.3 2>/dev/null'))] as $b) if ($b !== '' && is_executable($b)) $bins[] = $b;
$has83 = false;
foreach (array_unique($bins) as $b) {
    $ver = trim((string)shell_exec(escapeshellarg($b) . ' -r "echo PHP_MAJOR_VERSION.\'.\'.PHP_MINOR_VERSION;"'));
    $has83 = $has83 || $ver === '8.3';
    foreach ($names as $n) {
        [$rc, $out] = $run(escapeshellarg($b) . ' -l ' . escapeshellarg("$work/$n"));
        $check($rc === 0 && !preg_match('/Parse error|Fatal error/', $out), "php $ver -l $n" . ($rc === 0 ? '' : ": $out"));
    }
}
if (!$has83) echo "note PHP 8.3 lint skipped: set PHP_BIN_83 or put php8.3 on PATH (the fixtures/scan/out files are 8.3-clean)\n";

// --- string templates: same result as preg_replace() on code without strings/comments; never inside a string
$t = "$tmp/tpl";
mkdir($t);
$tpl = '${1}_\2 \$1 \\\\ $1x$9';
file_put_contents("$tmp/tpl-rules.php", '<?php return ' . var_export([
    ['id' => 't.tpl', 'find' => '/(foo)(\d+)/', 'fix' => $tpl],
    ['id' => 't.xml', 'files' => '/\.xml$/', 'find' => '/<old\/>/', 'fix' => '<new/>'],
], true) . ';');
$code = "<?php\n\$a = foo1 + foo22;\n";
file_put_contents("$t/a.php", $code . "\$s = 'foo3';\n");
file_put_contents("$t/a.xml", "<x><old/></x>\n");
$phtml = "<i v=\"<?= \$b->v() ?>\"<?php if (\$r): ?> r<?php endif; ?>/>\n<?php \$m = \"foo4 {\$b->n()}\"; \$h = foo5; ?>\n";
file_put_contents("$t/a.phtml", $phtml);
$run("$scan --fix " . escapeshellarg("$tmp/tpl-rules.php") . ' ' . escapeshellarg($t));
$want = preg_replace('/(foo)(\d+)/', $tpl, $code) . "\$s = 'foo3';\n";
$check(file_get_contents("$t/a.php") === $want, 'string fix expands like preg_replace() and skips strings: ' . json_encode(file_get_contents("$t/a.php")));
$check(file_get_contents("$t/a.xml") === "<x><new/></x>\n", 'a fix on a non-PHP file still applies to the raw text');
$want = str_replace('foo5', preg_replace('/(foo)(\d+)/', $tpl, 'foo5'), $phtml);
$check(file_get_contents("$t/a.phtml") === $want, '.phtml after attr="<?= ?>"<?php: string fix changes the code, not the string: '
    . json_encode(file_get_contents("$t/a.phtml")));

// --- CRLF: a removed statement takes its whole line, the other line breaks stay
$c = "$tmp/crlf";
mkdir($c);
file_put_contents("$c/a.php", "<?php\r\nfunction f(\$ch)\r\n{\r\n    curl_close(\$ch);\r\n    return 1;\r\n}\r\n");
$run("$scan --fix $rules " . escapeshellarg($c));
$check(file_get_contents("$c/a.php") === "<?php\r\nfunction f(\$ch)\r\n{\r\n    return 1;\r\n}\r\n", 'CRLF file: statement line removed, CRLF kept');

// --- a root below a /tests/ directory is scanned; Test/ dirs inside the root are still skipped
$r = "$tmp/tests/shop";
mkdir("$r/app/Test", 0777, true);
copy("$fx/in/Cast.php", "$r/app/Cast.php");
copy("$fx/in/Cast.php", "$r/app/Test/Cast.php");
[, $out] = $run("$scan $rules " . escapeshellarg($r));
$check(str_contains($out, "$r/app/Cast.php:16") && !str_contains($out, '/Test/Cast.php'), 'root under /tests/ is scanned, Test/ below it is skipped');

$rmrf($tmp);
echo $fail ? "test-scan: $fail failed\n" : "test-scan: ok\n";
exit($fail ? 1 : 0);
