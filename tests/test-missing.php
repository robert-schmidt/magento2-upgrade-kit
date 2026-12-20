<?php
// bin/missing-classes.php: a class is listed only when the old vendor tree had it and the new one has not.
$KIT = dirname(__DIR__);
$T = sys_get_temp_dir() . '/kit-missing-' . getmypid();
$put = function (string $f, string $c) use ($T) { @mkdir(dirname("$T/$f"), 0777, true); file_put_contents("$T/$f", $c); };
// Aliased is only a class_alias in a composer 'files' entry of the new vendor
foreach (['vendor_orig' => ['Gone', 'Kept', 'Deep/AlsoGone', 'XmlGone', 'Grouped', 'Aliased'], 'vendor' => ['Kept', 'NewName']] as $v => $classes) {
    $put("$v/composer/autoload_psr4.php", "<?php return ['Acme\\\\Lib\\\\' => [dirname(__DIR__) . '/acme/lib/src'], 'Magento\\\\Setup\\\\' => [dirname(__DIR__, 2) . '/setup/src/Magento/Setup']];");
    $put("$v/composer/autoload_namespaces.php", "<?php return ['' => [dirname(__DIR__, 2) . '/app/code', dirname(__DIR__, 2) . '/generated/code']];");
    foreach ($classes as $c) {
        $put("$v/acme/lib/src/$c.php", "<?php\nnamespace " . rtrim('Acme\Lib\\' . strtr(dirname($c), ['.' => '', '/' => '\\']), '\\') . ";\nclass " . basename($c) . " {}\n");
    }
}
$put('vendor/composer/autoload_files.php', "<?php return ['a1' => dirname(__DIR__) . '/acme/lib/alias.php'];");
$put('vendor/acme/lib/alias.php', "<?php\nclass_alias(\\Acme\\Lib\\NewName::class, 'Acme\\Lib\\Aliased');\n");
// composer's ClassLoader, what unbuildable() uses of it
$put('vendor/composer/ClassLoader.php', <<<'PHP'
<?php
namespace Composer\Autoload;
class ClassLoader {
    private array $psr4 = [], $psr0 = [];
    public function set($prefix, $paths) { $this->psr0[$prefix] = (array)$paths; }
    public function setPsr4($prefix, $paths) { $this->psr4[$prefix] = (array)$paths; }
    public function addClassMap(array $map) {}
    public function register() {
        spl_autoload_register(function ($c) {
            foreach ($this->psr4 as $p => $dirs) foreach (str_starts_with($c, $p) ? $dirs : [] as $d) {
                if (is_file($f = $d . '/' . strtr(substr($c, strlen($p)), '\\', '/') . '.php')) return require $f;
            }
            foreach ($this->psr0[''] ?? [] as $d) if (is_file($f = $d . '/' . strtr($c, '\\', '/') . '.php')) return require $f;
        });
    }
}
PHP);
// the old build's generated/code still has a factory of a removed class
$put('generated/code/Acme/Lib/GoneFactory.php', "<?php\nnamespace Acme\\Lib;\nclass GoneFactory {}\n");
$put('app/code/My/Mod/Model/A.php', <<<'PHP'
<?php
namespace My\Mod\Model;
use Acme\Lib\Gone;
use Acme\Lib\{Kept, Grouped as G};
use My\Mod\NeverExisted;
use function Acme\Lib\gone_function;
class A {
    use SomeTrait;
    public function __construct(\Acme\Lib\GoneFactory $f, \Acme\Lib\KeptFactory $k) { $x = function () use ($f) { return "{$f->a}"; }; }
    public function b() { return new \Acme\Lib\Deep\AlsoGone(); }
}
PHP);
// a class under setup/src that was there when the snapshot was taken and is deleted since (DELETE_ORPHANS)
$put('app/code/My/Mod/Model/UsesSetup.php', "<?php\nnamespace My\\Mod\\Model;\nuse Magento\\Setup\\Model\\Removed;\nclass UsesSetup { public function r() { return new Removed(); } }\n");
$put('setup/src/Magento/Setup/Model/Removed.php', "<?php\nnamespace Magento\\Setup\\Model;\nclass Removed {}\n");
// plugins on types that exist. Dropped with DROP_DEAD_PLUGINS=1: Dead (its constructor needs a removed class) and Ext
// (extends one), each only a <plugin>. Kept, each with a KEPT line: one that is also a preference, one that names the
// removed class only where nothing loads it, one that needs a class the new vendor keeps as an alias, and one named
// somewhere else each (a string, a layout, its Factory, its Proxy, a Test directory, app/etc, a sibling by short name)
$gonePlugin = fn(string $cls, string $more = '') => "<?php\nnamespace My\\Mod\\Plugin;\nclass $cls { public function __construct(\\Acme\\Lib\\Gone \$d) {} $more}\n";
$named = ['Str' => 'app/code/My/Mod/Model/User.php', 'Lay' => 'app/code/My/Mod/view/frontend/layout/default.xml', 'Fac' => 'app/code/My/Mod/Model/Lazy.php',
    'Prx' => 'app/code/My/Mod/etc/di.xml', 'Tst' => 'app/code/My/Test/Model/Child.php', 'Etc' => 'app/etc/di.xml', 'Sib' => 'app/code/My/Mod/Plugin/Sibling.php'];
foreach (['Dead', 'AlsoPreference', ...array_keys($named)] as $cls) $put("app/code/My/Mod/Plugin/$cls.php", $gonePlugin($cls));
$put('app/code/My/Mod/Plugin/Fine.php', "<?php\nnamespace My\\Mod\\Plugin;\nclass Fine { public function __construct(\\Acme\\Lib\\Kept \$d) {} }\n");
$put('app/code/My/Mod/Plugin/NeedsFactory.php', "<?php\nnamespace My\\Mod\\Plugin;\nclass NeedsFactory { public function __construct(\\Acme\\Lib\\GoneFactory \$f) {} }\n"); // only a stale generated/code has it
$put('app/code/My/Mod/Plugin/Ext.php', "<?php\nnamespace My\\Mod\\Plugin;\nclass Ext extends \\Acme\\Lib\\Gone {}\n");
$put('app/code/My/Mod/Plugin/Guard.php', <<<'PHP'
<?php
namespace My\Mod\Plugin;
use Acme\Lib\Gone;
class Guard {
    public function afterGet($s, $r) {
        try { return $r instanceof Gone || class_exists(\Acme\Lib\Gone::class) ? 0 : $r; } catch (\Acme\Lib\GoneException $e) { return $r; }
    }
}
PHP);
$put('app/code/My/Mod/Plugin/Aliasing.php', "<?php\nnamespace My\\Mod\\Plugin;\nclass Aliasing { public function __construct(\\Acme\\Lib\\Aliased \$a) {} }\n");
$put('app/code/My/Mod/Model/User.php', "<?php\nnamespace My\\Mod\\Model;\nclass User { public function u(\$om) { return \$om->get('My\\\\Mod\\\\Plugin\\\\Str'); } }\n");
$put('app/code/My/Mod/view/frontend/layout/default.xml', '<page><block><arguments><argument name="vm" xsi:type="object">My\Mod\Plugin\Lay</argument></arguments></block></page>');
$put('app/code/My/Mod/Model/Lazy.php', "<?php\nnamespace My\\Mod\\Model;\nclass Lazy { public function __construct(\\My\\Mod\\Plugin\\FacFactory \$f) {} }\n");
$put('app/code/My/Test/Model/Child.php', "<?php\nnamespace My\\Test\\Model;\nclass Child extends \\My\\Mod\\Plugin\\Tst {}\n");
$put('app/etc/di.xml', '<config><type name="Some\Core\Thing"><arguments><argument name="e" xsi:type="object">My\Mod\Plugin\Etc</argument></arguments></type></config>');
$put('app/code/My/Mod/Plugin/Sibling.php', "<?php\nnamespace My\\Mod\\Plugin;\nclass Sibling { public function s() { return new Sib(); } }\n");
$kept = ['AlsoPreference', 'Guard', 'Aliasing', ...array_keys($named)];
$plugins = implode("\n", array_map(fn($c) => "        <plugin name=\"" . strtolower($c) . "\" type=\"My\\Mod\\Plugin\\$c\"/>", $kept));
$put('app/code/My/Mod/etc/frontend/di.xml', <<<XML
<config>
    <type name="Some\Core\Subject">
        <plugin name="dead" type="My\Mod\Plugin\Dead" sortOrder="1"/>
    </type>
    <type name="Some\Core\Other">
        <plugin name="fine" type="My\Mod\Plugin\Fine"/>
        <plugin name="ext" type="My\Mod\Plugin\Ext"/>
        <plugin name="needsfactory" type="My\Mod\Plugin\NeedsFactory"/>
$plugins
    </type>
    <preference for="Some\Core\Iface" type="My\Mod\Plugin\AlsoPreference"/>
</config>
XML);
// Ro: declared in two files, one of which cannot be written (a root user can write it anyway: not checked then)
$ro = !function_exists('posix_geteuid') || posix_geteuid() !== 0;
if ($ro) {
    $put('app/code/My/Mod/Plugin/Ro.php', $gonePlugin('Ro'));
    $put('app/code/My/Mod/etc/adminhtml/di.xml', '<config><type name="Some\Core\Ro"><plugin name="ro" type="My\Mod\Plugin\Ro"/></type></config>');
}
$put('app/code/My/Mod/etc/di.xml', '<config><preference for="Acme\Lib\XmlGone" type="My\Mod\Model\A"/><type name="Acme\Lib\Kept"><arguments>'
    . '<argument name="p" xsi:type="object">My\Mod\Plugin\Prx\Proxy</argument></arguments></type>' . ($ro ? '<type name="Some\Core\Ro"><plugin name="ro" type="My\Mod\Plugin\Ro"/></type>' : '') . '</config>');
// what snapshot_vendor records: the PHP files outside vendor/ when vendor_orig was taken; then Removed.php is deleted
$list = '';
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($T, FilesystemIterator::SKIP_DOTS)) as $f) {
    $rel = substr($f->getPathname(), strlen($T) + 1);
    if (str_ends_with($rel, '.php') && !preg_match('#^(vendor|vendor_orig|generated)/#', $rel)) $list .= "./$rel\n";
}
$put('vendor_orig/.kit-root-files', $list);
unlink("$T/setup/src/Magento/Setup/Model/Removed.php");
if ($ro) chmod("$T/app/code/My/Mod/etc/adminhtml/di.xml", 0444);

// [exit code, report, stderr]
$run = function (string $env) use ($KIT, $T): array {
    exec($env . implode(' ', array_map('escapeshellarg', [PHP_BINARY, "$KIT/bin/missing-classes.php", $T, "$T.report"])) . ' 2>' . escapeshellarg("$T.err"), $_, $rc);
    return [$rc, (string)@file_get_contents("$T.report"), (string)@file_get_contents("$T.err")];
};
$failed = 0;
$check = function (bool $ok, string $what, string $out = '') use (&$failed) {
    echo ($ok ? 'ok    ' : 'FAIL  ') . "$what\n" . ($ok ? '' : "$out\n");
    $failed += $ok ? 0 : 1;
};

[$rc, $out] = $run('');
$got = array_map(fn($l) => explode('  ', $l)[1] ?? $l, array_filter(explode("\n", $out)));
sort($got);
$want = ['Acme\Lib\Aliased', 'Acme\Lib\Deep\AlsoGone', 'Acme\Lib\Gone', 'Acme\Lib\GoneFactory', 'Acme\Lib\Grouped', 'Acme\Lib\XmlGone', 'Magento\Setup\Model\Removed'];
$check($rc === 0 && $got === $want, 'listed: removed classes (imports, group imports, fully qualified, di.xml), a Factory of one even with a stale'
    . ' generated/code, a class deleted after the snapshot; nothing changed without DROP_DEAD_PLUGINS', "rc=$rc\nwant: " . implode(', ', $want) . "\ngot:  " . implode(', ', $got));
$untouched = is_file("$T/app/code/My/Mod/Plugin/Dead.php") && is_file("$T/app/code/My/Mod/Plugin/Ext.php");

$xmlBefore = $ro ? file_get_contents("$T/app/code/My/Mod/etc/di.xml") . file_get_contents("$T/app/code/My/Mod/etc/adminhtml/di.xml") : '';
[$rc, $report, $err] = $run('DROP_DEAD_PLUGINS=1 ');
$di = (string)file_get_contents("$T/app/code/My/Mod/etc/frontend/di.xml");
$check($untouched && !is_file("$T/app/code/My/Mod/Plugin/Dead.php") && !is_file("$T/app/code/My/Mod/Plugin/Ext.php")
    && !str_contains($di, 'Dead') && !str_contains($di, 'Plugin\Ext') && !str_contains($di, 'Some\Core\Subject') && substr_count($di, '<plugin') === 1 + count($kept)
    && str_contains($report, 'DROPPED  My\\Mod\\Plugin\\Dead  (a plugin that uses Acme\\Lib\\Gone): app/code/My/Mod/Plugin/Dead.php deleted')
    && str_contains($report, 'DROPPED  My\\Mod\\Plugin\\Ext  ') && str_contains($report, 'DROPPED  My\\Mod\\Plugin\\NeedsFactory  ') && str_contains($report, 'GONE  Acme\\Lib\\Gone  <- app/code/My/Mod/') && !str_contains($report, 'Dead.php:')
    && str_contains($err, 'DROPPED  My\\Mod\\Plugin\\Dead  '), 'DROP_DEAD_PLUGINS=1: a plugin whose constructor needs, or that extends, a removed class goes with its <plugin> (and the <type> around it); the DROPPED lines reach the console', "$report\n$err\n$di");
$missing = array_filter($kept, fn($c) => !is_file("$T/app/code/My/Mod/Plugin/$c.php") || !preg_match('/^KEPT  My\\\\Mod\\\\Plugin\\\\' . $c . '  .*: (.*)$/m', $report, $m)
    || ($named[$c] ?? null) !== null && !str_contains($m[1], "named in {$named[$c]}") || !str_contains($err, "KEPT  My\\Mod\\Plugin\\$c  "));
$check(!$missing && str_contains($report, 'KEPT  My\\Mod\\Plugin\\Guard  (a plugin that uses Acme\\Lib\\Gone): it builds with the new vendor')
    && str_contains($report, 'KEPT  My\\Mod\\Plugin\\Aliasing  (a plugin that uses Acme\\Lib\\Aliased): it builds with the new vendor')
    && str_contains($report, 'KEPT  My\\Mod\\Plugin\\AlsoPreference  (a plugin that uses Acme\\Lib\\Gone): named in app/code/My/Mod/etc/frontend/di.xml beyond <plugin>'),
    'kept, one KEPT line each: also a preference, works on the new vendor (instanceof/catch/::class only, an alias in a files entry), named in a'
    . ' string, a layout, as Factory or Proxy, in a Test directory, in app/etc, by a sibling' . ($missing ? ': ' . implode(', ', $missing) : ''), $report);
if ($ro) {
    $check($rc === 1 && str_contains($err, 'FAILED  My\\Mod\\Plugin\\Ro  ') && str_contains($report, 'FAILED  My\\Mod\\Plugin\\Ro  ')
        && is_file("$T/app/code/My/Mod/Plugin/Ro.php") && !glob("$T/app/code/My/Mod/etc/{,*/}*.kit-tmp", GLOB_BRACE)
        && file_get_contents("$T/app/code/My/Mod/etc/di.xml") . file_get_contents("$T/app/code/My/Mod/etc/adminhtml/di.xml") === $xmlBefore,
        'a di.xml that cannot be written: FAILED line, exit 1, neither di.xml nor the class changed', "rc=$rc\n$err");
} else {
    $check($rc === 0, 'DROP_DEAD_PLUGINS=1: exit 0', "rc=$rc\n$err");
}
[, $report] = $run('DROP_DEAD_PLUGINS=1 ');
$check(str_contains($report, 'DROPPED  My\\Mod\\Plugin\\Dead  ') && str_contains($report, 'DROPPED  My\\Mod\\Plugin\\Ext  ') && substr_count($report, 'DROPPED  ') === 3,
    're-run: the report keeps the DROPPED lines of the first run', $report);

if ($ro) chmod("$T/app/code/My/Mod/etc/adminhtml/di.xml", 0644);
exec('rm -rf ' . escapeshellarg($T) . ' ' . escapeshellarg("$T.report") . ' ' . escapeshellarg("$T.err"));
echo $failed ? "$failed check(s) FAILED\n" : "ok\n";
exit($failed ? 1 : 0);
