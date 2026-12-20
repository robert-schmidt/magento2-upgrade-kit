<?php
// Regression checks for bin/core-forks.php, bin/preferences.php and bin/vendor-patch.sh:
// snapshot + --pre round trip over files composer overwrote, KEEP rows, classmap directory/glob entries,
// CTOR/SIG/GONE through the class a preference extends, inherited / by-ref / semi-reserved methods, project copies
// of core classes (setup/src, classmap forks), and running with a PATH that has no git (diffutils fallback) or
// neither git nor diffutils (one clear error).
//   php tests/test-forks.php        no network, no docker; exit code 1 on failure
error_reporting(E_ALL);
$KIT = dirname(__DIR__);
$T = sys_get_temp_dir() . '/kit-test-forks-' . getmypid();
register_shutdown_function(fn() => rmrf($T));
$failed = 0;

function check(bool $ok, string $what): void
{
    global $failed;
    echo ($ok ? 'ok    ' : 'FAIL  ') . $what . "\n";
    if (!$ok) $failed++;
}
function put(string $file, string $code): void
{
    @mkdir(dirname($file), 0777, true);
    file_put_contents($file, $code);
}
function rcopy(string $from, string $to): void
{
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->isFile()) put($to . substr($f->getPathname(), strlen($from)), file_get_contents($f->getPathname()));
    }
}
function rmrf(string $dir): void
{
    if (!is_dir($dir) || is_link($dir)) { @unlink($dir); return; }
    foreach (scandir($dir) as $e) if ($e !== '.' && $e !== '..') rmrf("$dir/$e");
    @rmdir($dir);
}
function which(string $bin): ?string
{
    $p = trim((string)shell_exec('command -v ' . escapeshellarg($bin) . ' 2>/dev/null'));
    return $p !== '' && $p[0] === '/' ? $p : null;
}
// a directory to use as the whole PATH: links to $tools that exist here (so git can be left out)
function pathWith(string $dir, array $tools): string
{
    @mkdir($dir, 0777, true);
    symlink(PHP_BINARY, "$dir/php");
    foreach ($tools as $t) if ($p = which($t)) symlink($p, "$dir/$t");
    return $dir;
}
// [exit code, stdout, stderr]
function run(array $cmd, array $env): array
{
    global $T;
    $p = proc_open($cmd, [1 => ['file', "$T/.out", 'w'], 2 => ['file', "$T/.err", 'w']], $pipes, null, $env);
    $rc = proc_close($p);
    return [$rc, file_get_contents("$T/.out"), file_get_contents("$T/.err")];
}
function lines(string $tag, array $n, array $change): string
{
    return implode('', array_map(fn($i) => "// $tag line $i" . ($change[$i] ?? '') . "\n", $n));
}

@mkdir($T, 0777, true);
$shell = ['bash', 'sh', 'env', 'dirname', 'mkdir', 'mktemp', 'cp', 'mv', 'rm', 'cat', 'tr', 'sed', 'grep', 'find',
          'xargs', 'sort', 'uniq', 'cut', 'head', 'tail', 'wc', 'nproc', 'sysctl'];
$noGit = pathWith("$T/bin-nogit", array_merge($shell, ['diff', 'diff3']));
$noDiff = pathWith("$T/bin-nodiff", $shell);
$env = fn(string $path, array $more = []) => $more + ['PATH' => $path, 'HOME' => getenv('HOME') ?: $T, 'TMPDIR' => sys_get_temp_dir()];
$hostPath = getenv('PATH') ?: '/usr/bin:/bin';
$php = PHP_BINARY;
$sum = fn(string $dir) => (string)@file_get_contents("$dir/SUMMARY.txt");

// ---------------------------------------------------------------------------------------------------------------
// core-forks.php: files deployed from magento2-base + a classmap fork given as a directory / glob (F11, F12, F28)
// ---------------------------------------------------------------------------------------------------------------
$A = "$T/a"; $mb = "$A/vendor/magento/magento2-base"; $n = range(1, 12);
put("$mb/composer.json", json_encode(['name' => 'magento/magento2-base', 'version' => '2.4.7-p1', 'extra' => ['map' => [
    ['setup/src', 'setup/src'], ['bin/magento', 'bin/magento'], ['app/bootstrap.php', 'app/bootstrap.php']]]]));
$old = [
    'setup/src/Magento/Setup/Merge.php' => "<?php\n" . lines('merge', $n, []),
    'setup/src/Magento/Setup/Clash.php' => "<?php\n" . lines('clash', $n, []),
    'setup/src/Magento/Setup/Same.php'  => "<?php\n" . lines('same', $n, []),
    'bin/magento'                       => "#!/usr/bin/env php\n<?php\n" . lines('cli', $n, []),
    'app/bootstrap.php'                 => "<?php\n" . lines('boot', $n, []),
];
$mine = [
    'setup/src/Magento/Setup/Merge.php' => "<?php\n" . lines('merge', $n, [2 => ' MINE']),
    'setup/src/Magento/Setup/Clash.php' => "<?php\n" . lines('clash', $n, [6 => ' MINE']),
    'setup/src/Magento/Setup/Same.php'  => $old['setup/src/Magento/Setup/Same.php'],
    'bin/magento'                       => "#!/usr/bin/env php\n<?php\n" . lines('cli', $n, [3 => " \$commands[] = 'Acme\\Console\\Hello';"]),
    'app/bootstrap.php'                 => $old['app/bootstrap.php'],
];
$new = [
    'setup/src/Magento/Setup/Merge.php' => "<?php\n" . lines('merge', $n, [10 => ' NEW']),
    'setup/src/Magento/Setup/Clash.php' => "<?php\n" . lines('clash', $n, [6 => ' NEW']),
    'setup/src/Magento/Setup/Same.php'  => "<?php\n" . lines('same', $n, [1 => ' NEW']),
    'bin/magento'                       => $old['bin/magento'],
    'app/bootstrap.php'                 => "<?php\n" . lines('boot', $n, [5 => ' NEW']),
];
foreach ($old as $f => $c) put("$mb/$f", $c);
foreach ($mine as $f => $c) put("$A/$f", $c);
$drv = "namespace Magento\\Framework\\Filesystem\\Driver;\n\n#[\\Attribute(Other::class)]\nclass File\n{\n";
put("$A/vendor/magento/framework/Filesystem/Driver/File.php", "<?php\n$drv" . lines('drv', $n, []) . "}\n");
put("$A/vendor/magento/framework/Filesystem/Driver/Http.php", "<?php\nnamespace Magento\\Framework\\Filesystem\\Driver;\nclass Http {}\n");
put("$A/lib/forks/Driver/File.php", "<?php\n$drv" . lines('drv', $n, [3 => ' MINE']) . "}\n");
put("$A/lib/forks/Unrelated.php", "<?php\nnamespace Acme\\Forks;\nclass Unrelated {}\n");
put("$A/composer.json", json_encode(['autoload' => ['classmap' => ['lib/forks/'],
    'exclude-from-classmap' => ['vendor/magento/framework/Filesystem/Driver/F*.php', '**/Test/**']]]));

$snap = "$A/snap";
[$rc, $o] = run([$php, "$KIT/bin/core-forks.php", '--snapshot', $A, $snap], $env($hostPath));
$manifest = json_decode((string)@file_get_contents("$snap/manifest.json"), true);
check($rc === 0 && array_keys($manifest['files'] ?? []) === ['bin/magento', 'setup/src/Magento/Setup/Clash.php', 'setup/src/Magento/Setup/Merge.php'],
    'snapshot: manifest lists exactly the 3 customized deployed files');
check(@file_get_contents("$snap/bin/magento") === $mine['bin/magento'], 'snapshot: keeps your bin/magento');

// the update: vendor_orig = old vendor, vendor = new, and composer (magento-force=override) re-deploys every file
rcopy("$A/vendor", "$A/vendor_orig");
foreach ($new as $f => $c) { put("$mb/$f", $c); put("$A/$f", $c); }
put("$A/vendor/magento/framework/Filesystem/Driver/File.php", "<?php\n$drv" . lines('drv', $n, [11 => ' NEW']) . "}\n");

$before = (string)@file_get_contents("$snap/manifest.json");
[$rc, , $e] = run([$php, "$KIT/bin/core-forks.php", '--snapshot', $A, $snap], $env($hostPath));
check($rc === 0 && str_contains($e, 'kept') && file_get_contents("$snap/manifest.json") === $before, 're-run of --snapshot after the update keeps the first snapshot');

foreach (['host PATH' => $hostPath, 'PATH without git (diff3 -m / diff -u)' => $noGit] as $label => $path) {
    $out = "$T/a-out-" . md5($label);
    [$rc, $o, $e] = run([$php, "$KIT/bin/core-forks.php", $A, $out, "--pre=$snap"], $env($path));
    $s = $sum($out);
    check($rc === 0 && $s !== '' && !preg_match('/Warning|Deprecated|Fatal/', $o . $e), "[$label] --pre run: exit 0, no PHP warnings");
    check((bool)preg_match('#^MERGE setup/src/Magento/Setup/Merge\.php: upstream changed, merged cleanly .* - composer overwrote it: restore setup__src__Magento__Setup__Merge\.php\.merged#m', $s),
        "[$label] MERGE row for the overwritten setup/src file, with restore hint");
    $m = (string)@file_get_contents("$out/setup__src__Magento__Setup__Merge.php.merged");
    check(str_contains($m, 'merge line 2 MINE') && str_contains($m, 'merge line 10 NEW') && !str_contains($m, '<<<<<<<'), "[$label] merged candidate has your edit and the upstream change");
    check(str_contains((string)@file_get_contents("$out/setup__src__Magento__Setup__Merge.php.upstream.diff"), '+// merge line 10 NEW'), "[$label] upstream diff written");
    check((bool)preg_match('#^CONFL setup/src/Magento/Setup/Clash\.php: upstream changed, 1 conflict\(s\) .* - composer overwrote it: restore#m', $s), "[$label] CONFL row with 1 conflict");
    check((bool)preg_match('#^KEEP  bin/magento: yours differs, upstream unchanged - composer overwrote it: restore bin__magento\.merged#m', $s)
        && @file_get_contents("$out/bin__magento.merged") === $mine['bin/magento'], "[$label] KEEP row for bin/magento, restore candidate = your copy");
    check(!str_contains($s, 'Same.php') && !str_contains($s, 'app/bootstrap.php') && !str_contains($s, 'WARN'), "[$label] no rows for uncustomized files, no WARN");
    check((bool)preg_match('#^MERGE magento/framework/Filesystem/Driver/File\.php: .*\(fork: lib/forks/Driver/File\.php\)#m', $s)
        && !str_contains($s, 'Http.php') && !str_contains($s, '????'), "[$label] classmap directory + exclude glob paired to the fork");
}

$out = "$T/a-out-nopre";
run([$php, "$KIT/bin/core-forks.php", $A, $out], $env($noGit));
$s = $sum($out);
check((bool)preg_match('/^WARN  5 file\(s\) deployed from magento2-base /', $s) && str_contains($s, '--snapshot') && !str_contains($s, 'Merge.php'),
    'without --pre and git: WARN that edits may be lost, no spurious MERGE for files composer re-deployed');

[$rc, $o, $e] = run([$php, "$KIT/bin/core-forks.php", $A, "$T/a-out-notools", "--pre=$snap"], $env($noDiff));
check($rc === 1 && str_contains($e, 'git') && str_contains($e, 'diff3') && !preg_match('/Warning|Deprecated/', $o . $e) && !is_file("$T/a-out-notools/SUMMARY.txt"),
    'neither git nor diff3: exit 1 with one message naming the tools, no report');

put("$A/vendor_orig/magento/magento2-base/setup/src/Magento/Setup/Merge.php", "<?php\n// something else\n");
run([$php, "$KIT/bin/core-forks.php", $A, "$T/a-out-base", "--pre=$snap"], $env($noGit));
check((bool)preg_match('#^SKIP  setup/src/Magento/Setup/Merge\.php: vendor_orig is not the magento2-base the snapshot was taken against#m', $sum("$T/a-out-base")),
    'snapshot taken against another magento2-base than vendor_orig: SKIP, no wrong merge');

// a binary file, a file you emptied, and the restore hint after the restore (review of F11/F28)
$B = "$T/b"; $bb = "$B/vendor/magento/magento2-base";
put("$bb/composer.json", json_encode(['name' => 'magento/magento2-base', 'extra' => ['map' => [['pub/errors', 'pub/errors'], ['setup/src', 'setup/src']]]]));
$ini = "memory_limit = 756M\nmax_execution_time = 18000\n";
$gif = 'pub/errors/default/images/logo.gif'; $x = 'setup/src/Magento/Setup/X.php';
$bOld = [$gif => "GIF89a\x01\x00\x01\x00\x00\x00\x00;", 'pub/errors/.user.ini' => $ini, $x => "a\nb\nc\nd\ne\nf\ng\nh\n"];
$bMine = [$gif => "GIF89a\x02\x00\x01\x00\x00\xff\x00;", 'pub/errors/.user.ini' => '', $x => "a\nB-mine \\Magento\\Setup\\Model\\Gadget\nc\nd\ne\nf\ng\nh\n"];
$bNew = [$gif => "GIF89a\x01\x00\x03\x00\x00\x00\x00;", 'pub/errors/.user.ini' => $ini, $x => "a\nb\nc\nd\ne\nf\ng\nH-new\n"];
foreach ($bOld as $f => $c) put("$bb/$f", $c);
foreach ($bMine as $f => $c) put("$B/$f", $c);
put("$B/composer.json", '{}');
run([$php, "$KIT/bin/core-forks.php", '--snapshot', $B, "$B/snap"], $env($hostPath));
rcopy("$B/vendor", "$B/vendor_orig");
foreach ($bNew as $f => $c) { put("$bb/$f", $c); put("$B/$f", $c); }
// leftovers: a class in core's namespace that neither the old nor the new package ships, with core's copyright header
// and used by nothing, is listed; a shipped one, a class of the project in the same deployed directory and a non-PHP file
// are not. Every other class in core's namespace gets a KEPT row with the reason and stays out of orphans.txt.
foreach (['vendor', 'vendor_orig'] as $v) put("$B/$v/magento/magento2-base/setup/src/Magento/Setup/Kept.php", "<?php\nnamespace Magento\\Setup;\nclass Kept {}\n");
put("$B/setup/src/Magento/Setup/Kept.php", "<?php\nnamespace Magento\\Setup;\nclass Kept {}\n");
$hdr = "<?php\n/**\n * Copyright © Magento, Inc. All rights reserved.\n * See COPYING.txt for license details.\n */\n";
put("$B/setup/src/Magento/Setup/Model/Cron/Old.php", "{$hdr}namespace Magento\\Setup\\Model\\Cron;\nclass Old {}\n");
put("$B/setup/src/Acme/Setup/Mine.php", "<?php\nnamespace Acme\\Setup;\nuse Acme\\Lib\\Old;\nclass Mine {}\n"); // another class Old
put("$B/setup/src/Acme/Setup/Commented.php", "$hdr/*\nnamespace Magento\\Setup\\Legacy;  (moved)\n*/\nnamespace Acme\\Setup;\nclass Commented {}\n");
put("$B/setup/src/Magento/Setup/old.js", "// leftover asset\n");
$keptRows = [ // file under setup/src/Magento/Setup => [code after the header, why it is kept]
    'Model/Cron/Status.php' => ["namespace Magento\\Setup\\Model\\Cron;\nclass Status {}", 'Magento\Setup\Model\Cron\Status is named in app/code/Acme/Shop/Model/Uses.php'],
    'Console/Command/Reindex.php' => ["namespace Magento\\Setup\\Console\\Command;\nclass Reindex {}", 'Magento\Setup\Console\Command\Reindex is named in app/code/Acme/Shop/etc/di.xml'],
    'Model/Cron/Grouped.php' => ["namespace Magento\\Setup\\Model\\Cron;\nclass Grouped {}", 'Magento\Setup\Model\Cron\Grouped is named in app/code/Acme/Shop/Model/Uses.php'], // a group import
    'Model/Lazy.php' => ["namespace Magento\\Setup\\Model;\nclass Lazy {}", 'Magento\Setup\Model\LazyFactory is named in app/code/Acme/Shop/Model/Uses.php'],
    'Patched/Mapped.php' => ["namespace Magento\\Setup\\Patched;\nclass Mapped {}", 'composer.json autoload.classmap names it'],
    'Helpers/Filed.php' => ["namespace Magento\\Setup\\Helpers;\nclass Filed {}", 'composer.json autoload.files names it'],
    'Custom/Thing.php' => ["namespace Magento\\Setup\\Custom;\nclass Thing {}", 'it is under CUSTOM_PATHS'],
    'Model/NoHeader.php' => ["namespace Magento\\Setup\\Model;\nclass NoHeader { public function h() { return new Cron\\Helper(); } }", 'it has no Magento/Adobe copyright header'],
    'Model/Cron/Helper.php' => ["namespace Magento\\Setup\\Model\\Cron;\nclass Helper { public function d() { return new Deep(); } }", 'it is named in setup/src/Magento/Setup/Model/NoHeader.php, which stays'],
    'Model/Cron/Deep.php' => ["namespace Magento\\Setup\\Model\\Cron;\nclass Deep {}", 'it is named in setup/src/Magento/Setup/Model/Cron/Helper.php, which stays'],
    'Model/Gadget.php' => ["namespace Magento\\Setup\\Model;\nclass Gadget {}", 'it is named in setup/src/Magento/Setup/X.php, which stays'], // your edit of a deployed file
];
foreach ($keptRows as $f => [$code]) put("$B/setup/src/Magento/Setup/$f", ($f === 'Model/NoHeader.php' ? "<?php\n" : $hdr) . "$code\n");
put("$B/app/code/Acme/Shop/Model/Uses.php", "<?php\nnamespace Acme\\Shop\\Model;\n\nuse Magento\\Setup\\Model\\Cron\\Status;\nuse Magento\\Setup\\Model\\{Cron\\Grouped as G};\n\nclass Uses\n{\n"
    . "    public function __construct(Status \$s, \$om) { \$om->get(\"Magento\\\\Setup\\\\Model\\\\LazyFactory\"); }\n}\n");
put("$B/app/code/Acme/Shop/etc/di.xml", "<config><type name=\"Magento\\Framework\\Console\\CommandList\"><arguments><argument name=\"commands\" xsi:type=\"array\">"
    . "<item name=\"r\" xsi:type=\"object\">Magento\\Setup\\Console\\Command\\Reindex</item></argument></arguments></type></config>\n");
put("$B/composer.json", json_encode(['autoload' => ['classmap' => ['setup/src/Magento/Setup/Patched/'], 'files' => ['setup/src/Magento/Setup/Helpers/Filed.php']]]));
$unshippedWant = ['setup/src/Acme/Setup/Commented.php', 'setup/src/Acme/Setup/Mine.php', 'setup/src/Magento/Setup/Model/Cron/Old.php'];
foreach ($keptRows as $f => $_) $unshippedWant[] = "setup/src/Magento/Setup/$f";
sort($unshippedWant);
foreach (['host PATH' => $hostPath, 'PATH without git (diff3 -m / diff -u)' => $noGit] as $label => $path) {
    $out = "$T/b-out-" . md5($label);
    run([$php, "$KIT/bin/core-forks.php", $B, $out, "--pre=$B/snap"], $env($path, ['CUSTOM_PATHS' => 'app/code setup/src/Magento/Setup/Custom']));
    $s = $sum($out);
    check((bool)preg_match('#^ORPHAN 1 PHP file\(s\) .* e\.g\. setup/src/Magento/Setup/Model/Cron/Old\.php#m', $s)
        && @file_get_contents("$out/orphans.txt") === "setup/src/Magento/Setup/Model/Cron/Old.php\n"
        && @file_get_contents("$out/unshipped-php.txt") === implode("\n", $unshippedWant) . "\n",
        "[$label] leftover core class: ORPHAN row and orphans.txt name it and nothing else; unshipped-php.txt also has the project's own classes");
    $miss = array_filter($keptRows, fn($r, $f) => !preg_match('#^KEPT  ' . preg_quote("setup/src/Magento/Setup/$f: ", '#') . '.*, but ' . preg_quote($r[1], '#') . ' -> #m', $s), ARRAY_FILTER_USE_BOTH);
    check(!$miss && preg_match_all('/^KEPT  /m', $s) === count($keptRows) && !str_contains($s, 'Commented'),
        "[$label] not in orphans.txt, one KEPT row with the reason each: no copyright header, CUSTOM_PATHS, composer files/classmap, named in your code"
        . " (import, string, Factory, di.xml) or by short name in a file that stays; a namespace line in a comment does not count" . ($miss ? ': ' . implode(', ', array_keys($miss)) : ''));
    check((bool)preg_match('#^CONFL pub/errors/default/images/logo\.gif: binary, upstream changed and yours differs .* - composer overwrote it: restore pub__errors__default__images__logo\.gif\.merged#m', $s)
        && @file_get_contents("$out/pub__errors__default__images__logo.gif.merged") === $bMine[$gif] && !str_contains($s, 'ERROR'),
        "[$label] binary file: CONFL row, not merged as text, .merged = your copy byte for byte");
    check((bool)preg_match('#^KEEP  pub/errors/\.user\.ini: yours differs, upstream unchanged - composer overwrote it: restore pub__errors__\.user\.ini\.merged#m', $s)
        && @file_get_contents("$out/pub__errors__.user.ini.merged") === '', "[$label] file you emptied (in the snapshot): KEEP row, not dropped");
    check(str_contains($s, 'MERGE setup/src/Magento/Setup/X.php: upstream changed, merged cleanly -> review setup__src__Magento__Setup__X.php.merged - composer overwrote it'),
        "[$label] MERGE row with restore hint before the restore");
}
// the operator restores every candidate, then re-runs: no row may ask for the restore again
foreach ([$gif, 'pub/errors/.user.ini', $x] as $f) copy("$out/" . str_replace('/', '__', $f) . '.merged', "$B/$f");
check(file_get_contents("$B/$x") === "a\nB-mine \\Magento\\Setup\\Model\\Gadget\nc\nd\ne\nf\ng\nH-new\n", 'restored X.php holds both edits');
foreach (['host PATH' => $hostPath, 'PATH without git (diff3 -m / diff -u)' => $noGit] as $label => $path) {
    run([$php, "$KIT/bin/core-forks.php", $B, "$T/b-rerun", "--pre=$B/snap"], $env($path, ['CUSTOM_PATHS' => 'app/code setup/src/Magento/Setup/Custom']));
    $s = $sum("$T/b-rerun");
    check(substr_count($s, "\n") - preg_match_all('/^KEPT  /m', $s) === 4 && str_contains($s, 'MERGE setup/src/Magento/Setup/X.php') && !str_contains($s, 'composer overwrote it'),
        "[$label] re-run after the restore: same 3 rows plus the ORPHAN row (and the KEPT rows), no restore hint");
    rmrf("$T/b-rerun");
}

// ---------------------------------------------------------------------------------------------------------------
// preferences.php (F17, F18, F12)
// ---------------------------------------------------------------------------------------------------------------
$P = "$T/p";
$autoload = [
    'autoload_psr4.php' => "<?php\n\$vendorDir = dirname(__DIR__);\n\$baseDir = dirname(\$vendorDir);\nreturn array(\n"
        . "    'Magento\\\\Setup\\\\' => array(\$baseDir . '/setup/src/Magento/Setup'),\n"
        . "    'Magento\\\\Framework\\\\' => array(\$vendorDir . '/magento/framework'),\n"
        . "    'Magento\\\\Catalog\\\\' => array(\$vendorDir . '/magento/module-catalog'),\n);\n",
    'autoload_classmap.php' => "<?php\n\$vendorDir = dirname(__DIR__);\n\$baseDir = dirname(\$vendorDir);\nreturn array(\n"
        . "    'Magento\\\\Framework\\\\Filesystem\\\\Driver\\\\File' => \$baseDir . '/patched/acme/Driver/File.php',\n);\n",
];
$cat = 'magento/module-catalog';
$core = fn(string $ns, string $body) => "<?php\nnamespace $ns;\n\n$body\n";
$both = [
    "$cat/Api/ThingRepositoryInterface.php" => $core('Magento\Catalog\Api', "interface ThingRepositoryInterface\n{\n    public function save(\$thing);\n}"),
    "$cat/Api/WidgetInterface.php" => $core('Magento\Catalog\Api', "interface WidgetInterface\n{\n    public function render();\n}"),
    "$cat/Api/GadgetInterface.php" => $core('Magento\Catalog\Api', "interface GadgetInterface\n{\n}"),
];
$oldV = $both + [
    "$cat/Model/ThingRepository.php" => $core('Magento\Catalog\Model', "use Magento\\Catalog\\Api\\ThingRepositoryInterface;\n\nclass ThingRepository implements ThingRepositoryInterface\n{\n"
        . "    public function __construct(Context \$context) {}\n    public function save(\$thing) {}\n    public function legacy() {}\n}"),
    "$cat/Model/OldWidget.php" => $core('Magento\Catalog\Model', "class OldWidget implements \\Magento\\Catalog\\Api\\WidgetInterface\n{\n    public function render() {}\n}"),
    "$cat/Model/Gadget.php" => $core('Magento\Catalog\Model', "class Gadget\n{\n    public function __construct(Context \$context) {}\n    public function canSell() {}\n}"),
    "$cat/Model/AbstractProduct.php" => $core('Magento\Catalog\Model', "abstract class AbstractProduct\n{\n    public function getId() {}\n}"),
    "$cat/Model/Product.php" => $core('Magento\Catalog\Model', "class Product extends AbstractProduct\n{\n    public function getName(): string {}\n"
        . "    public function legacyLoad(\$id) {}\n    public function &getData(\$key = '') {}\n    public function list(int \$page) {}\n}"),
    'magento/magento2-base/setup/src/Magento/Setup/Model/Installer.php' => $core('Magento\Setup\Model', "class Installer\n{\n    public function install(array \$request) {}\n}"),
    'magento/framework/Filesystem/Driver/File.php' => $core('Magento\Framework\Filesystem\Driver', "class File\n{\n    public function isExists(\$path) {}\n}"),
];
$newV = $both + [
    "$cat/Model/ThingRepository.php" => $core('Magento\Catalog\Model', "use Magento\\Catalog\\Api\\ThingRepositoryInterface;\n\nclass ThingRepository implements ThingRepositoryInterface\n{\n"
        . "    public function __construct(Context \$context, ?Logger \$logger = null) {}\n    public function save(\$thing, bool \$validate = true) {}\n}"),
    "$cat/Model/Gadget.php" => $core('Magento\Catalog\Model', "class Gadget\n{\n    public function __construct(Context \$context, ?Logger \$logger = null) {}\n    public function canSell(): bool {}\n}"),
    "$cat/Model/AbstractProduct.php" => $core('Magento\Catalog\Model', "abstract class AbstractProduct\n{\n    public function getId() {}\n    public function getName(): string {}\n}"),
    "$cat/Model/Product.php" => $core('Magento\Catalog\Model', "class Product extends AbstractProduct\n{\n"
        . "    public function &getData(\$key = '', \$index = null) {}\n    public function list(int \$page, int \$size = 20) {}\n}"),
    'magento/magento2-base/setup/src/Magento/Setup/Model/Installer.php' => $core('Magento\Setup\Model', "class Installer\n{\n    public function install(array \$request, bool \$dryRun = false) {}\n}"),
    'magento/framework/Filesystem/Driver/File.php' => $core('Magento\Framework\Filesystem\Driver', "class File\n{\n    public function isExists(\$path): bool {}\n}"),
];
foreach (['vendor_orig' => $oldV, 'vendor' => $newV] as $dir => $files) {
    foreach ($files as $f => $c) put("$P/$dir/$f", $c);
    foreach ($autoload as $f => $c) put("$P/$dir/composer/$f", $c);
}
// project copies that must NOT be what gets compared (same before and after the update)
put("$P/setup/src/Magento/Setup/Model/Installer.php", $newV['magento/magento2-base/setup/src/Magento/Setup/Model/Installer.php']);
put("$P/patched/acme/Driver/File.php", $oldV['magento/framework/Filesystem/Driver/File.php']);
$m = "$P/app/code/Acme/Catalog";
put("$m/etc/di.xml", <<<'XML'
<?xml version="1.0"?>
<config>
    <preference for="Magento\Catalog\Api\ThingRepositoryInterface" type="Acme\Catalog\Model\ThingRepository"/>
    <preference for="Magento\Catalog\Api\WidgetInterface" type="Acme\Catalog\Model\Widget"/>
    <preference for="Magento\Catalog\Api\GadgetInterface" type="Acme\Catalog\Model\Gadget"/>
    <type name="Magento\Catalog\Model\Product"><plugin name="acme_product" type="Acme\Catalog\Plugin\ProductPlugin"/></type>
    <type name="Magento\Setup\Model\Installer"><plugin name="acme_installer" type="Acme\Catalog\Plugin\InstallerPlugin"/></type>
    <type name="Magento\Framework\Filesystem\Driver\File"><plugin name="acme_file" type="Acme\Catalog\Plugin\FilePlugin"/></type>
</config>
XML);
put("$m/Model/ThingRepository.php", $core('Acme\Catalog\Model', "use Magento\\Catalog\\Model\\ThingRepository as CoreRepository;\n\n"
    . "class ThingRepository extends CoreRepository\n{\n    public function __construct(\\Magento\\Catalog\\Model\\Context \$context)\n    {\n        parent::__construct(\$context);\n    }\n"
    . "    public function save(\$thing) {}\n    public function legacy() {}\n}"));
put("$m/Model/AbstractWidget.php", $core('Acme\Catalog\Model', "abstract class AbstractWidget extends \\Magento\\Catalog\\Model\\OldWidget\n{\n}"));
put("$m/Model/Widget.php", $core('Acme\Catalog\Model', "class Widget extends AbstractWidget\n{\n    public function render() {}\n}"));
// comments inside a group use must not swallow the next import (the alias the class extends)
put("$m/Model/Gadget.php", $core('Acme\Catalog\Model', "use Magento\\Catalog\\Model\\ /* core */ {\n    // core classes\n    Gadget as CoreGadget, /** the base */\n    Product\n};\n\n"
    . "class Gadget extends CoreGadget implements \\Magento\\Catalog\\Api\\GadgetInterface\n{\n"
    . "    public function __construct(\\Magento\\Catalog\\Model\\Context \$context)\n    {\n        parent::__construct(\$context);\n    }\n    public function canSell() {}\n}"));
put("$m/Plugin/ProductPlugin.php", $core('Acme\Catalog\Plugin', "class ProductPlugin\n{\n    public function afterGetName(\$s, \$r) { return \$r; }\n"
    . "    public function beforeLegacyLoad(\$s, \$id) {}\n    public function aroundGetData(\$s, callable \$proceed, \$key = '') {}\n    public function afterList(\$s, \$r) { return \$r; }\n}"));
put("$m/Plugin/InstallerPlugin.php", $core('Acme\Catalog\Plugin', "class InstallerPlugin\n{\n    public function beforeInstall(\$s, array \$request) {}\n}"));
put("$m/Plugin/FilePlugin.php", $core('Acme\Catalog\Plugin', "class FilePlugin\n{\n    public function afterIsExists(\$s, \$r) { return \$r; }\n}"));

$pOut = "$T/p-out-nogit";
[$rc, $o, $e] = run([$php, "$KIT/bin/preferences.php", $P, $pOut], $env($noGit, ['CUSTOM_PATHS' => 'app/code']));
$s = $sum($pOut);
check($rc === 0 && !preg_match('/Warning|Deprecated|Fatal/', $o . $e), 'preferences (no git): exit 0, no PHP warnings');
$repo = 'Magento\Catalog\Model\ThingRepository';
check((bool)preg_match('/^CTOR  ' . preg_quote("$repo::__construct changed; preference Acme\\Catalog\\Model\\ThingRepository (app/code/Acme/Catalog/etc/di.xml) extends/implements $repo", '/') . '/m', $s),
    'CTOR via the parent class the preference extends (aliased import), not the for= interface');
check((bool)preg_match('/^SIG   ' . preg_quote("$repo::save signature changed; overridden by Acme\\Catalog\\Model\\ThingRepository", '/') . '/m', $s), 'SIG via the extended parent');
check((bool)preg_match('/^GONE  ' . preg_quote("$repo::legacy removed upstream; overridden by Acme\\Catalog\\Model\\ThingRepository", '/') . '/m', $s), 'GONE method via the extended parent');
check((bool)preg_match('/^GONE  ' . preg_quote('Magento\Catalog\Model\OldWidget: class removed upstream  <- Acme\Catalog\Model\Widget', '/') . '.*extends\/implements it/m', $s),
    'GONE parent class, reached through a project-side abstract parent');
check(str_contains($s, 'OK    Magento\Catalog\Api\ThingRepositoryInterface: unchanged upstream'), 'unchanged for= interface stays OK');
$gad = 'Magento\Catalog\Model\Gadget';
check(str_contains($s, "CTOR  $gad::__construct changed; preference Acme\\Catalog\\Model\\Gadget (app/code/Acme/Catalog/etc/di.xml) extends/implements $gad")
    && str_contains($s, "SIG   $gad::canSell signature changed; overridden by Acme\\Catalog\\Model\\Gadget"),
    'CTOR/SIG via a parent imported in a group use that contains comments');
check(!str_contains($s, '::getName'), 'plugin target moved to a parent class is not GONE');
check(str_contains($s, 'GONE  Magento\Catalog\Model\Product::legacyLoad removed upstream; plugin'), 'plugin target removed: GONE');
check(str_contains($s, 'SIG   Magento\Catalog\Model\Product::getData signature changed; plugin'), 'by-reference method (function &getData) is seen');
check(str_contains($s, 'SIG   Magento\Catalog\Model\Product::list signature changed; plugin'), 'semi-reserved method name (list) is seen');
check(str_contains($s, 'SIG   Magento\Setup\Model\Installer::install signature changed; plugin'), 'Magento\Setup class compared via magento2-base, not the setup/src copy');
check(str_contains($s, 'SIG   Magento\Framework\Filesystem\Driver\File::isExists signature changed; plugin'), 'classmap-forked core class compared via vendor, not the fork');
check(str_contains((string)@file_get_contents("$pOut/Magento__Catalog__Model__ThingRepository.upstream.diff"), '?Logger $logger'), 'upstream diff written with diff -u');

$pOut2 = "$T/p-out-host";
run([$php, "$KIT/bin/preferences.php", $P, $pOut2], $env($hostPath, ['CUSTOM_PATHS' => 'app/code']));
check($sum($pOut2) === $s, 'preferences: same SUMMARY with the host PATH (git if installed)');
[$rc, $o, $e] = run([$php, "$KIT/bin/preferences.php", $P, "$T/p-out-notools"], $env($noDiff, ['CUSTOM_PATHS' => 'app/code']));
check($rc === 1 && str_contains($e, 'git') && str_contains($e, 'diff') && !preg_match('/Warning|Deprecated/', $o . $e), 'preferences: neither git nor diff: exit 1 with one message');

// ---------------------------------------------------------------------------------------------------------------
// vendor-patch.sh without git (F12); rector/phpcs are stubs, so no network
// ---------------------------------------------------------------------------------------------------------------
$V = "$T/v";
$client = "<?php\nnamespace Acme\\Legacy;\n\nclass Client\n{\n    public function send(Foo \$x = null)\n    {\n        return \$x;\n    }\n}\n";
put("$V/vendor/acme/legacy/src/Client.php", $client);
put("$T/tools/rector/vendor/bin/rector", "#!/usr/bin/env bash\n[[ \"\${1:-}\" == --version ]] && { echo 'Rector (test stub)'; exit 0; }\n"
    . "find \"\$2\" -name '*.php' | while IFS= read -r f; do sed 's/(Foo \\\$x = null)/(?Foo \$x = null)/' \"\$f\" > \"\$f.t\" && mv \"\$f.t\" \"\$f\"; done\n");
put("$T/tools/phpcompat/vendor/bin/phpcs", "#!/usr/bin/env bash\necho 'PHP_CodeSniffer (test stub)'\n");
chmod("$T/tools/rector/vendor/bin/rector", 0755); chmod("$T/tools/phpcompat/vendor/bin/phpcs", 0755);
$vpEnv = fn(string $path) => $env($path, ['MAGENTO_ROOT' => $V, 'TOOLS_DIR' => "$T/tools", 'REPORT_DIR' => "$T/reports",
    'PATCH_DIR' => "$T/patches", 'LINT_PHP' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, 'PHP_BIN' => PHP_BINARY]);
$fixed = str_replace('(Foo $x = null)', '(?Foo $x = null)', $client);
foreach (['PATH without git (diff -ruN)' => $noGit, 'host PATH' => $hostPath] as $label => $path) {
    @unlink("$T/patches/acme-legacy-php8x.patch");
    [$rc, $o, $e] = run([which('bash'), "$KIT/bin/vendor-patch.sh", 'acme/legacy'], $vpEnv($path));
    $patch = (string)@file_get_contents("$T/patches/acme-legacy-php8x.patch");
    check($rc === 0 && str_contains($o, 'acme/legacy: 1 files ->'), "[$label] vendor-patch.sh writes a patch" . ($rc ? " (exit $rc: " . trim($e) . ')' : ''));
    check((bool)preg_match('#^--- a/src/Client\.php#m', $patch) && (bool)preg_match('#^\+\+\+ b/src/Client\.php#m', $patch)
        && str_contains($patch, '+    public function send(?Foo $x = null)'), "[$label] patch paths are a/<file> b/<file> (applies with -p1 from the package root)");
    if (which('patch') && $patch !== '') {
        rmrf("$T/apply"); rcopy("$V/vendor/acme/legacy", "$T/apply");
        exec('patch -s -p1 -d ' . escapeshellarg("$T/apply") . ' < ' . escapeshellarg("$T/patches/acme-legacy-php8x.patch") . ' 2>&1', $_, $prc);
        check($prc === 0 && @file_get_contents("$T/apply/src/Client.php") === $fixed, "[$label] patch -p1 applies it");
    }
}
[$rc, , $e] = run([which('bash'), "$KIT/bin/vendor-patch.sh", 'acme/legacy'], $vpEnv($noDiff));
check($rc === 1 && str_contains($e, 'needs git or diff'), 'vendor-patch.sh: neither git nor diff: exit 1 with one message');

echo $failed ? "\n$failed check(s) FAILED\n" : "\nall checks passed\n";
exit($failed ? 1 : 0);
