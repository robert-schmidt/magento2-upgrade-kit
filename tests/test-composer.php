<?php
/**
 * Regression checks for bin/composer-sync.php (no network: every root composer.json it needs is in data/ or a fixture).
 *   php tests/test-composer.php     exit 0 = all passed
 */
$kit = dirname(__DIR__);
$fx = __DIR__ . '/fixtures/composer';
$tmp = sys_get_temp_dir() . '/kit-composer-' . getmypid();
$fails = 0;

function check(bool $ok, string $name, string $detail = ''): void
{
    global $fails;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "\n     $detail") . "\n";
    if (!$ok) $fails++;
}
function copyTree(string $from, string $to): void
{
    @mkdir($to, 0777, true);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $f) {
        $dest = $to . substr($f->getPathname(), strlen($from));
        $f->isDir() ? @mkdir($dest, 0777, true) : copy($f->getPathname(), $dest);
    }
}
function rmTree(string $dir): void
{
    if (!is_dir($dir)) return;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($dir);
}
function sync(string $kit, string $composerJson, string $target, string $php, bool $dry = false): array
{
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$kit/bin/composer-sync.php") . ' ' . escapeshellarg($composerJson)
        . ' ' . escapeshellarg($target) . ' ' . escapeshellarg($php) . ($dry ? ' --dry-run' : '') . ' 2>&1';
    exec($cmd, $out, $rc);
    return [implode("\n", $out), $rc];
}
register_shutdown_function(fn() => rmTree($tmp));
putenv('CUSTOM_PATHS=app/code');

// --- 1. a project template with dropped laminas packages, 2.4.7-p10 -> 2.4.8-p5
copyTree("$fx/project", "$tmp/project");
$file = "$tmp/project/composer.json";
$before = json_decode(file_get_contents($file));
[$out, $rc] = sync($kit, $file, '2.4.8-p5', '~8.4.0');
check($rc === 0, 'sync exits 0', $out);
$raw = file_get_contents($file);
$after = json_decode($raw);
$assoc = json_decode($raw, true);

// F7: structure preserved
check(preg_match_all('/\[\]/', $raw) === 2, 'only the two empty lists of the original are written as []', $raw);
check(str_contains($raw, '"require-dev": {}'), 'require-dev emptied by the sync stays an object {}');
foreach (['suggest', 'conflict', 'scripts'] as $k) check(str_contains($raw, "\"$k\": {}"), "empty object \"$k\" stays {}");
check(str_contains($raw, '"allow-plugins": {}') && str_contains($raw, '"patches": {}'), 'nested empty objects stay {}');
check($after->autoload->files === [] && $after->autoload->{'exclude-from-classmap'} === [], 'empty lists stay []');
check(!property_exists($after, 'version'), 'no "version" key added when the project has none');
check(array_keys((array)$before) === array_keys((array)$after), 'top-level key order unchanged');
check(json_encode($before->autoload) === json_encode($after->autoload) && json_encode($before->extra) === json_encode($after->extra)
    && json_encode($before->repositories) === json_encode($after->repositories), 'untouched sections are identical');
check(($assoc['config']['platform']['php'] ?? null) === '8.4.0', 'config.platform.php set');
check(($assoc['require']['magento/product-community-edition'] ?? null) === '2.4.8-p5' && ($assoc['require']['php'] ?? null) === '~8.4.0', 'metapackage + php set');

// F8: dropped packages are removed only when provably unused
check(isset($assoc['require']['laminas/laminas-mail']) && preg_match('~keep +\[require\] laminas/laminas-mail .*Mailer\.php~', $out) === 1, 'F8 laminas-mail kept: imported by custom code', $out);
check(isset($assoc['require']['laminas/laminas-db']) && preg_match('~keep +\[require\] laminas/laminas-db .*Report\.php~', $out) === 1, 'F8 laminas-db kept: custom code uses its old Zend\\ name', $out);
check(isset($assoc['require']['laminas/laminas-file']) && preg_match('~WARN +\[require\] laminas/laminas-file .*not installed~', $out) === 1, 'F8 laminas-file kept with WARN: not installed, cannot check', $out);
check(!isset($assoc['require']['laminas/laminas-oauth']) && str_contains($out, 'remove  [require] laminas/laminas-oauth'), 'F8 unused laminas-oauth removed (psr-4)', $out);
check(!isset($assoc['require-dev']['lusitanian/oauth']), 'F8 unused lusitanian/oauth removed (psr-0)');
check(!isset($assoc['require-dev']['sebastian/phpcpd']), 'F8 unused sebastian/phpcpd removed (namespace from its classmap files)');
check(array_keys($assoc['require'])[0] === 'php', 'sort-packages: changed require section sorted with php first');

// credentials / repositories never printed; unused vcs repo reported by position
check(!str_contains($out, 'secret') && !str_contains($out, 'example.com') && !str_contains($out, 'user:'), 'no repository URL or credential in the output', $out);
check(preg_match('/WARN unused VCS repositories: .*entry #3 \(type vcs\) provide/', $out) === 1 && !str_contains($out, '#4'), 'unused vcs repo #3 reported, used one (#4, ssh form) not', $out);

// idempotent: a second run is a no-op
$snapshot = file_get_contents($file);
[$out2, $rc2] = sync($kit, $file, '2.4.8-p5', '~8.4.0');
check($rc2 === 0 && str_contains($out2, 'nothing to do') && file_get_contents($file) === $snapshot, 'second run: nothing to do, file unchanged', $out2);
[$out3, $rc3] = sync($kit, $file, '2.4.7-p10', '~8.3.0', true);
check($rc3 === 0 && str_contains($out3, 'nothing to do'), 'older target: nothing to do', $out3);

// F8 without vendor/: nothing is removed
copyTree("$fx/project", "$tmp/novendor");
rmTree("$tmp/novendor/vendor");
[$out, $rc] = sync($kit, "$tmp/novendor/composer.json", '2.4.8-p5', '~8.4.0', true);
check($rc === 0 && !str_contains($out, 'remove  [') && preg_match('~WARN +\[require\] laminas/laminas-oauth~', $out) === 1, 'F8 no vendor/: dropped packages kept with WARN', $out);
check(json_decode(file_get_contents("$tmp/novendor/composer.json")) == json_decode(file_get_contents("$fx/project/composer.json")), '--dry-run writes nothing');

// --- 2. F23: overrides fall back to the nearest lower patch of the same release (2.4.9-p1 -> overrides-2.4.9.json),
// also when the kit lives in a directory with glob characters in its name
$k2 = "$tmp/kit [v2]";
copyTree("$kit/bin", "$k2/bin");
copyTree("$kit/data", "$k2/data");
copy("$kit/data/magento2-root-2.4.9.json", "$k2/data/magento2-root-2.4.9-p1.json");
file_put_contents("$k2/data/overrides-2.4.9-p2.json", '{"require": {"dompdf/dompdf": "^99.0"}}');   // newer than the target: ignored
copyTree("$fx/p1", "$tmp/p1");
$expected = json_decode(file_get_contents("$kit/data/overrides-2.4.9.json"), true)['require']['dompdf/dompdf'];
[$out, $rc] = sync($k2, "$tmp/p1/composer.json", '2.4.9-p1', '~8.5.0');
$p1 = json_decode(file_get_contents("$tmp/p1/composer.json"), true);
check($rc === 0 && ($p1['require']['dompdf/dompdf'] ?? null) === $expected && str_contains($out, '(data/overrides-2.4.9.json)'), "F23 2.4.9-p1 uses overrides-2.4.9.json (dompdf $expected)", $out);
check(($p1['version'] ?? null) === '2.4.9-p1' && str_contains($out, 'set     version: 2.4.8 -> 2.4.9-p1'), 'existing "version" of the base release follows the target, with a set line', $out);
check(!array_key_exists('require-dev', $p1), 'no require-dev section added');

// --- a level the kit ships no root file for: the copy in TOOLS_DIR is used and nothing is written into the kit
// (the kit directory may be files committed in a project: a download there is an untracked file in that project)
$k3 = "$tmp/kit3";
copyTree("$kit/bin", "$k3/bin");
copyTree("$kit/data", "$k3/data");
@mkdir("$tmp/tools3");
copy("$kit/data/magento2-root-2.4.9.json", "$tmp/tools3/magento2-root-2.4.9-p7.json");
copyTree("$fx/p1", "$tmp/p3");
$before = scandir("$k3/data");
putenv("TOOLS_DIR=$tmp/tools3");
[$out, $rc] = sync($k3, "$tmp/p3/composer.json", '2.4.9-p7', '~8.5.0');
putenv('TOOLS_DIR');
check($rc === 0 && scandir("$k3/data") === $before && str_contains($out, '2.4.9-p7'), 'a root composer.json the kit does not ship is read from TOOLS_DIR; data/ is not written to', $out);
// an override never lowers a constraint that already names a version at or above it
copyTree("$fx/p1", "$tmp/p1new");
$p1new = json_decode(file_get_contents("$tmp/p1new/composer.json"), true);
$p1new['require']['dompdf/dompdf'] = '^2.0 || ^4.0';
file_put_contents("$tmp/p1new/composer.json", json_encode($p1new, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
[$out, $rc] = sync($kit, "$tmp/p1new/composer.json", '2.4.9', '~8.5.0');
check($rc === 0 && json_decode(file_get_contents("$tmp/p1new/composer.json"), true)['require']['dompdf/dompdf'] === '^2.0 || ^4.0'
    && str_contains($out, 'keep    [require] dompdf/dompdf: ^2.0 || ^4.0 (already at or above') && !str_contains($out, 'override['), 'an override does not lower "^2.0 || ^4.0" to its ^3.1', $out);

// --- 3. F8: a dropped package used only through a namespace import, a group use or a symlinked module is kept
copyTree("$fx/names", "$tmp/names");
$linked = symlink('../../../modules/Acme_Linked', "$tmp/names/app/code/Acme/Linked");   // module linked into app/code
[$out, $rc] = sync($kit, "$tmp/names/composer.json", '2.4.8-p5', '~8.4.0', true);
check($rc === 0, 'names: sync exits 0', $out);
foreach (['mail' => 'Sender.php', 'mime' => 'Sender.php', 'db' => 'Select.php', 'server' => 'Select.php'] as $p => $in) {
    check(preg_match("~keep +\\[require\\] laminas/laminas-$p .*$in~", $out) === 1, "F8 laminas-$p kept: " . ($in === 'Sender.php' ? '`use Laminas\\' . ucfirst($p) . '` (namespace import)' : 'group use `use Laminas\\{...}`'), $out);
}
if ($linked) check(preg_match('~keep +\[require\] laminas/laminas-oauth .*Linked/Model/Client\.php~', $out) === 1, 'F8 laminas-oauth kept: used in a symlinked module dir', $out);
check(str_contains($out, 'remove  [require] laminas/laminas-file'), 'F8 unused laminas-file still removed (group use expanded, not a blanket keep)', $out);

// remote patch URLs: neither user:pw@ nor a query-string token is printed
check(!str_contains($out, 'hunter2') && !str_contains($out, 'SECRETTOKEN') && !str_contains($out, 'private_token') && !str_contains($out, '9secret'), 'no credential of a patch URL in the output', $out);
check(str_contains($out, 'Fix A -> https://gitlab.example.com/api/v4/projects/7/repository/files/a.patch/raw?***')
    && str_contains($out, 'Fix B -> https://***@raw.example.com/') && str_contains($out, 'Fix C -> patches/composer/c.patch')
    && str_contains($out, 'Fix D -> https://***@raw.example.com/acme/patches/d.patch'), 'patch URLs listed with the secret parts masked (also a password with a raw "@")', $out);

// an unreadable directory under CUSTOM_PATHS: no fatal, and nothing is removed (its use can't be checked)
copyTree("$fx/names", "$tmp/locked");
@mkdir("$tmp/locked/app/code/Acme/Locked/Model", 0777, true);
chmod("$tmp/locked/app/code/Acme/Locked", 0);
if (!is_readable("$tmp/locked/app/code/Acme/Locked")) {   // root reads it anyway: nothing to test then
    [$out, $rc] = sync($kit, "$tmp/locked/composer.json", '2.4.8-p5', '~8.4.0', true);
    check($rc === 0 && !str_contains($out, 'Fatal') && str_contains($out, 'Project-only packages'), 'unreadable dir: sync runs to the end', $out);
    check(!str_contains($out, 'remove  [') && preg_match('~WARN +\[require\] laminas/laminas-file .*could not be read \(e\.g\. app/code/Acme/Locked\)~', $out) === 1, 'unreadable dir: unused laminas-file kept with WARN', $out);
}
chmod("$tmp/locked/app/code/Acme/Locked", 0755);

// "*" on a project-only package is held at the locked major; a package from a path repository keeps "*"
@mkdir("$tmp/star", 0777, true);
file_put_contents("$tmp/star/composer.json", json_encode(['name' => 'acme/shop', 'version' => '1.4.0', 'require' => ['magento/product-community-edition' => '2.4.7-p10',
    'acme/loose' => '*', 'acme/zero' => '*', 'acme/local' => '*', 'acme/unlocked' => '*', 'acme/dev' => '*', 'acme/tiny' => '*',
    'acme/lib-db' => '*', 'acme/lib-mvc' => '*', 'acme/log-impl' => '*', 'symfony/mailer' => '*']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
file_put_contents("$tmp/star/composer.lock", json_encode(['packages' => [['name' => 'acme/loose', 'version' => 'v4.29.1'], ['name' => 'acme/zero', 'version' => '0.12.43'],
    ['name' => 'acme/local', 'version' => '1.2.0', 'dist' => ['type' => 'path', 'url' => 'packages/local']], ['name' => 'acme/dev', 'version' => 'dev-master'],
    ['name' => 'acme/tiny', 'version' => '0.0.5'], ['name' => 'symfony/mailer', 'version' => 'v5.4.45'],
    ['name' => 'acme/fork', 'version' => '3.22.1', 'provide' => ['acme/lib-db' => '2.22.1', 'acme/log-impl' => '1.0|2.0'], 'replace' => ['acme/lib-mvc' => '^3.8']]], 'packages-dev' => []]));
[$out, $rc] = sync($kit, "$tmp/star/composer.json", '2.4.8-p5', '~8.4.0');
$star = json_decode(file_get_contents("$tmp/star/composer.json"), true);
$req = $star['require'];
check($rc === 0 && $req['acme/loose'] === '^4.29' && $req['acme/zero'] === '^0.12' && str_contains($out, 'pin     [require] acme/loose: * -> ^4.29'),
    '"*" on a project-only package is held at the locked major.minor', $out);
check($req['acme/local'] === '*' && $req['acme/unlocked'] === '*' && $req['acme/dev'] === '*', '"*" stays for a path-repository package, one not in the lock and a dev version', $out);
check($req['acme/tiny'] === '^0.0.5' && str_contains($out, 'pin     [require] acme/tiny: * -> ^0.0.5'), '"*" locked at 0.0.5 is held at ^0.0.5 (^0.0 would allow 0.0.9)', $out);
check($req['acme/lib-db'] === '^2.22' && $req['acme/lib-mvc'] === '*' && $req['acme/log-impl'] === '*',
    '"*" on a name the lock only provides (2.22.1) is held at ^2.22; a provided/replaced constraint ("^3.8", "1.0|2.0") pins nothing', $out);
check($req['symfony/mailer'] === '^6.4' && str_contains($out, "update  [require] symfony/mailer: * -> ^6.4  <-- project pin overridden (new in Adobe's 2.4.8-p5)")
    && !str_contains($out, 'pin     [require] symfony/mailer') && !preg_match('~Project-only.*symfony/mailer~s', $out), 'a "*" package the target newly requires takes its constraint, not the old major', $out);
check($star['version'] === '1.4.0' && str_contains($out, "keep    version: 1.4.0 (not Magento's 2.4.7-p10"), 'a project\'s own "version" is kept, with a keep line', $out);

echo $fails ? "\n$fails check(s) failed\n" : "\nall composer-sync checks passed\n";
exit($fails ? 1 : 0);
