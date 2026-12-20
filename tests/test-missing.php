<?php
// bin/missing-classes.php: a class is listed only when the old vendor tree had it and the new one has not.
$KIT = dirname(__DIR__);
$T = sys_get_temp_dir() . '/kit-missing-' . getmypid();
$put = function (string $f, string $c) use ($T) { @mkdir(dirname("$T/$f"), 0777, true); file_put_contents("$T/$f", $c); };
foreach (['vendor_orig' => ['Gone', 'Kept', 'Deep/AlsoGone', 'XmlGone', 'Grouped'], 'vendor' => ['Kept']] as $v => $classes) {
    $put("$v/composer/autoload_psr4.php", "<?php return ['Acme\\\\Lib\\\\' => [dirname(__DIR__) . '/acme/lib/src']];");
    foreach ($classes as $c) {
        $put("$v/acme/lib/src/$c.php", '<?php');
    }
}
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
$put('app/code/My/Mod/etc/di.xml', '<config><preference for="Acme\Lib\XmlGone" type="My\Mod\Model\A"/><type name="Acme\Lib\Kept"/></config>');
// two plugins that use a class the update removed: one is only a plugin (dropped with DROP_DEAD_PLUGINS=1), the other is
// also a preference (kept). A plugin on the same type that uses nothing gone stays.
foreach (['Dead' => 'Gone', 'AlsoPreference' => 'Gone', 'Fine' => 'Kept'] as $cls => $dep) {
    $put("app/code/My/Mod/Plugin/$cls.php", "<?php\nnamespace My\\Mod\\Plugin;\nclass $cls { public function __construct(\\Acme\\Lib\\$dep \$d) {} }\n");
}
$put('app/code/My/Mod/etc/frontend/di.xml', <<<'XML'
<config>
    <type name="Some\Core\Subject">
        <plugin name="dead" type="My\Mod\Plugin\Dead" sortOrder="1"/>
    </type>
    <type name="Some\Core\Other">
        <plugin name="fine" type="My\Mod\Plugin\Fine"/>
        <plugin name="also" type="My\Mod\Plugin\AlsoPreference"/>
    </type>
    <preference for="Some\Core\Iface" type="My\Mod\Plugin\AlsoPreference"/>
</config>
XML);
$run = fn(string $env) => shell_exec($env . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$KIT/bin/missing-classes.php") . ' ' . escapeshellarg($T) . ' 2>/dev/null');
$out = array_filter(explode("\n", (string)$run('')));
$untouched = is_file("$T/app/code/My/Mod/Plugin/Dead.php");
$dropped = (string)$run('DROP_DEAD_PLUGINS=1 ');
$di = (string)file_get_contents("$T/app/code/My/Mod/etc/frontend/di.xml");
$dropOk = $untouched && !is_file("$T/app/code/My/Mod/Plugin/Dead.php") && is_file("$T/app/code/My/Mod/Plugin/AlsoPreference.php")
    && !str_contains($di, 'Dead') && !str_contains($di, 'Some\Core\Subject') && substr_count($di, '<plugin') === 2
    && str_contains($dropped, 'DROPPED  My\\Mod\\Plugin\\Dead') && str_contains($dropped, 'GONE  Acme\\Lib\\Gone  <- app/code/My/Mod/')
    && !str_contains($dropped, 'Dead.php:');
$rc = 0;
exec('rm -rf ' . escapeshellarg($T));
if (!$dropOk) {
    echo "DROP_DEAD_PLUGINS=1: expected Dead.php and its <type> gone, the rest kept\n$dropped\n$di\n";
    exit(1);
}
$got = array_map(fn($l) => explode('  ', $l)[1] ?? $l, $out);
sort($got);
$want = ['Acme\Lib\Deep\AlsoGone', 'Acme\Lib\Gone', 'Acme\Lib\GoneFactory', 'Acme\Lib\Grouped', 'Acme\Lib\XmlGone'];
if ($rc !== 0 || $got !== $want) {
    echo "rc=$rc\nwant: " . implode(', ', $want) . "\ngot:  " . implode(', ', $got) . "\n";
    exit(1);
}
echo "ok\n";
