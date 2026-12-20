<?php
/**
 * After `composer update` (with the old vendor in vendor_orig/): which core classes that YOUR di.xml files
 * override (<preference for="Magento\..."> ) or intercept (<plugin> on <type name="Magento\...">) changed upstream,
 * and did the methods you override / hook change signature or disappear. This is the #1 post-upgrade breakage:
 * a preference class calling parent::__construct() with the old argument list, or a plugin on a method that is gone.
 * A preference type is checked against the 'for' class AND against what it is built on: the first vendor class up
 * its extends chain (often not the 'for' class: for="...Interface" type="Acme\X extends \Magento\...\Concrete") and
 * the vendor interfaces it implements. Inherited methods count (a method moved to a parent class is not "gone").
 *
 *   CUSTOM_PATHS="app/code ..." php preferences.php <magento-root> <out-dir>
 * Output: <out>/SUMMARY.txt, lines prefixed CTOR / SIG / GONE / FILE / OK / SKIP. Nothing in the project is modified.
 * Needs no autoloader: classes are located via vendor/composer/autoload_{classmap,psr4}.php (a project copy such as a
 * classmap fork or setup/src/Magento is replaced by the vendor / magento2-base file) and signatures are read with
 * token_get_all(), so it runs on any PHP >= 8.1. Upstream diffs are written with git, or `diff -u` without git.
 */
[$_, $root, $out] = $argv + [null, null, null];
if (!$root || !$out) { fwrite(STDERR, "usage: CUSTOM_PATHS=... php preferences.php <magento-root> <out-dir>\n"); exit(2); }
$root = rtrim(realpath($root), '/');
if (!is_dir("$root/vendor_orig")) { fwrite(STDERR, "$root/vendor_orig missing: snapshot vendor/ before composer update\n"); exit(1); }
$has = fn(string $bin) => trim((string)shell_exec('command -v ' . escapeshellarg($bin) . ' 2>/dev/null')) !== '';
$diff = $has('git') ? 'git diff --no-index --no-color' : ($has('diff') ? 'diff -u' : null);
if (!$diff) { fwrite(STDERR, "preferences.php needs git or diff (diffutils) on PATH to write the upstream diffs; neither was found\n"); exit(1); }
@mkdir($out, 0777, true);
$paths = preg_split('/\s+/', trim(getenv('CUSTOM_PATHS') ?: 'app/code app/design'));

// class -> file, via composer's autoload maps of a vendor dir (works for vendor and vendor_orig alike).
// $core: only files of that vendor tree count. A project path (classmap fork, root psr-4 such as Magento\Setup\ ->
// setup/src) is the same file before and after the update, so it is swapped for the magento2-base copy it was
// deployed from, or skipped in favour of the next autoload rule (the vendor file a classmap fork replaces).
function locator(string $vendor, bool $core = true): Closure
{
    $psr4 = is_file("$vendor/composer/autoload_psr4.php") ? require "$vendor/composer/autoload_psr4.php" : [];
    $classmap = is_file("$vendor/composer/autoload_classmap.php") ? require "$vendor/composer/autoload_classmap.php" : [];
    krsort($psr4); // longest prefix first
    $root = dirname($vendor);
    $pick = function (string $f) use ($vendor, $root, $core): ?string {
        $f = preg_replace('#^.*?/vendor(_orig)?/#', "$vendor/", $f);
        if ($core && !str_starts_with($f, "$vendor/")) $f = str_starts_with($f, "$root/") ? "$vendor/magento/magento2-base/" . substr($f, strlen($root) + 1) : '';
        return $f !== '' && is_file($f) ? $f : null;
    };
    return function (string $class) use ($psr4, $classmap, $pick): ?string {
        if (isset($classmap[$class]) && ($f = $pick($classmap[$class]))) return $f;
        foreach ($psr4 as $prefix => $dirs) {
            if (!str_starts_with($class, $prefix)) continue;
            foreach ($dirs as $d) if ($f = $pick($d . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php')) return $f;
        }
        return null;
    };
}
// [parent, interfaces, method name -> normalized signature] of the file's class, from tokens (no reflection, no autoload);
// names are resolved through the namespace and `use` imports
function classInfo(string $file): array
{
    static $cache = [];
    if (isset($cache[$file])) return $cache[$file];
    $code = file_get_contents($file);
    // TOKEN_PARSE makes semi-reserved method names (list, print, ...) T_STRING; code newer than this PHP falls back
    try { $t = @token_get_all($code, TOKEN_PARSE); } catch (Throwable) { $t = token_get_all($code); }
    $n = count($t); $ns = ''; $uses = []; $name = null; $parent = null; $ifaces = []; $sigs = []; $prev = null;
    $skip = function (int $i) use ($t, $n): int {
        while ($i < $n && is_array($t[$i]) && in_array($t[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) $i++;
        return $i;
    };
    $nameAt = function (int &$i) use ($t, $skip): ?string {
        $i = $skip($i);
        if (!isset($t[$i]) || !is_array($t[$i]) || !in_array($t[$i][0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE], true)) return null;
        return $t[$i++][1];
    };
    $resolve = function (string $nm) use (&$ns, &$uses): string {
        if ($nm[0] === '\\') return ltrim($nm, '\\');
        if (stripos($nm, 'namespace\\') === 0) return ltrim($ns . '\\' . substr($nm, 10), '\\');
        $first = strstr($nm, '\\', true) ?: $nm;
        return isset($uses[strtolower($first)]) ? $uses[strtolower($first)] . substr($nm, strlen($first)) : ltrim("$ns\\$nm", '\\');
    };
    for ($i = 0; $i < $n; $i++) {
        if (is_array($t[$i]) && in_array($t[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) continue;
        $id = is_array($t[$i]) ? $t[$i][0] : $t[$i];
        if ($id === T_NAMESPACE && $name === null) {
            $j = $i + 1;
            if (($nm = $nameAt($j)) !== null) { $ns = $nm; $uses = []; $i = $j - 1; }
        } elseif ($id === T_USE && $name === null) { // imports (trait `use` and closure `use` come after the class keyword)
            $stmt = '';
            for ($j = $i + 1; $j < $n && $t[$j] !== ';'; $j++) { // a comment (in a group use) counts as whitespace
                $stmt .= !is_array($t[$j]) ? $t[$j] : (in_array($t[$j][0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $t[$j][1]);
            }
            $i = $j;
            $stmt = trim(preg_replace('/\s+/', ' ', $stmt));
            if (preg_match('/^(function|const)\b/i', $stmt)) continue;
            [$prefix, $items] = preg_match('/^\\\\?([\w\\\\]+?)\\\\?\s*\{(.*)\}$/s', $stmt, $g) ? [$g[1] . '\\', explode(',', $g[2])] : ['', explode(',', $stmt)];
            foreach ($items as $it) {
                if (!preg_match('/^\s*\\\\?([\w\\\\]+)(?:\s+as\s+(\w+))?\s*$/i', $it, $m)) continue;
                $full = ltrim($prefix . $m[1], '\\');
                $uses[strtolower(($m[2] ?? '') !== '' ? $m[2] : substr(strrchr("\\$full", '\\'), 1))] = $full;
            }
        } elseif (in_array($id, [T_CLASS, T_INTERFACE, T_TRAIT], true) && $name === null && $prev !== T_DOUBLE_COLON && $prev !== T_NEW) {
            $j = $i + 1;
            if (($nm = $nameAt($j)) === null) continue;
            $name = ltrim("$ns\\$nm", '\\');
            for (; $j < $n && $t[$j] !== '{'; $j++) {
                if (!is_array($t[$j]) || !in_array($t[$j][0], [T_EXTENDS, T_IMPLEMENTS], true)) continue;
                $list = []; $k = $j + 1;
                while (($x = $nameAt($k)) !== null) { $list[] = $resolve($x); $k = $skip($k); if (($t[$k] ?? null) !== ',') break; $k++; }
                if ($t[$j][0] === T_EXTENDS && $id === T_CLASS) $parent = $list[0] ?? null; else array_push($ifaces, ...$list);
                $j = $k - 1;
            }
            $i = $j - 1;
        } elseif ($id === T_FUNCTION) {
            $j = $skip($i + 1);
            if ((is_array($t[$j] ?? null) ? $t[$j][1] : ($t[$j] ?? null)) === '&') $j = $skip($j + 1); // function &name()
            if (!isset($t[$j]) || !is_array($t[$j]) || !preg_match('/^[A-Za-z_]\w*$/', $t[$j][1])) { $prev = $id; continue; } // closure
            $sig = '';
            for ($k = $j + 1; isset($t[$k]); $k++) {
                $s = is_array($t[$k]) ? $t[$k][1] : $t[$k];
                if ($s === '{' || $s === ';') break;
                if (is_array($t[$k]) && in_array($t[$k][0], [T_COMMENT, T_DOC_COMMENT], true)) continue;
                $sig .= $s;
            }
            $sigs[$t[$j][1]] = preg_replace('/\s+/', ' ', trim($sig));
        }
        $prev = $id;
    }
    return $cache[$file] = ['parent' => $parent, 'ifaces' => $ifaces, 'sigs' => $sigs];
}
// method -> signature including inherited ones (own definition wins), parents and interfaces of one vendor tree
function effective(string $class, Closure $loc, int $depth = 0): array
{
    static $memo = []; // by file: vendor and vendor_orig never share one
    $f = $loc($class);
    if (!$f || $depth > 30) return [];
    if (isset($memo[$f])) return $memo[$f];
    $c = classInfo($f); $sigs = $c['sigs'];
    foreach (array_filter([$c['parent'], ...$c['ifaces']]) as $a) $sigs += effective($a, $loc, $depth + 1);
    return $memo[$f] = $sigs;
}
function findClassFile(string $root, array $paths, string $class): ?string
{
    // app/code/<Vendor>/<Module>/... = PSR-0 "" on app/code; lib/<Vendor> and composer psr-4 dirs are tried by the caller
    foreach ($paths as $p) {
        $f = "$root/$p/" . str_replace('\\', '/', $class) . '.php';
        if (is_file($f)) return $f;
    }
    return null;
}
// a project class: its own methods plus those of its project-side parents, and the vendor classes it builds on
// (the first vendor class up the extends chain, the vendor interfaces implemented along the way)
function lineage(string $type, Closure $find, Closure $old): array
{
    $own = []; $vendor = []; $c = $type;
    for ($d = 0; $c !== null && $d < 20 && ($f = $find($c)); $d++) {
        $i = classInfo($f);
        $own += $i['sigs'];
        foreach ($i['ifaces'] as $if) if ($old($if)) $vendor[] = $if;
        $c = $i['parent'];
        if ($c !== null && $old($c)) { $vendor[] = $c; break; }
    }
    return [$own, array_values(array_unique($vendor))];
}

$old = locator("$root/vendor_orig"); $new = locator("$root/vendor"); $custom = locator("$root/vendor", false);
$find = fn(string $class) => findClassFile($root, $paths, $class) ?? $custom($class);

// 1. collect preferences and plugins from the project's di.xml files
$prefs = []; $plugins = [];
foreach ($paths as $p) {
    if (!is_dir("$root/$p")) continue;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$p", FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->getFilename() !== 'di.xml') continue;
        $x = @simplexml_load_file($f->getPathname()); if (!$x) continue;
        $rel = substr($f->getPathname(), strlen($root) + 1);
        foreach ($x->preference as $pr) {
            $for = ltrim((string)$pr['for'], '\\'); $type = ltrim((string)$pr['type'], '\\');
            if (str_starts_with($for, 'Magento\\') && !str_starts_with($type, 'Magento\\')) $prefs[$for][] = [$type, $rel];
        }
        foreach ($x->type as $ty) {
            $target = ltrim((string)$ty['name'], '\\');
            if (!str_starts_with($target, 'Magento\\')) continue;
            foreach ($ty->plugin as $pl) {
                if ((string)$pl['disabled'] === 'true') continue;
                $plugins[$target][] = [ltrim((string)$pl['type'], '\\'), $rel];
            }
        }
    }
}
// 2. core class -> who depends on it: [kind, project class, di.xml, methods the project class defines]
$users = [];
foreach ($prefs as $for => $list) foreach ($list as [$type, $rel]) {
    [$own, $builtOn] = lineage($type, $find, $old);
    $users[$for][] = ['pref', $type, $rel, $own];
    foreach ($builtOn as $v) if ($v !== $for) $users[$v][] = ['extends', $type, $rel, $own];
}
foreach ($plugins as $target => $list) foreach ($list as [$type, $rel]) $users[$target][] = ['plugin', $type, $rel, lineage($type, $find, $old)[0]];

$lines = [];
foreach ($users as $core => $us) {
    $fo = $old($core); $fn = $new($core);
    if (!$fo) { $lines[] = "SKIP  $core: not found in vendor_orig (autoload map)"; continue; }
    if (!$fn) {
        $lines[] = "GONE  $core: class removed upstream  <- " . implode(', ', array_unique(array_map(fn($u) => $u[0] === 'extends' ? "$u[1] ($u[2]) extends/implements it" : $u[1], $us)));
        continue;
    }
    $so = effective($core, $old); $sn = effective($core, $new);
    $changed = array_keys(array_filter($so, fn($sig, $m) => !isset($sn[$m]) || $sn[$m] !== $sig, ARRAY_FILTER_USE_BOTH));
    $fileChanged = file_get_contents($fo) !== file_get_contents($fn);
    if (!$fileChanged && !$changed) { $lines[] = "OK    $core: unchanged upstream"; continue; }
    $safe = str_replace('\\', '__', $core);
    if ($fileChanged) exec("$diff " . escapeshellarg($fo) . ' ' . escapeshellarg($fn) . ' > ' . escapeshellarg("$out/$safe.upstream.diff"));
    $where = $fileChanged ? " Diff: $safe.upstream.diff" : ' (inherited from a parent class/interface)';
    // which of the changed methods matter: overridden in a preference class, or hooked by a plugin
    foreach ($us as [$kind, $type, $rel, $mine]) {
        if ($kind === 'plugin') {
            foreach ($mine as $pm => $_) {
                if (!preg_match('/^(before|around|after)(\w+)$/', $pm, $mm)) continue;
                $target = lcfirst($mm[2]);
                if (!isset($sn[$target]) && isset($so[$target])) $lines[] = "GONE  $core::$target removed upstream; plugin $type::$pm ($rel) will never run";
                elseif (in_array($target, $changed, true)) $lines[] = "SIG   $core::$target signature changed; plugin $type::$pm ($rel)\n        old: {$so[$target]}\n        new: {$sn[$target]}";
            }
            continue;
        }
        $who = $kind === 'pref' ? "preference $type ($rel)" : "preference $type ($rel) extends/implements $core and";
        if (isset($mine['__construct']) && in_array('__construct', $changed, true)) $lines[] = "CTOR  $core::__construct changed; $who defines its own constructor -> re-sync parent::__construct() args.$where";
        foreach ($changed as $m) {
            if ($m === '__construct' || !isset($mine[$m])) continue;
            $lines[] = (isset($sn[$m]) ? "SIG   " : "GONE  ") . "$core::$m " . (isset($sn[$m]) ? "signature changed" : "removed upstream") . "; overridden by $type ($rel)" . (isset($sn[$m]) ? "\n        old: {$so[$m]}\n        new: {$sn[$m]}" : '');
        }
    }
    $lines[] = "FILE  $core: " . ($fileChanged ? "changed upstream (" . count($changed) . " method signature(s) changed/removed) -> $safe.upstream.diff"
                                                : "file unchanged, " . count($changed) . " inherited method signature(s) changed/removed upstream");
}
$lines = array_values(array_unique($lines));
usort($lines, fn($a, $b) => [strncmp($a, 'OK', 2) === 0, strncmp($a, 'FILE', 4) === 0, $a] <=> [strncmp($b, 'OK', 2) === 0, strncmp($b, 'FILE', 4) === 0, $b]);
file_put_contents("$out/SUMMARY.txt", implode("\n", $lines) . "\n");
$n = fn($p) => count(array_filter($lines, fn($l) => str_starts_with($l, $p)));
printf("preferences: %d core classes, plugins: %d core classes | CTOR %d  SIG %d  GONE %d  FILE %d  OK %d  SKIP %d -> %s/SUMMARY.txt\n",
    count($prefs), count($plugins), $n('CTOR'), $n('SIG'), $n('GONE'), $n('FILE'), $n('OK'), $n('SKIP'), $out);
foreach ($lines as $l) if (!str_starts_with($l, 'OK') && !str_starts_with($l, 'FILE')) echo $l, "\n";
