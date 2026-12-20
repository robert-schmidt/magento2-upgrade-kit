<?php
/**
 * Syncs a root composer.json from one Magento tag to another, keeping project-specific packages.
 * Works for both layouts:
 *  - project template (magento/project-*-edition): only the metapackage + a few plugins are Magento's; the rest is yours
 *  - a copy of the magento/magento2 git-root composer.json (many laminas/symfony/... pins): those pins are synced
 *    to the target tag's git root, so they don't block the update
 *
 *   php composer-sync.php <composer.json> <target-tag> <php-constraint> [--dry-run]
 *   e.g. php composer-sync.php composer.json 2.4.8-p5 "~8.4.0"
 *
 * Base tag = current magento/product-(enterprise|community)-edition version in the file. Already at (or past) the
 * target: nothing to do, so running it twice is harmless.
 * Git-root composer.json per tag is read from ../data/magento2-root-<tag>.json, else fetched from GitHub.
 *
 * For require + require-dev (only the sections the file already has):
 *   key in base & target          -> take target constraint (reports when it overrides a project pin)
 *   key in base, not in target    -> removed (Adobe dropped it), unless your code (CUSTOM_PATHS, default
 *                                    "app/code app/design") still uses a namespace the installed package provides,
 *                                    or vendor/ or an unreadable path can't tell: then kept, and composer why-not decides
 *   key new in target             -> added (git-root copy layout); one the project already requires takes the target
 *                                    constraint (reports when it overrides a project pin)
 *   key only in project           -> kept, listed for manual compatibility check
 *                                    (required as "*": held at the major composer.lock has, e.g. "^4.29", "^0.0.5";
 *                                    also a name the lock only has through provide/replace)
 * Also: php constraint, metapackage version, config.platform.php, "version" (only if the file has one and it names
 * the base release: a project's own version is kept), then data/overrides-<target>.json ({"require": {"pkg": "^x" |
 * null}}; else the nearest lower patch of the same release, e.g. overrides-2.4.9.json for 2.4.9-p1) for project
 * packages that block the target; never to lower a constraint that already names a version at or above the override.
 * Everything else in the file is written back unchanged (empty objects stay {}, key order is kept).
 * Never prints anything from "repositories": URLs there can carry credentials.
 */
[$_, $file, $target, $php] = $argv + [null, null, null, null];
$dry = in_array('--dry-run', $argv, true);
if (!$file || !$target || !$php) { fwrite(STDERR, "usage: php composer-sync.php <composer.json> <target-tag> <php-constraint> [--dry-run]\n"); exit(2); }

function rootFor(string $tag): array
{
    $local = __DIR__ . "/../data/magento2-root-$tag.json";
    if (!is_file($local)) {
        $local = rtrim(getenv('TOOLS_DIR') ?: sys_get_temp_dir(), '/') . "/magento2-root-$tag.json";
        if (!is_file($local)) {
            $ctx = stream_context_create(['http' => ['timeout' => 30]]);
            $json = @file_get_contents("https://raw.githubusercontent.com/magento/magento2/$tag/composer.json", false, $ctx);
            if ($json === false) { fwrite(STDERR, "cannot get magento2 git root composer.json for $tag (put it in data/)\n"); exit(1); }
            @mkdir(dirname($local), 0777, true);
            file_put_contents($local, $json);
        }
    }
    return json_decode(file_get_contents($local), true, flags: JSON_THROW_ON_ERROR);
}

// data/overrides-<target>.json, else the one of the nearest lower patch of the same release (2.4.9-p1 -> 2.4.9)
function overridesFor(string $target): ?string
{
    $line = strtok($target, '-');
    $best = null;
    // listed, not globbed: the kit's own path may contain glob characters ([, *, ?)
    foreach (scandir(__DIR__ . '/../data') ?: [] as $n) {
        if (!preg_match('/^overrides-(' . preg_quote($line, '/') . '(?:-p\d+)?)\.json$/', $n, $m) || version_compare($m[1], $target, '>')) continue;
        if ($best === null || version_compare($m[1], $best[0], '>')) $best = [$m[1], __DIR__ . "/../data/$n"];
    }
    return $best[1] ?? null;
}

// json_decode(assoc) loses the difference between {} and []: give every value that was an object in the original
// file its object form back (an empty require-dev written as [] makes composer reject the file)
function asJson(mixed $new, mixed $orig): mixed
{
    if (!is_array($new)) return $new;
    $wasObject = $orig instanceof stdClass;
    foreach ($new as $k => $v) $new[$k] = asJson($v, $wasObject ? ($orig->{$k} ?? null) : (is_array($orig) ? ($orig[$k] ?? null) : null));
    return $wasObject || ($new !== [] && !array_is_list($new)) ? (object)$new : $new;
}

// .php/.phtml/.xml files under CUSTOM_PATHS, relative to $root. Symlinked directories (modules linked into
// app/code) are followed, each real directory once; directories that can't be read go to $unreadable.
function customFiles(string $root, array &$unreadable): array
{
    $files = $seen = [];
    foreach (preg_split('/\s+/', trim(getenv('CUSTOM_PATHS') ?: 'app/code app/design')) as $p) {
        $abs = str_starts_with($p, '/') ? $p : "$root/$p";
        if (is_file($abs)) { $files[$p] = $abs; continue; }
        if (!is_dir($abs) || isset($seen[realpath($abs)])) continue;
        if (!is_readable($abs) || !is_executable($abs)) { $unreadable[] = $p; continue; }
        $seen[realpath($abs)] = true;
        $it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($abs, FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS),
            function (SplFileInfo $f) use (&$seen, &$unreadable, $p, $abs): bool {
                if (in_array($f->getFilename(), ['.git', 'node_modules'], true)) return false;
                if (!$f->isDir()) return true;
                if (!$f->isReadable() || !$f->isExecutable()) { $unreadable[] = $p . substr($f->getPathname(), strlen($abs)); return false; }
                $real = realpath($f->getPathname());
                if ($real === false || isset($seen[$real])) return false; // symlink loop or already walked
                return $seen[$real] = true;
            }
        ));
        try {
            foreach ($it as $f) if ($f->isFile() && preg_match('/\.(php|phtml|xml)$/', $f->getFilename())) $files[$p . substr($f->getPathname(), strlen($abs))] = $f->getPathname();
        } catch (UnexpectedValueException $e) {
            $unreadable[] = $p; // a directory that passed the checks above still failed to open: the rest of $p is unchecked
        }
    }
    return $files;
}

// Does your code still use a package Adobe dropped? null = no, safe to remove; else [label, reason to keep it].
// The namespaces come from the installed package (vendor/composer/installed.json: psr-4, psr-0, namespaces declared
// in its classmap files); without that nothing is proved and the package stays.
function stillUsed(string $root, array $c, string $pkg): ?array
{
    static $installed = null, $files = null, $unreadable = [];
    $vendor = $root . '/' . ($c['config']['vendor-dir'] ?? 'vendor');
    if ($installed === null) {
        $j = is_file("$vendor/composer/installed.json") ? json_decode(file_get_contents("$vendor/composer/installed.json"), true) : [];
        $installed = [];
        foreach ($j['packages'] ?? $j ?? [] as $p) if (isset($p['name'])) $installed[$p['name']] = $p;
    }
    $p = $installed[$pkg] ?? null;
    if ($p === null) return ['WARN', "kept: it is not installed in vendor/, so its use in your code can't be checked. Remove it if nothing uses it"];
    $ns = array_keys(($p['autoload']['psr-4'] ?? []) + ($p['autoload']['psr-0'] ?? []));
    $dir = realpath("$vendor/composer/" . ($p['install-path'] ?? "../$pkg")) ?: "$vendor/$pkg";
    foreach ((array)($p['autoload']['classmap'] ?? []) as $cm) {
        $paths = is_dir("$dir/$cm") ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$dir/$cm", FilesystemIterator::SKIP_DOTS)) : [new SplFileInfo("$dir/$cm")];
        foreach ($paths as $f) {
            if ($f->isFile() && str_ends_with($f->getFilename(), '.php') && preg_match('/^\s*namespace\s+([\w\\\\]+)\s*[;{]/m', file_get_contents($f->getPathname()), $m)) $ns[] = $m[1] . '\\';
        }
    }
    $needles = $names = [];
    foreach (array_unique($ns) as $n) {
        if ($n === '') continue;
        foreach (str_ends_with($n, '\\') || str_ends_with($n, '_') ? [$n] : [$n . '\\', $n . '_'] as $f) {
            // laminas packages also serve their old Zend\ names (laminas-zendframework-bridge)
            foreach (str_starts_with($f, 'Laminas\\') ? [$f, 'Zend\\' . substr($f, 8)] : [$f] as $x) {
                $needles[] = $x;
                $needles[] = str_replace('\\', '\\\\', $x); // inside PHP strings / di.xml escaping
                if (str_ends_with($x, '\\')) $names[] = rtrim($x, '\\');
            }
        }
    }
    if (!$needles) return ['WARN', "kept: it declares no namespace, so its use in your code can't be checked. Remove it if nothing uses it"];
    $needles = array_unique($needles);
    $names = array_unique($names);
    // the namespace itself, not followed by more of a name: `use Laminas\Mail;`, `use Laminas\Mime as M;`,
    // `namespace Laminas\Mail;` (only namespaces with 2+ segments: a bare "OAuth" or "Twig" is too common a word)
    $alt = [];
    foreach ($names as $x) if (str_contains($x, '\\')) { $alt[] = preg_quote($x, '/'); $alt[] = preg_quote(str_replace('\\', '\\\\', $x), '/'); }
    $bare = $alt ? '/(?<!\w)(?:' . implode('|', $alt) . ')(?!\w)/' : null;
    $files ??= customFiles($root, $unreadable);
    $hits = [];
    foreach ($files as $rel => $abs) {
        $code = @file_get_contents($abs);
        if ($code === false) { $unreadable[] = $rel; continue; }
        if (usesNamespace($code, $needles, $bare, $names)) $hits[] = $rel;
    }
    if ($hits) return ['keep', 'but your code uses it: ' . count($hits) . ' file(s), e.g. ' . implode(', ', array_slice($hits, 0, 3))];
    $unreadable = array_values(array_unique($unreadable));
    return $unreadable ? ['WARN', 'kept: ' . count($unreadable) . ' path(s) under CUSTOM_PATHS could not be read (e.g. ' . implode(', ', array_slice($unreadable, 0, 3)) . "), so its use in your code can't be checked. Remove it if nothing uses it"] : null;
}

function usesNamespace(string $code, array $needles, ?string $bare, array $names): bool
{
    foreach ($needles as $x) if (str_contains($code, $x)) return true;
    if ($bare !== null && preg_match($bare, $code)) return true;
    // names after use/namespace hide the full name from the checks above: group uses
    // (`use Laminas\{Db\Sql\Select, Mail\Message};`) and imports of a parent (`use Laminas as L; new L\Mail\Message()`).
    // Group uses are expanded first; an item that is not a plain name (a comment) leaves the bare prefix, which
    // counts as a parent of everything under it.
    $code = preg_replace_callback('/\buse\s+(?:function\s+|const\s+)?\\\\?([\w\\\\]+)\\\\\s*\{([^}]*)\}/', function (array $m): string {
        $out = [];
        foreach (explode(',', $m[2]) as $item) {
            $i = trim(preg_replace('/^\s*(?:function|const)\s+|\s+as\s+\w+\s*$/', '', $item));
            if ($i !== '') $out[] = preg_match('/^[\w\\\\]+$/', $i) ? "$m[1]\\$i" : $m[1];
        }
        return 'use ' . implode(', ', $out) . ';';
    }, $code) ?? $code;
    if (preg_match_all('/\b(?:use|namespace)\s+(?:function\s+|const\s+)?([^;{(]+)/', $code, $m) === false) return true; // can't tell: keep
    foreach ($m[1] as $list) foreach (explode(',', $list) as $item) {
        $u = trim(preg_replace('/\s+as\s+\w+\s*$/', '', $item), " \t\r\n\\");
        if ($u !== '') foreach ($names as $x) if (str_starts_with("$x\\", "$u\\") || str_starts_with("$u\\", "$x\\")) return true;
    }
    return false;
}

// git-backed repositories no locked package comes from, as "#<position> (type x)": never the URL
function unusedVcsRepos(string $root, array $c): array
{
    if (!is_file("$root/composer.lock") || !is_array($c['repositories'] ?? null)) return [];
    // https://user:pw@host/a/b.git, git@host:a/b.git, ssh://git@host:22/a/b -> host/a/b
    $key = fn(string $url): string => preg_replace(['~^[a-z][a-z0-9+.-]*://~', '~^[^/]*@~', '~^([^/:]+):(\d+/)?~', '~(\.git)?/*$~'], ['', '', '$1/', ''], strtolower(trim($url)));
    $lock = json_decode(file_get_contents("$root/composer.lock"), true) ?: [];
    $from = [];
    foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $p) {
        foreach (['source', 'dist'] as $s) if (is_string($p[$s]['url'] ?? null)) $from[$key($p[$s]['url'])] = true;
    }
    $unused = [];
    $i = 0;
    foreach ($c['repositories'] as $r) {
        $i++;
        if (!is_array($r) || !is_string($r['url'] ?? null) || !in_array($r['type'] ?? '', ['vcs', 'git', 'github', 'gitlab', 'bitbucket', 'git-bitbucket'], true)) continue;
        if (!isset($from[$key($r['url'])])) $unused[] = "#$i (type {$r['type']})";
    }
    return $unused;
}

$raw = file_get_contents($file);
$c = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
$root = dirname(realpath($file));
$meta = isset($c['require']['magento/product-enterprise-edition']) ? 'magento/product-enterprise-edition' : 'magento/product-community-edition';
$baseTag = $c['require'][$meta] ?? null;
if (!$baseTag || !preg_match('/^\d+\.\d+\.\d+(-p\d+)?$/', $baseTag)) { fwrite(STDERR, "$meta must be pinned to an exact version (found: " . var_export($baseTag, true) . ")\n"); exit(1); }
if (version_compare($target, $baseTag, '<=')) { echo "composer.json already requires $meta $baseTag (target $target): nothing to do\n"; exit(0); }
$base = rootFor($baseTag);
$tgt = rootFor($target);
// Layout: a git-root copy carries many of the git root's third-party pins; a project template carries almost none.
$overlap = count(array_filter(array_keys($c['require'] ?? []), fn($p) => isset($base['require'][$p]) && !str_starts_with($p, 'magento/') && str_contains($p, '/')));
$gitRootCopy = $overlap >= 10;
echo "base $baseTag -> target $target (" . ($gitRootCopy ? "git-root copy layout: $overlap pinned libs, syncing all" : "project template layout: only existing entries are updated") . ")\n";

$custom = [];
$resort = ['require' => true]; // php + metapackage always change
foreach (['require', 'require-dev'] as $sec) {
    if (!isset($c[$sec])) continue; // never add a section the project does not have
    $b = $base[$sec] ?? []; $t = $tgt[$sec] ?? []; $o = $c[$sec]; $changed = false;
    foreach ($o as $pkg => $ver) {
        if ($pkg === 'php' || $pkg === $meta || str_starts_with($pkg, 'ext-') || str_starts_with($pkg, 'lib-')) continue;
        if (array_key_exists($pkg, $b)) {
            if (array_key_exists($pkg, $t)) {
                if ($ver !== $t[$pkg]) {
                    $pinned = $ver !== $b[$pkg] ? "  <-- project pin overridden (was $ver, Adobe base had {$b[$pkg]})" : '';
                    echo "  update  [$sec] $pkg: $ver -> {$t[$pkg]}$pinned\n";
                    $o[$pkg] = $t[$pkg];
                    $changed = true;
                }
            } elseif ($why = stillUsed($root, $c, $pkg)) {
                echo str_pad("  $why[0]", 10) . "[$sec] $pkg ($ver): dropped by Adobe in $target, $why[1]\n";
                $custom[] = [$sec, $pkg];
            } else {
                echo "  remove  [$sec] $pkg ($ver): dropped by Adobe in $target\n";
                unset($o[$pkg]);
                $changed = true;
            }
        } elseif (array_key_exists($pkg, $t)) {
            // new in the target: Magento requires it now, so its constraint wins (a "*" held at the old major would block)
            if ($ver !== $t[$pkg]) {
                echo "  update  [$sec] $pkg: $ver -> {$t[$pkg]}  <-- project pin overridden (new in Adobe's $target)\n";
                $o[$pkg] = $t[$pkg];
                $changed = true;
            }
        } else {
            $custom[] = [$sec, $pkg];
        }
    }
    foreach ($gitRootCopy ? $t : [] as $pkg => $ver) {
        if (!array_key_exists($pkg, $b) && !array_key_exists($pkg, $o) && $pkg !== 'php' && !str_starts_with($pkg, 'ext-')) {
            echo "  add     [$sec] $pkg: $ver\n";
            $o[$pkg] = $ver;
            $changed = true;
        }
    }
    // ext-* requirements follow the target too (e.g. ext-ftp added in 2.4.8)
    if ($gitRootCopy && array_filter(array_keys($o), fn($p) => str_starts_with($p, 'ext-'))) {
        foreach ($t as $pkg => $ver) if (str_starts_with($pkg, 'ext-') && !isset($o[$pkg])) { echo "  add     [$sec] $pkg\n"; $o[$pkg] = $ver; $changed = true; }
    }
    if ($changed) $resort[$sec] = true;
    $c[$sec] = $o;
}
// project-specific constraint bumps for this target (found by trial: composer why-not / resolution errors)
// lowest (or highest) version a constraint names; null when it names none ("*", "dev-master")
$named = function (?string $v, bool $high = false): ?string {
    if (!preg_match_all('/(?<![\w.])v?(\d+(?:\.\d+)*)/', (string)$v, $mm)) return null;
    usort($mm[1], 'version_compare');
    return $high ? end($mm[1]) : $mm[1][0];
};
if ($ovFile = overridesFor($target)) {
    $ovName = 'data/' . basename($ovFile);
    foreach (json_decode(file_get_contents($ovFile), true, flags: JSON_THROW_ON_ERROR) as $sec => $pkgs) {
        if ($sec[0] === '_') continue;
        foreach ($pkgs as $pkg => $ver) {
            if (!array_key_exists($pkg, $c[$sec] ?? []) || $c[$sec][$pkg] === $ver) continue; // only bump what the project actually requires
            // never lower: a constraint that already names a version at or above the override's lowest stays
            if ($ver !== null && ($hi = $named($c[$sec][$pkg], true)) !== null && version_compare($hi, $named($ver) ?? '0', '>=')) {
                echo "  keep    [$sec] $pkg: {$c[$sec][$pkg]} (already at or above $ver of $ovName)\n";
                continue;
            }
            echo "  override[$sec] $pkg: " . ($c[$sec][$pkg] ?? '-') . " -> " . ($ver ?? 'removed') . "  ($ovName)\n";
            if ($ver === null) unset($c[$sec][$pkg]); else $c[$sec][$pkg] = $ver;
            $resort[$sec] = true;
        }
    }
}
// A project-only package required as "*" follows `update -W` to any new major: an unrelated change inside an upgrade,
// and a class removed there stops setup:di:compile. Held at the major composer.lock has; packages from a path
// repository keep "*" (their version is whatever the directory says).
// ponytail: "*" only. Other open constraints (>=1.0, @stable) are reported after the update (composer-major-<tag>.txt)
$lock = is_file("$root/composer.lock") ? (json_decode((string)file_get_contents("$root/composer.lock"), true) ?: []) : [];
$locked = [];
foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $lp) {
    if (($lp['dist']['type'] ?? '') === 'path') continue;
    $locked[$lp['name']] = (string)$lp['version'];
    // a name satisfied through provide/replace (one library provided by a fork) is held at the version provided
    foreach (($lp['provide'] ?? []) + ($lp['replace'] ?? []) as $n => $v) if (preg_match('/^v?\d+(\.\d+)+$/', (string)$v)) $locked[$n] ??= (string)$v;
}
foreach ($custom as [$sec, $pkg]) {
    if (($c[$sec][$pkg] ?? null) !== '*' || !preg_match('/^v?(\d+)\.(\d+)(?:\.(\d+))?/', $locked[$pkg] ?? '', $lm)) continue;
    $pin = $lm[1] === '0' && $lm[2] === '0' ? '^0.0.' . ($lm[3] ?? '0') : "^$lm[1].$lm[2]"; // ^0.0 would allow every 0.0.z, each a breaking release
    $c[$sec][$pkg] = $pin;
    echo "  pin     [$sec] $pkg: * -> $pin  (composer.lock has {$locked[$pkg]}; \"*\" lets update -W move it to a new major)\n";
}
echo "  set     php: " . ($c['require']['php'] ?? '(none)') . " -> $php\n";
$c['require']['php'] = $php;
echo "  set     $meta: $baseTag -> $target\n";
$c['require'][$meta] = $target;
// like composer: sorted (php/ext first) only with config.sort-packages, and only the sections that changed
foreach (!empty($c['config']['sort-packages']) ? array_keys($resort) : [] as $sec) {
    uksort($c[$sec], fn($x, $y) => [!($x === 'php'), !str_starts_with($x, 'ext-') && !str_starts_with($x, 'lib-'), $x] <=> [!($y === 'php'), !str_starts_with($y, 'ext-') && !str_starts_with($y, 'lib-'), $y]);
}
// "version" follows Magento only when it is Magento's (the base release, as Adobe's root or an earlier run wrote it)
if (array_key_exists('version', $c)) {
    if (preg_match('/^\d+\.\d+\.\d+(-p\d+)?$/', (string)$c['version']) && strtok((string)$c['version'], '-') === strtok($baseTag, '-')) {
        echo "  set     version: {$c['version']} -> $target\n";
        $c['version'] = $target;
    } else {
        echo "  keep    version: {$c['version']} (not Magento's $baseTag: the project's own)\n";
    }
}
// resolve the lock for the target runtime regardless of the PHP running composer
preg_match('/(\d+\.\d+)/', $php, $m);
$c['config']['platform']['php'] = $m[1] . '.0';
echo "  set     config.platform.php: {$m[1]}.0\n";

echo "\nProject-only packages (check each supports PHP {$m[1]} + $target; composer why-not will tell):\n";
foreach ($custom as [$sec, $pkg]) if (isset($c[$sec][$pkg])) echo "  [$sec] $pkg {$c[$sec][$pkg]}\n";
if (!empty($c['extra']['patches']) && is_array($c['extra']['patches'])) {
    echo "\ncomposer-patches (re-validate against $target; steps 20/30 fail when one no longer applies and say whether it is already in the new code):\n";
    foreach ($c['extra']['patches'] as $pkg => $ps) foreach ((array)$ps as $desc => $p) {
        $p = is_array($p) ? (string)($p['url'] ?? '') : (string)$p;
        // credentials hide in user:pw@ and in the query (?private_token=...): both are masked. The user part ends at the
        // last "@" before the host, like parse_url reads it (a password can hold a raw "@")
        echo "  $pkg: $desc -> " . preg_replace(['~(://)[^/?#\s]*@~', '~[?#].*$~s'], ['$1***@', '?***'], $p) . "\n";
    }
}
$forks = array_filter($c['autoload']['exclude-from-classmap'] ?? [], fn($p) => str_starts_with($p, 'vendor/'));
if ($forks) {
    echo "\nCORE FORKS via exclude-from-classmap + classmap (your copy REPLACES the new vendor file; port upstream changes: bin/core-forks.php):\n  " . implode("\n  ", $forks) . "\n";
}
if ($unused = unusedVcsRepos($root, $c)) {
    $n = count($unused) > 1;
    echo "\nWARN unused VCS repositories: composer.json \"repositories\" entr" . ($n ? 'ies ' : 'y ') . implode(', ', $unused) . ($n ? ' provide' : ' provides') . " no package in composer.lock.\n";
    echo "  composer update still queries each one (GitHub API or git over ssh): slow, and in a container without ssh keys or\n";
    echo "  a GitHub token it fails with \"Could not authenticate against github.com\". Remove them if nothing needs them.\n";
}
if ($dry) { echo "\n(dry run, nothing written)\n"; exit(0); }
$json = json_encode(asJson($c, json_decode($raw)), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
file_put_contents($file, $json . "\n");
echo "\nwritten $file\n";
