#!/usr/bin/env php
<?php
/**
 * Classes your code refers to that the composer update took away: what setup:di:compile reports one at a time (and stops
 * at), as one list. Whatever the library: Magento modules, a logging or spreadsheet package that moved a major version.
 *
 *   php missing-classes.php <magento-root> [out-file]        paths: CUSTOM_PATHS (env, default "app/code")
 *
 * A class is listed when it resolved with the old vendor tree (<root>/vendor_orig, kept by steps 20/30) and does not
 * with the new one. So a name that never resolved (dead code, a virtual type, a class of a PHP extension) is not noise
 * here. Without vendor_orig there is no "before": everything that does not resolve is listed as NOTFOUND. A file outside
 * vendor/ that vendor_orig/.kit-root-files names (snapshot_vendor) counts as "before" even when it is deleted since.
 * References read: `use` imports and fully qualified names in *.php / *.phtml, class names in etc/ XML (di.xml, ...).
 * ponytail: no name resolution. A name written relative to an import alias (`use A\B as C; new C\D`) or an import inside
 * a braced `namespace X { }` is not seen; setup:di:compile still stops there. Add a resolver if that turns out to matter.
 * Looked up, never loaded: composer's autoload maps (classmap, psr-4, psr-0; not generated/code, which holds the last
 * build) plus Magento's generated types (Factory, Proxy, Interceptor, ExtensionInterface, ...). Nothing is modified
 * unless DROP_DEAD_PLUGINS=1 (env): then a class of yours that uses a GONE class, cannot be built on the new vendor and is
 * named nowhere but in <plugin type="..."> is deleted together with its <plugin> elements ("DROPPED" lines, kept in the
 * out-file by every later run). Exit code 0; 1 when such a change could not be written (FAILED line, nothing changed).
 *
 * Lines: "GONE  <class>  <- <file>:<line> (+N more places)", and with DROP_DEAD_PLUGINS=1 "KEPT  <plugin> ...: why",
 * "FAILED  <plugin> ...", "DROPPED  <plugin> ...", which also go to stderr.
 */

/** class name => bool, from <vendor>/composer/autoload_*.php; null when that vendor tree has none */
function resolver(string $vendor): ?Closure
{
    $dir = "$vendor/composer";
    if (!is_file("$dir/autoload_psr4.php")) {
        return null;
    }
    $load = fn(string $f): array => is_file("$dir/$f") ? (array)require "$dir/$f" : [];
    [$psr4, $map, $psr0] = [$load('autoload_psr4.php'), $load('autoload_classmap.php'), $load('autoload_namespaces.php')];
    // generated/code holds what the last build generated, for the old vendor too: generated types go by the suffix rule only
    $nogen = fn($dirs): array => array_filter((array)$dirs, fn($d) => !preg_match('#/generated/code/?$#', $d));
    [$psr4, $psr0, $map] = [array_map($nogen, $psr4), array_map($nogen, $psr0), array_filter($map, fn($f) => !str_contains($f, '/generated/code/'))];
    // the PHP files outside the vendor tree when snapshot_vendor took it: a class of app/code, setup/src, ... that the kit
    // deleted since then still counts as one the old tree had
    $then = is_file("$vendor/.kit-root-files") ? file("$vendor/.kit-root-files", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
    $then = array_flip(array_map(fn($l) => dirname((string)realpath($vendor)) . substr($l, 1), $then));
    $isFile = fn(string $p): bool => is_file($p) || isset($then[$p]);
    $found = function (string $class) use ($psr4, $map, $psr0, $isFile): bool {
        if (isset($map[$class]) && $isFile($map[$class])) {
            return true;
        }
        for ($p = $class; ($i = strrpos($p, '\\')) !== false;) { // every namespace prefix of the name, longest first
            $p = substr($p, 0, $i);
            foreach ($psr4["$p\\"] ?? [] as $d) {
                if ($isFile($d . '/' . strtr(substr($class, $i + 1), '\\', '/') . '.php')) {
                    return true;
                }
            }
        }
        $cut = (int)strrpos($class, '\\');
        $rel0 = strtr(substr($class, 0, $cut), '\\', '/') . '/' . strtr(substr($class, $cut + 1), '_', '/') . '.php';
        foreach ($psr4[''] ?? [] as $d) {
            if ($isFile($d . '/' . strtr($class, '\\', '/') . '.php')) {
                return true;
            }
        }
        foreach ($psr0 as $prefix => $dirs) {
            foreach ($prefix === '' || str_starts_with($class, $prefix) ? (array)$dirs : [] as $d) {
                if ($isFile("$d/$rel0")) {
                    return true;
                }
            }
        }
        return false;
    };
    // Magento generates these from a class that must exist: Foo\BarFactory needs Foo\Bar, Foo\BarExtensionInterface needs Foo\BarInterface
    return $resolve = function (string $class) use ($found, &$resolve): bool {
        if ($found($class)) {
            return true;
        }
        if (preg_match('/^(.+?)(?:Factory|\\\\Proxy|\\\\Interceptor|\\\\Logger|SearchResults|Mapper|Persistor|Converter|Repository)$/', $class, $m)) {
            return $resolve($m[1]);
        }
        return preg_match('/^(.+?)Extension(?:Interface)?$/', $class, $m) && ($resolve($m[1] . 'Interface') || $resolve($m[1]));
    };
}

/** class name => first line, for the references in one file */
function references(string $file): array
{
    $src = (string)file_get_contents($file);
    $refs = [];
    if (str_ends_with($file, '.xml')) {
        if (preg_match_all('/(?<![\w\\\\])\\\\?((?:[A-Z]\w*\\\\)+[A-Z]\w*)/', $src, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[1] as [$name, $at]) {
                $refs[$name] ??= substr_count($src, "\n", 0, $at) + 1;
            }
        }
        return $refs;
    }
    $tokens = @token_get_all($src);
    $depth = 0;
    for ($i = 0, $n = count($tokens); $i < $n; $i++) {
        $t = $tokens[$i];
        if (!is_array($t)) {
            $depth += $t === '{' ? 1 : ($t === '}' ? -1 : 0);
            continue;
        }
        if ($t[0] === T_NAME_FULLY_QUALIFIED && substr_count($t[1], '\\') > 1) {
            $refs[ltrim($t[1], '\\')] ??= $t[2];
        } elseif ($t[0] === T_CURLY_OPEN || $t[0] === T_DOLLAR_OPEN_CURLY_BRACES) {
            $depth++;
        } elseif ($t[0] === T_USE && $depth === 0) { // an import (a trait `use` and a closure `use` sit deeper or before "(")
            $prefix = '';
            for ($i++; $i < $n && $tokens[$i] !== ';'; $i++) {
                $u = $tokens[$i];
                if ($u === '(' || (is_array($u) && in_array($u[0], [T_FUNCTION, T_CONST], true))) {
                    break; // closure use / use function / use const
                }
                if (is_array($u) && in_array($u[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STRING], true)) {
                    if (is_array($tokens[$i - 2] ?? null) && $tokens[$i - 2][0] === T_AS) {
                        continue; // the alias
                    }
                    if (is_array($tokens[$i + 1] ?? null) && $tokens[$i + 1][0] === T_NS_SEPARATOR) {
                        $prefix = ltrim($u[1], '\\') . '\\'; // group use: A\B\{C, D as E}
                        continue;
                    }
                    $name = $prefix . ltrim($u[1], '\\');
                    if (str_contains($name, '\\')) {
                        $refs[$name] ??= $u[2];
                    }
                }
            }
        }
    }
    return $refs;
}

/**
 * DROP_DEAD_PLUGINS, in a child process: 3 when <class> (in <file>) cannot be declared, or its constructor needs, one of
 * the $gone classes with <vendor>'s autoloader ('files' entries and their class_alias calls included; composer's PHP
 * version check left out, steps run on the old PHP); 0 when it builds; anything else when that is not known.
 * A GONE class only in instanceof, catch, ::class, class_exists, an unused import or a method body does not count.
 */
function unbuildable(string $vendor, string $file, string $class, string ...$gone): int
{
    $map = fn(string $f): array => is_file("$vendor/composer/$f") ? (array)require "$vendor/composer/$f" : [];
    require_once "$vendor/composer/ClassLoader.php";
    $loader = new Composer\Autoload\ClassLoader();
    foreach ($map('autoload_namespaces.php') as $ns => $p) { // as in resolver(): not generated/code, the last build
        $loader->set($ns, array_filter((array)$p, fn($d) => !preg_match('#/generated/code/?$#', $d)));
    }
    foreach ($map('autoload_psr4.php') as $ns => $p) {
        $loader->setPsr4($ns, $p);
    }
    $loader->addClassMap($map('autoload_classmap.php'));
    $loader->register();
    try {
        foreach ($map('autoload_files.php') as $f) {
            require_once $f;
        }
    } catch (Throwable) {
        return 4;
    }
    try {
        require_once $file;
        foreach ((new ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $p) {
            foreach (($t = $p->getType()) instanceof ReflectionUnionType ? $t->getTypes() : [$t] as $u) {
                if ($u instanceof ReflectionNamedType && in_array($u->getName(), $gone, true) && !class_exists($u->getName()) && !interface_exists($u->getName())) {
                    return 3;
                }
            }
        }
    } catch (Throwable $e) {
        return preg_match('/^(?:Class|Interface|Trait) "(.+)" not found$/', $e->getMessage(), $m) && in_array($m[1], $gone, true) ? 3 : 4;
    }
    return 0;
}

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) !== __FILE__) {
    return; // required as a library (tests)
}
$root = rtrim((string)($argv[1] ?? ''), '/');
if (!is_dir("$root/vendor")) {
    fwrite(STDERR, "usage: missing-classes.php <magento-root> [out-file]\n");
    exit(2);
}
$now = resolver("$root/vendor");
$was = resolver("$root/vendor_orig");
if (!$now) {
    fwrite(STDERR, "no vendor/composer/autoload_psr4.php under $root: run composer install first\n");
    exit(2);
}
$uses = $texts = []; // $texts: every file a class name can be written in, for DROP_DEAD_PLUGINS (app/etc and Test dirs too)
$paths = preg_split('/\s+/', trim(getenv('CUSTOM_PATHS') ?: 'app/code'));
foreach ([...$paths, 'app/etc'] as $i => $dir) {
    if (!is_dir("$root/$dir")) {
        continue;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS));
    foreach ($it as $f) {
        $p = $f->getPathname();
        if ($f->isFile() && preg_match('/\.(php|phtml|xml)$/', $p)) {
            $texts[] = substr($p, strlen($root) + 1);
        }
        if (!isset($paths[$i]) || !$f->isFile() || !preg_match('#\.(php|phtml)$|/etc/.*\.xml$#', $p) || preg_match('#/(Test|tests|node_modules)/#', $p)) {
            continue;
        }
        foreach (references($p) as $class => $line) {
            $uses[$class][] = substr($p, strlen($root) + 1) . ":$line";
        }
    }
}
ksort($uses);
$dropped = $notes = [];
$failed = false;
// DROP_DEAD_PLUGINS=1: a class of yours that uses a GONE class, cannot be built on the new vendor (unbuildable()), and is
// named nowhere but in <plugin type="..."> (any file in $texts, also as its Factory/Proxy, in a string, or by the part
// of its name a file in a parent directory would use) is deleted with its <plugin> elements (the <type> around one too
// when nothing else is in it). Any other plugin that uses a GONE class gets a KEPT line with the reason.
if ($was && getenv('DROP_DEAD_PLUGINS') === '1') {
    $dead = [];
    foreach ($uses as $class => $at) {
        if ($now($class) || !$was($class)) continue;
        foreach ($at as $ref) {
            $f = substr($ref, 0, (int)strrpos($ref, ':'));
            if (str_ends_with($f, '.php')) $dead[$f][] = $class;
        }
    }
    foreach ($dead as $f => $gone) {
        $src = (string)@file_get_contents("$root/$f");
        if (!preg_match('/^\s*namespace\s+([\w\\\\]+)\s*;/m', $src, $n) || !preg_match('/^\s*(?:final\s+|abstract\s+)*class\s+(\w+)/m', $src, $c)) continue;
        $fqcn = "$n[1]\\$c[1]";
        $what = "$fqcn  (a plugin that uses " . implode(', ', array_unique($gone)) . ')';
        $plugin = '<plugin\b[^>]*\btype="\\\\?' . preg_quote($fqcn, '~') . '"[^>]*(?:/>|>\s*</plugin>)';
        $edits = [];
        foreach ($uses[$fqcn] ?? [] as $ref) {
            $x = substr($ref, 0, (int)strrpos($ref, ':'));
            if (str_ends_with($x, '.xml') && preg_match("~$plugin~", $xml = $edits[$x] ?? (string)file_get_contents("$root/$x"))) {
                $edits[$x] = (string)preg_replace(['~[ \t]*<type\s+name="[^"]*"\s*>\s*' . $plugin . '\s*</type>[ \t]*\R?~', '~[ \t]*' . $plugin . '[ \t]*\R?~'], '', $xml);
            }
        }
        if (!$edits) {
            continue; // not a plugin
        }
        $why = null;
        foreach ($texts as $t) { // with \\ in strings, and Name\Proxy, NameFactory: a longer name that starts the same keeps it too
            $name = str_starts_with(dirname($f) . '/', dirname($t) . '/') ? strtr(substr($f, strlen(dirname($t)) + 1, -4), '/', '\\') : $fqcn;
            $re = '~(?<![\w\\\\])\\\\{0,2}' . implode('\\\\{1,2}', array_map(fn($p) => preg_quote($p, '~'), explode('\\', $name))) . '(?![a-z0-9_])~';
            if ($t !== $f && preg_match($re, $edits[$t] ?? (string)file_get_contents("$root/$t"))) {
                $why = "named in $t" . (isset($edits[$t]) ? ' beyond <plugin>' : '');
                break;
            }
        }
        if (!$why) {
            $cmd = [PHP_BINARY, '-r', 'require $argv[1]; exit(unbuildable(...array_slice($argv, 2)));', '--', __FILE__, "$root/vendor", "$root/$f", $fqcn, ...array_unique($gone)];
            exec(implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>/dev/null', $_, $rc);
            $why = match ($rc) {
                3 => null,
                0 => 'it builds with the new vendor (a GONE class only in instanceof, catch, ::class, an unused import, a method body)',
                default => "checking it with the new vendor's autoloader failed (exit $rc)",
            };
        }
        if ($why) {
            $notes[] = "KEPT  $what: $why";
            continue;
        }
        // all or nothing: each XML to a temp file next to it, renamed over it only when every one is written
        $bad = is_writable(dirname("$root/$f")) ? null : $f;
        $tmp = [];
        foreach ($bad ? [] : $edits as $x => $new) {
            $tmp[] = $t = "$root/$x.kit-tmp";
            if (!is_writable("$root/$x") || @file_put_contents($t, $new) !== strlen($new) || !@chmod($t, fileperms("$root/$x") & 07777)) {
                $bad = $x;
                break;
            }
        }
        if ($bad) {
            array_map(fn($t) => @unlink($t), $tmp);
            $notes[] = "FAILED  $what: cannot write $bad, nothing changed for it";
            $failed = true;
            continue;
        }
        foreach ($edits as $x => $_) {
            rename("$root/$x.kit-tmp", "$root/$x");
        }
        unlink("$root/$f");
        unset($uses[$fqcn]);
        foreach ($uses as $class => $at) { // the deleted file no longer refers to anything
            if (!($uses[$class] = array_values(array_filter($at, fn($r) => !str_starts_with($r, "$f:"))))) unset($uses[$class]);
        }
        $dropped[] = "DROPPED  $what: $f deleted, <plugin> removed from " . implode(', ', array_keys($edits));
    }
}
$lines = [];
foreach ($uses as $class => $at) {
    if (!$now($class) && (!$was || $was($class))) {
        $lines[] = ($was ? 'GONE  ' : 'NOTFOUND  ') . "$class  <- $at[0]" . (count($at) > 1 ? ' (+' . (count($at) - 1) . ' more places)' : '');
    }
}
$missing = count($lines);
foreach ([...$notes, ...$dropped] as $l) {
    fwrite(STDERR, "$l\n"); // the console sees every KEPT, FAILED and DROPPED line
}
// a re-run has nothing left to drop: the DROPPED lines of earlier runs stay in the report
$earlier = isset($argv[2]) && is_file($argv[2]) ? preg_grep('/^DROPPED  /', file($argv[2], FILE_IGNORE_NEW_LINES)) : [];
$lines = array_merge($lines, $notes, array_values(array_unique([...$earlier, ...$dropped])));
$text = implode("\n", $lines) . ($lines ? "\n" : '');
isset($argv[2]) ? file_put_contents($argv[2], $text) : print($text);
fwrite(STDERR, sprintf("missing classes: %d of %d referenced class names %s%s\n", $missing, count($uses),
    $was ? 'resolved with vendor_orig and do not resolve with vendor' : 'do not resolve (no vendor_orig: also names that never did)',
    isset($argv[2]) ? " -> $argv[2]" : ''));
exit($failed ? 1 : 0);
