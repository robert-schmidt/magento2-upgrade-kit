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
 * here. Without vendor_orig there is no "before": everything that does not resolve is listed as NOTFOUND.
 * References read: `use` imports and fully qualified names in *.php / *.phtml, class names in etc/ XML (di.xml, ...).
 * ponytail: no name resolution. A name written relative to an import alias (`use A\B as C; new C\D`) or an import inside
 * a braced `namespace X { }` is not seen; setup:di:compile still stops there. Add a resolver if that turns out to matter.
 * Looked up, never loaded: composer's autoload maps (classmap, psr-4, psr-0) plus Magento's generated types
 * (Factory, Proxy, Interceptor, ExtensionInterface, ...). Nothing is modified unless DROP_DEAD_PLUGINS=1 (env): then a
 * class of yours that uses a GONE class and is referred to only as a <plugin type="..."> is deleted together with its
 * <plugin> elements ("DROPPED" lines). Exit code 0.
 *
 * Lines: "GONE  <class>  <- <file>:<line> (+N more places)"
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
    $found = function (string $class) use ($psr4, $map, $psr0): bool {
        if (isset($map[$class]) && is_file($map[$class])) {
            return true;
        }
        for ($p = $class; ($i = strrpos($p, '\\')) !== false;) { // every namespace prefix of the name, longest first
            $p = substr($p, 0, $i);
            foreach ($psr4["$p\\"] ?? [] as $d) {
                if (is_file($d . '/' . strtr(substr($class, $i + 1), '\\', '/') . '.php')) {
                    return true;
                }
            }
        }
        $cut = (int)strrpos($class, '\\');
        $rel0 = strtr(substr($class, 0, $cut), '\\', '/') . '/' . strtr(substr($class, $cut + 1), '_', '/') . '.php';
        foreach ($psr4[''] ?? [] as $d) {
            if (is_file($d . '/' . strtr($class, '\\', '/') . '.php')) {
                return true;
            }
        }
        foreach ($psr0 as $prefix => $dirs) {
            foreach ($prefix === '' || str_starts_with($class, $prefix) ? (array)$dirs : [] as $d) {
                if (is_file("$d/$rel0")) {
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
$uses = [];
foreach (preg_split('/\s+/', trim(getenv('CUSTOM_PATHS') ?: 'app/code')) as $dir) {
    if (!is_dir("$root/$dir")) {
        continue;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS));
    foreach ($it as $f) {
        $p = $f->getPathname();
        if (!$f->isFile() || !preg_match('#\.(php|phtml)$|/etc/.*\.xml$#', $p) || preg_match('#/(Test|tests|node_modules)/#', $p)) {
            continue;
        }
        foreach (references($p) as $class => $line) {
            $uses[$class][] = substr($p, strlen($root) + 1) . ":$line";
        }
    }
}
ksort($uses);
$dropped = [];
// DROP_DEAD_PLUGINS=1: a class of yours that uses a GONE class and is referred to only as <plugin type="..."> can never
// be built again: its file and its <plugin> elements are removed (the <type> around it too when nothing else is in it).
// ponytail: "referred to" = what references() sees. A sibling class that names it without its namespace is not seen;
// setup:di:compile then says so and git has the file.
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
        $edits = [];
        foreach ($uses[$fqcn] ?? [] as $ref) {
            $x = substr($ref, 0, (int)strrpos($ref, ':'));
            if (!str_ends_with($x, '.xml')) continue 2; // PHP code names it: not only a plugin
            $q = preg_quote($fqcn, '~');
            $plugin = '<plugin\b[^>]*\btype="\\\\?' . $q . '"[^>]*(?:/>|>\s*</plugin>)';
            $xml = $edits[$x] ?? (string)file_get_contents("$root/$x");
            $new = preg_replace(['~[ \t]*<type\s+name="[^"]*"\s*>\s*' . $plugin . '\s*</type>[ \t]*\R?~', '~[ \t]*' . $plugin . '[ \t]*\R?~'], '', $xml);
            if ($new === null || preg_match('~(?<![\w\\\\])\\\\?' . $q . '(?![\w\\\\])~', $new)) continue 2; // also a preference, an argument, ...
            $edits[$x] = $new;
        }
        if (!$edits) continue;
        foreach ($edits as $x => $new) file_put_contents("$root/$x", $new);
        unlink("$root/$f");
        unset($uses[$fqcn]);
        foreach ($uses as $class => $at) { // the deleted file no longer refers to anything
            if (!($uses[$class] = array_values(array_filter($at, fn($r) => !str_starts_with($r, "$f:"))))) unset($uses[$class]);
        }
        $dropped[] = "DROPPED  $fqcn  (a plugin that uses " . implode(', ', array_unique($gone)) . "): $f deleted, <plugin> removed from " . implode(', ', array_keys($edits));
    }
}
$lines = [];
foreach ($uses as $class => $at) {
    if (!$now($class) && (!$was || $was($class))) {
        $lines[] = ($was ? 'GONE  ' : 'NOTFOUND  ') . "$class  <- $at[0]" . (count($at) > 1 ? ' (+' . (count($at) - 1) . ' more places)' : '');
    }
}
$lines = array_merge($lines, $dropped);
$text = implode("\n", $lines) . ($lines ? "\n" : '');
isset($argv[2]) ? file_put_contents($argv[2], $text) : print($text);
fwrite(STDERR, sprintf("missing classes: %d of %d referenced class names %s%s\n", count($lines) - count($dropped), count($uses),
    $was ? 'resolved with vendor_orig and do not resolve with vendor' : 'do not resolve (no vendor_orig: also names that never did)',
    isset($argv[2]) ? " -> $argv[2]" : ''));
