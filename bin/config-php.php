<?php
/**
 * Keeps app/etc/config.php consistent after a version bump (run after composer update).
 *   php config-php.php <magento-root> [--dry-run]
 *  - finds modules by walking every registration.php under vendor/, app/, lib/, setup/ (any depth, test fixtures
 *    skipped) plus the registration.php files in the root composer.json autoload.files
 *  - writes every NEW module explicitly: 1, or 0 when a module it depends on (<sequence> in module.xml, or a module its
 *    composer.json requires) is disabled.
 *    `setup:upgrade --keep-generated` does not create tables for modules that are new at upgrade time
 *    (magento/magento2#41867), and on multi-instance deployments only the instance that ran setup:upgrade would
 *    have them enabled: config.php has to be complete before the image is built.
 *  - removes a module only when it is proven gone from the target: registered in vendor_orig/ (the snapshot taken
 *    before composer update) and nowhere now. A module that is merely not found is kept as is.
 *  - WARN for disabled modules that ship etc/db_schema_whitelist.json: declarative schema drops whitelisted
 *    tables/columns that no enabled module declares.
 */
[$_, $root] = $argv + [null, null];
$dry = in_array('--dry-run', $argv, true);
if (!$root) { fwrite(STDERR, "usage: php config-php.php <magento-root> [--dry-run]\n"); exit(2); }
$root = rtrim($root, '/');
$file = "$root/app/etc/config.php";
$config = require $file;
$modules = $config['modules'] ?? [];

// module name => module directory, from registration.php files
function findModules(array $paths): array
{
    $found = []; $seen = [];
    $register = function (string $reg) use (&$found) {
        preg_match_all('/ComponentRegistrar::MODULE\s*,\s*[\'"](\w+)[\'"](?:\s*,\s*__DIR__(?:\s*\.\s*[\'"]([^\'"]*)[\'"])?)?/', (string)file_get_contents($reg), $m, PREG_SET_ORDER);
        foreach ($m as $r) $found[$r[1]] ??= dirname($reg) . rtrim($r[2] ?? '', '/');
    };
    $walk = function (string $dir) use (&$walk, &$seen, $register) {
        $real = realpath($dir);
        if ($real === false || isset($seen[$real])) return;
        $seen[$real] = true;
        foreach (scandir($dir) ?: [] as $e) {
            $p = "$dir/$e";
            if ($e === '.' || $e === '..') continue;
            if ($e === 'registration.php') $register($p);
            elseif (!is_dir($p)) continue;
            elseif (!in_array($e, ['.git', 'node_modules', 'dev', 'Test', 'Tests', 'test', 'tests', '_files'], true)) $walk($p);
            elseif (is_file("$p/registration.php")) $register("$p/registration.php"); // a module that is itself named Test
        }
    };
    foreach ($paths as $p) is_file($p) ? $register($p) : $walk($p);
    return $found;
}
$composer = json_decode((string)@file_get_contents("$root/composer.json"), true);
$autoloadRegs = array_map(fn($f) => "$root/$f", array_filter((array)($composer['autoload']['files'] ?? []), fn($f) => str_ends_with($f, 'registration.php') && is_file("$root/$f")));
$found = findModules(array_merge(array_filter(["$root/vendor", "$root/app", "$root/lib", "$root/setup"], 'is_dir'), $autoloadRegs));
if (count($found) < 100) { fwrite(STDERR, "found only " . count($found) . " modules: is vendor/ installed?\n"); exit(1); }

// A module depends on what its module.xml <sequence> names AND on the modules its composer.json requires: Magento's own
// module:enable refuses a module whose required module is disabled, and a module without a <sequence> can still have a
// plugin that needs a class of the required one (2.4.8 Commerce: Magento_WebapiRestGws requires Magento_AdminGws; enabled
// next to a disabled Magento_AdminGws every REST request ends in "Cannot instantiate interface").
$deps = []; $pkg = []; $req = [];
foreach ($found as $name => $dir) {
    $x = is_file("$dir/etc/module.xml") ? @simplexml_load_file("$dir/etc/module.xml") : false;
    $deps[$name] = [];
    if ($x && isset($x->module)) foreach ($x->module->sequence->module ?? [] as $s) $deps[$name][] = (string)$s['name'];
    $c = is_file("$dir/composer.json") ? json_decode((string)file_get_contents("$dir/composer.json"), true) : null;
    if (is_array($c) && isset($c['name'])) { $pkg[$c['name']] = $name; $req[$name] = array_keys((array)($c['require'] ?? [])); }
}
foreach ($req as $name => $packages) {
    foreach ($packages as $p) if (isset($pkg[$p]) && $pkg[$p] !== $name && !in_array($pkg[$p], $deps[$name], true)) $deps[$name][] = $pkg[$p];
}

// removal: only modules that composer took away (in the pre-update snapshot, nowhere now)
$before = is_dir("$root/vendor_orig") ? findModules(["$root/vendor_orig"]) : null;
$kept = [];
foreach (array_keys($modules) as $m) {
    if (isset($found[$m])) continue;
    if (isset($before[$m])) { echo "remove  $m (registered in vendor_orig/, gone after composer update)\n"; unset($modules[$m]); }
    else $kept[] = $m;
}
if ($kept) echo "keep    " . implode(', ', $kept) . " (not found on disk, not proven gone" . ($before === null ? ': no vendor_orig/ snapshot' : '') . "; left as is)\n";

// new modules: 1, or 0 when a dependency is disabled; repeat until stable (chains like A -> B -> disabled)
$new = array_diff_key($found, $modules);
ksort($new);
$val = array_fill_keys(array_keys($new), 1);
$off = function (string $d) use (&$val, &$modules): bool { return (int)($val[$d] ?? $modules[$d] ?? 1) === 0; };
do {
    $again = false;
    foreach ($val as $m => $v) if ($v && array_filter($deps[$m], $off)) { $val[$m] = 0; $again = true; }
} while ($again);
// dependency order among the new ones (Magento's own config.php order is sequence order)
$order = []; $state = [];
$visit = function (string $m) use (&$visit, &$order, &$state, $deps, $new) {
    if (isset($state[$m])) return;
    $state[$m] = true;
    foreach ($deps[$m] as $d) if (isset($new[$d])) $visit($d);
    $order[] = $m;
};
foreach (array_keys($new) as $m) $visit($m);
foreach ($order as $m) {
    $modules[$m] = $val[$m];
    echo "add     $m => {$val[$m]}" . ($val[$m] ? " (new)\n" : " (depends on disabled " . implode(', ', array_filter($deps[$m], $off)) . ")\n");
}

foreach ($modules as $m => $v) {
    if ((int)$v === 0 && isset($found[$m]) && is_file("$found[$m]/etc/db_schema_whitelist.json")) {
        echo "WARN    $m is disabled but has etc/db_schema_whitelist.json: setup:upgrade drops its whitelisted tables/columns that still exist (declarative schema). Back up, check with setup:upgrade --dry-run=1.\n";
    }
}

if ($modules === ($config['modules'] ?? [])) { echo "config.php unchanged\n"; exit(0); }
if ($dry) { echo "(dry run)\n"; exit(0); }
$config['modules'] = $modules;
file_put_contents($file, "<?php\nreturn " . var_export($config, true) . ";\n");
echo "written $file (var_export format; bin/magento app:config:dump rewrites it in Magento's style)\n";
