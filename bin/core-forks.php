<?php
/**
 * Ports project customizations of CORE files onto the new vendor version with a 3-way merge.
 * Run from the Magento root AFTER `composer update`, with the pre-update vendor copied to vendor_orig/
 * (steps/20 and 30 do that).
 *
 *   php core-forks.php --snapshot <magento-root> <dir>          BEFORE composer update (see 2.)
 *   php core-forks.php <magento-root> <out-dir> [--pre=<dir>]   after composer update
 *
 * Covers two kinds of customization:
 *  1. classmap forks: composer.json "exclude-from-classmap": ["vendor/x/File.php"] + "classmap": ["lib/forks/.../File.php"]
 *     (directory entries and * / ** patterns are expanded, forks are paired by class name)
 *     -> fork = your file, old = vendor_orig/x/File.php, new = vendor/x/File.php
 *  2. files deployed from magento/magento2-base (setup/src, pub/errors, app/bootstrap.php, bin/magento, ...).
 *     With "magento-force": "override", composer update re-deploys vendor's copy over your edit BEFORE this script
 *     runs, so "yours" is taken from, in this order:
 *       --pre=<dir>  the --snapshot taken before the update: every deployed file that differed from the installed
 *                    magento2-base copy, plus manifest.json. Required when the root is not a git checkout.
 *       git          `git show HEAD:<path>`
 *       neither      the working file. Edits composer already overwrote are invisible then: the summary starts
 *                    with a WARN.
 *     old = vendor_orig/magento/magento2-base/<src>, new = vendor/magento/magento2-base/<src>
 * For each: writes <out>/<name>.upstream.diff and <out>/<name>.merged (conflicts marked).
 *  3. leftovers: PHP files in a directory packages deploy into, in a namespace those packages use there, that no
 *     installed package ships (old or new): one ORPHAN row, the paths in <out>/orphans.txt. Only files with a
 *     Magento/Adobe copyright header that nothing of yours uses (CUSTOM_PATHS, app/etc, composer.json files/classmap,
 *     the other files there): a KEPT row names each other one and why. Every PHP file in those
 *     directories that no package ships, whatever its namespace, goes to <out>/unshipped-php.txt (steps 20/30 lint them).
 * SUMMARY.txt rows: MERGE / CONFL (upstream changed), KEEP (yours differs, upstream unchanged), OK, GONE, SKIP,
 * ORPHAN, KEPT, ERROR, ????. "composer overwrote it: restore <name>.merged" = the deployed file is now the new vendor copy, not yours.
 * Binary files (images) are not merged: if upstream changed one you also changed, CONFL "binary", <name>.merged = yours.
 * The merge runs `git merge-file`, or `diff3 -m` + `diff -u` (diffutils) where git is not installed.
 * Nothing in the project is modified: copy the .merged file over your fork after review.
 */
$args = array_slice($argv, 1);
$snapshot = in_array('--snapshot', $args, true);
$pre = null;
foreach ($args as $a) if (str_starts_with($a, '--pre=')) $pre = rtrim(substr($a, 6), '/');
[$root, $out] = array_values(array_filter($args, fn($a) => !str_starts_with($a, '--'))) + [null, null];
if (!$root || !$out) {
    fwrite(STDERR, "usage: php core-forks.php --snapshot <magento-root> <dir>             (before composer update)\n"
        . "       php core-forks.php <magento-root> <out-dir> [--pre=<snapshot-dir>]  (after composer update)\n");
    exit(2);
}
if (!is_dir($root)) { fwrite(STDERR, "$root is not a directory\n"); exit(2); }
$root = rtrim(realpath($root), '/');

function content(string $file): ?string
{
    return is_file($file) ? file_get_contents($file) : null;
}

// every file magento2-base deploys: project path => path inside the package (extra.map, directories expanded)
function deployed(string $base): array
{
    $files = [];
    foreach (json_decode((string)@file_get_contents("$base/composer.json"), true)['extra']['map'] ?? [] as [$src, $dest]) {
        $src = trim($src, '/'); $dest = trim($dest, '/');
        if (is_file("$base/$src")) { $files[$dest] = $src; continue; }
        if (!is_dir("$base/$src")) continue;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$base/$src", FilesystemIterator::SKIP_DOTS)) as $f) {
            if (!$f->isFile()) continue;
            $rel = substr($f->getPathname(), strlen("$base/$src") + 1);
            $files["$dest/$rel"] = "$src/$rel";
        }
    }
    return $files;
}

if ($snapshot) {
    $dir = rtrim($out, '/');
    if (is_file("$dir/manifest.json")) {
        // a re-run after composer update would see the overwritten files: the existing snapshot may be the only copy
        fwrite(STDERR, "snapshot kept: $dir/manifest.json already exists (it may be the only copy of edits composer has overwritten since). Delete $dir to take a new one.\n");
        exit(0);
    }
    $base = "$root/vendor/magento/magento2-base";
    if (!is_file("$base/composer.json")) fwrite(STDERR, "note: $base is not installed, so nothing is deployed from it: empty snapshot\n");
    @mkdir($dir, 0777, true);
    $files = [];
    foreach (deployed($base) as $dest => $src) {
        $mine = content("$root/$dest"); $theirs = file_get_contents("$base/$src");
        if ($mine === null || $mine === $theirs) continue;
        @mkdir(dirname("$dir/$dest"), 0777, true);
        file_put_contents("$dir/$dest", $mine);
        $files[$dest] = ['src' => $src, 'base_sha1' => sha1($theirs)];
    }
    ksort($files);
    $version = json_decode((string)@file_get_contents("$base/composer.json"), true)['version'] ?? null;
    file_put_contents("$dir/manifest.json", json_encode(['magento2-base' => $version, 'files' => $files], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    echo "snapshot: " . count($files) . " deployed file(s) differ from magento2-base" . ($version ? " $version" : '') . " -> $dir\n";
    foreach ($files as $dest => $_) echo "  $dest\n";
    exit(0);
}

if (!is_dir("$root/vendor_orig")) { fwrite(STDERR, "$root/vendor_orig missing: copy vendor/ there before composer update\n"); exit(1); }
$has = fn(string $bin) => trim((string)shell_exec('command -v ' . escapeshellarg($bin) . ' 2>/dev/null')) !== '';
define('USE_GIT', $has('git'));
if (!USE_GIT && !($has('diff3') && $has('diff'))) {
    fwrite(STDERR, "core-forks.php needs git (git merge-file) or diffutils (diff3 and diff) on PATH for the 3-way merge; none was found\n");
    exit(1);
}
$preFiles = null;
if ($pre !== null) {
    $preFiles = json_decode((string)@file_get_contents("$pre/manifest.json"), true)['files'] ?? null;
    if (!is_array($preFiles)) { fwrite(STDERR, "--pre=$pre: no manifest.json there (take it with --snapshot before composer update)\n"); exit(2); }
}
@mkdir($out, 0777, true);

function classOf(string $file): ?string
{
    if (!is_file($file)) return null;
    $ns = ''; $t = token_get_all(file_get_contents($file)); $prev = null;
    foreach ($t as $i => $tok) {
        if (!is_array($tok)) { $prev = $tok; continue; }
        if (in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) continue;
        if ($tok[0] === T_NAMESPACE) {
            for ($j = $i + 1; isset($t[$j]) && $t[$j] !== ';' && $t[$j] !== '{'; $j++) $ns .= is_array($t[$j]) ? trim($t[$j][1]) : '';
        }
        // not Foo::class, not `new class`
        if (in_array($tok[0], [T_CLASS, T_INTERFACE, T_TRAIT], true) && $prev !== T_DOUBLE_COLON && $prev !== T_NEW) {
            for ($j = $i + 1; isset($t[$j]); $j++) if (is_array($t[$j]) && $t[$j][0] === T_STRING) return ltrim("$ns\\{$t[$j][1]}", '\\');
        }
        $prev = $tok[0];
    }
    return null;
}

// a composer classmap / exclude-from-classmap entry -> files below $dir: a file, a directory (its PHP files), or a
// pattern where * matches inside one path segment and ** across segments
function expand(string $dir, string $entry): array
{
    $entry = trim($entry, '/');
    if (!str_contains($entry, '*') && is_file("$dir/$entry")) return [$entry];
    $literal = [];
    foreach (explode('/', $entry) as $seg) { if (str_contains($seg, '*')) break; $literal[] = $seg; }
    $start = rtrim("$dir/" . implode('/', $literal), '/');
    if (!is_dir($start)) return [];
    $re = '#^' . strtr(preg_quote($entry, '#'), ['\*\*' => '.*', '\*' => '[^/]*']) . '(/|$)#';
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($start, FilesystemIterator::SKIP_DOTS)) as $f) {
        $rel = substr($f->getPathname(), strlen($dir) + 1);
        if ($f->isFile() && preg_match('/\.(php|inc)$/', $rel) && preg_match($re, $rel)) $files[] = $rel;
    }
    sort($files);
    return $files;
}

// $deployed: the file composer deployed now (marshalled files only; null for classmap forks)
function merge(string $name, string $forkCode, string $old, string $new, string $out, ?string $deployed = null): string
{
    if (!is_file($old)) return "SKIP  $name: not in vendor_orig";
    if (!is_file($new)) return "GONE  $name: removed upstream in the new version -> fork is now dead code or must be re-homed";
    $safe = str_replace('/', '__', $name);
    $oldCode = file_get_contents($old); $newCode = file_get_contents($new);
    // only while the deployed file is composer's new copy: once restored (or edited again) a re-run must not ask again
    $restore = $deployed === $newCode && $deployed !== $forkCode ? " - composer overwrote it: restore $safe.merged" : '';
    if ($oldCode === $newCode) {
        if ($deployed === null) return "OK    $name: upstream unchanged";
        if ($restore) file_put_contents("$out/$safe.merged", $forkCode);
        return "KEEP  $name: yours differs, upstream unchanged$restore";
    }
    // binary (images under pub/errors, lib/web, ...): a text merge truncates or fails, so hand over your copy unmerged
    if (str_contains($forkCode . $oldCode . $newCode, "\0")) {
        file_put_contents("$out/$safe.merged", $forkCode);
        return "CONFL $name: binary, upstream changed and yours differs -> pick one by hand ($safe.merged = yours)$restore";
    }
    $o = escapeshellarg($old); $n = escapeshellarg($new);
    exec((USE_GIT ? 'git diff --no-index --no-color ' : 'diff -u ') . "$o $n > " . escapeshellarg("$out/$safe.upstream.diff"));
    $tmp = tempnam(sys_get_temp_dir(), 'fork');
    file_put_contents($tmp, $forkCode);
    $labels = ' -L yours -L ' . escapeshellarg('old vendor') . ' -L ' . escapeshellarg('new vendor') . ' ';
    exec((USE_GIT ? 'git merge-file -p --diff3' : 'diff3 -m -E') . $labels . escapeshellarg($tmp) . " $o $n > " . escapeshellarg("$out/$safe.merged"), $_, $rc);
    unlink($tmp);
    // git merge-file: number of conflicts (capped at 127), 255 on error. diff3: 0 clean, 1 conflicts, 2 trouble.
    $conflicts = USE_GIT ? ($rc <= 127 ? $rc : -1)
        : ($rc === 0 ? 0 : ($rc === 1 ? preg_match_all('/^<<<<<<< /m', (string)file_get_contents("$out/$safe.merged")) : -1));
    if ($conflicts < 0) return "ERROR $name: 3-way merge failed (" . (USE_GIT ? 'git merge-file' : 'diff3') . " exit $rc)";
    return ($conflicts === 0 ? "MERGE $name: upstream changed, merged cleanly -> review $safe.merged"
                             : "CONFL $name: upstream changed, $conflicts conflict(s) -> resolve $safe.merged") . $restore;
}

$c = json_decode(file_get_contents("$root/composer.json"), true);
$lines = [];

// 1. classmap forks, paired by class name
$forkByClass = [];
foreach ($c['autoload']['classmap'] ?? [] as $p) foreach (expand($root, $p) as $f) if ($cls = classOf("$root/$f")) $forkByClass[$cls] = $f;
foreach ($c['autoload']['exclude-from-classmap'] ?? [] as $p) {
    $p = ltrim($p, '/');
    if (!str_starts_with($p, 'vendor/')) continue;
    $rels = array_unique(array_merge(expand("$root/vendor_orig", substr($p, 7)), expand("$root/vendor", substr($p, 7))));
    if (!$rels) { $lines[] = "????  $p: excluded from classmap but matches no file in vendor_orig/ or vendor/"; continue; }
    foreach ($rels as $rel) {
        $cls = classOf("$root/vendor_orig/$rel") ?? classOf("$root/vendor/$rel");
        $fork = $cls ? ($forkByClass[$cls] ?? null) : null;
        if (!$fork) { $lines[] = "????  vendor/$rel: excluded from classmap but no replacement class found in classmap"; continue; }
        $lines[] = merge($rel, file_get_contents("$root/$fork"), "$root/vendor_orig/$rel", "$root/vendor/$rel", $out) . "  (fork: $fork)";
    }
}

// 2. edited files deployed from magento2-base
$base = "$root/vendor_orig/magento/magento2-base";
$inGit = USE_GIT && trim((string)shell_exec('git -C ' . escapeshellarg($root) . ' rev-parse --is-inside-work-tree 2>/dev/null')) === 'true';
$lost = 0; $seen = $yours = [];
foreach (deployed($base) as $dest => $src) {
    $old = "$base/$src"; $new = "$root/vendor/magento/magento2-base/$src";
    $fromWorking = false;
    if (isset($preFiles[$dest])) {
        $seen[$dest] = true;
        $mine = content("$pre/$dest");
        if (isset($preFiles[$dest]['base_sha1']) && sha1_file($old) !== $preFiles[$dest]['base_sha1']) {
            $lines[] = "SKIP  $dest: vendor_orig is not the magento2-base the snapshot was taken against, no 3-way merge possible -> your pre-update copy: $pre/$dest";
            continue;
        }
    } else {
        $head = $inGit ? shell_exec('git -C ' . escapeshellarg($root) . ' show HEAD:./' . escapeshellarg($dest) . ' 2>/dev/null') : null;
        $mine = is_string($head) && $head !== '' ? $head : null;
        // no snapshot and not committed: the working file, which composer may already have overwritten
        if ($mine === null && $preFiles === null) { $mine = content("$root/$dest"); $fromWorking = true; }
    }
    if ($mine === null || ($mine === '' && !isset($preFiles[$dest]))) continue; // an emptied file in the snapshot is an edit
    if ($fromWorking && $mine === content($new)) { $lost++; continue; } // composer's copy: an edit, if there was one, is gone
    if ($mine === file_get_contents($old)) continue;                    // not customized
    $yours[$dest] = $mine; // 3. may not delete a leftover your edit uses
    $lines[] = merge($dest, $mine, $old, $new, $out, content("$root/$dest") ?? '')
        . "  (marshalled from magento2-base: composer install with magento-force=override re-deploys vendor's copy over your edit)";
}
foreach (array_diff_key($preFiles ?? [], $seen) as $dest => $_) {
    $lines[] = "SKIP  $dest: in the --pre snapshot but not deployed by vendor_orig's magento2-base -> compare $pre/$dest by hand";
}

// 3. leftovers: PHP files in a directory some package deploys into (extra.map), in a namespace that packages ship there,
// which no installed package ships, before or after the update. Typically core classes of a much older Magento that
// stayed in the project's repository (the Web Setup Wizard under setup/src). Nothing loads them on the old PHP; on the
// new one a deprecated signature in such a file stops setup:di:compile.
// the namespace of the class PHP sees (tokens): a namespace line in a comment is not it
$nsRoot = fn(string $f): string => str_ends_with($f, '.php') && str_contains($cls = (string)classOf($f), '\\') ? strstr($cls, '\\', true) : '';
$shipped = function (string $vendor) use ($nsRoot): array { // [deployed dir => [namespace root => 1]], [project path => 1]
    $dirs = $files = [];
    foreach (glob("$vendor/*/*/composer.json") ?: [] as $cj) {
        foreach (json_decode((string)file_get_contents($cj), true)['extra']['map'] ?? [] as [$src, $dest]) {
            $from = dirname($cj) . '/' . trim($src, '/'); $dest = trim($dest, '/');
            if (!is_dir($from)) { $files[$dest] = 1; continue; }
            $dirs[$dest] ??= [];
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS)) as $f) {
                if (!$f->isFile()) continue;
                $files[$dest . substr($f->getPathname(), strlen($from))] = 1;
                if ($r = $nsRoot($f->getPathname())) $dirs[$dest][$r] = 1;
            }
        }
    }
    return [$dirs, $files];
};
[$deployDirs, $nowShipped] = $shipped("$root/vendor");
[, $wasShipped] = $shipped("$root/vendor_orig");
$unshipped = $cand = [];
foreach ($deployDirs as $dir => $roots) {
    if (!$roots || !is_dir("$root/$dir") || preg_match('#^(dev|generated|var|vendor)(/|$)#', $dir)) continue;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS)) as $f) {
        $rel = substr($f->getPathname(), strlen($root) + 1);
        if (!$f->isFile() || !str_ends_with($rel, '.php') || isset($nowShipped[$rel]) || isset($wasShipped[$rel])) continue;
        $unshipped[] = $rel; // yours or a leftover in another namespace: steps 20/30 lint these on the new PHP
        if (isset($roots[$nsRoot($f->getPathname())])) $cand[$rel] = classOf($f->getPathname());
    }
}
// DELETE_ORPHANS=1 deletes what orphans.txt lists, so a file goes there only with proof that it is core's and unused: a
// Magento/Adobe copyright header, not under CUSTOM_PATHS or a composer.json files/classmap entry, its class (or its
// Factory/Proxy) named nowhere in CUSTOM_PATHS or app/etc, its short name in no file here that stays and in no deployed
// file you edited. Each other one gets a KEPT row with the reason.
$why = [];
$custom = preg_split('/\s+/', trim((string)(getenv('CUSTOM_PATHS') ?: 'app/code')), -1, PREG_SPLIT_NO_EMPTY);
$keep = array_fill_keys($custom, 'it is under CUSTOM_PATHS');
foreach (['autoload', 'autoload-dev'] as $k) foreach (['files', 'classmap'] as $t) foreach ((array)($c[$k][$t] ?? []) as $p) $keep[explode('*', $p)[0]] = "composer.json $k.$t names it";
foreach ($cand as $rel => $cls) {
    foreach ($keep as $p => $w) if (($p = trim($p, '/')) === '' || str_starts_with("$rel/", "$p/")) $why[$rel] ??= $w;
    if (!preg_match('/Copyright.*(Magento|Adobe)|See COPYING\.txt for license details/i', (string)file_get_contents("$root/$rel", false, null, 0, 4096))) $why[$rel] ??= 'it has no Magento/Adobe copyright header';
}
require_once __DIR__ . '/missing-classes.php'; // references(): also each name of a group import (use A\{B, C})
$named = []; // qualified names in your files, also in strings ('A\\B') => the first file
foreach ($cand ? [...$custom, 'app/etc'] : [] as $d) {
    if (!is_dir("$root/$d")) continue;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$d", FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS)) as $f) {
        if (!preg_match('/\.(php|phtml|xml)$/', $f->getFilename())) continue;
        preg_match_all('~\w+(?:\\\\+\w+)+~', (string)file_get_contents($f->getPathname()), $m);
        foreach ([...$m[0], ...array_keys(references($f->getPathname()))] as $n) $named[preg_replace('~\\\\+~', '\\', $n)] ??= substr($f->getPathname(), strlen($root) + 1);
    }
}
foreach ($cand as $rel => $cls) foreach ([$cls, "{$cls}Factory", "$cls\\Proxy", "$cls\\Interceptor"] as $n) if (isset($named[$n])) $why[$rel] ??= "$n is named in $named[$n]";
// a file here that stays, or a deployed file you edited, may name a leftover: by its full name, or relative to that
// file's namespace when the leftover is in it (a short name elsewhere is another class): that one stays as well, and so on
$queue = [...array_keys($yours), ...array_diff($unshipped, array_keys(array_diff_key($cand, $why)))];
$re = fn(string $n): string => '~(?<![\w\\\\])\\\\*' . implode('\\\\+', array_map(fn($p) => preg_quote($p, '~'), explode('\\', $n))) . '(?!\w)~';
while (($s = array_shift($queue)) !== null) {
    $src = $yours[$s] ?? (string)file_get_contents("$root/$s");
    $ns = preg_match('/^\s*namespace\s+([\w\\\\]+)\s*[;{]/m', $src, $m) ? "$m[1]\\" : "\0";
    foreach (array_diff_key($cand, $why) as $rel => $cls) {
        if (preg_match($re($cls), $src) || str_starts_with($cls, $ns) && preg_match($re(substr($cls, strlen($ns))), $src)) { $why[$rel] = "it is named in $s, which stays"; $queue[] = $rel; }
    }
}
foreach ($why as $rel => $w) $lines[] = "KEPT  $rel: in a core namespace and no package ships it, but $w -> not in orphans.txt, the kit never deletes it";
$orphans = array_keys(array_diff_key($cand, $why));
sort($orphans); sort($unshipped);
file_put_contents("$out/orphans.txt", $orphans ? implode("\n", $orphans) . "\n" : '');
file_put_contents("$out/unshipped-php.txt", $unshipped ? implode("\n", $unshipped) . "\n" : '');
if ($orphans) {
    $lines[] = 'ORPHAN ' . count($orphans) . ' PHP file(s) sit in a directory that packages deploy into, in a namespace those packages use, and no installed package ships them'
        . ' (before or after the update): leftovers of an older version, e.g. ' . $orphans[0] . '. A deprecated signature in one of them stops setup:di:compile on the new PHP.'
        . " List: $out/orphans.txt -> review, then: (cd $root && xargs rm -f < $out/orphans.txt)";
}

sort($lines);
if ($lost) {
    array_unshift($lines, "WARN  $lost file(s) deployed from magento2-base are identical to the new vendor copy and neither committed in git nor in a --pre snapshot:"
        . " composer has already re-deployed them, so if you had edited any of them (bin/magento, setup/src, ...) the edit is gone and cannot be reported here."
        . " Run `php core-forks.php --snapshot <root> <dir>` before composer update and pass --pre=<dir>.");
}
file_put_contents("$out/SUMMARY.txt", implode("\n", $lines) . "\n");
echo implode("\n", $lines), "\n\nfull output: $out\n";
