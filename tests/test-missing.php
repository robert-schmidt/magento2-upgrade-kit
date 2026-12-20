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
$out = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$KIT/bin/missing-classes.php") . ' ' . escapeshellarg($T) . ' 2>/dev/null', $out, $rc);
exec('rm -rf ' . escapeshellarg($T));
$got = array_map(fn($l) => explode('  ', $l)[1] ?? $l, $out);
sort($got);
$want = ['Acme\Lib\Deep\AlsoGone', 'Acme\Lib\Gone', 'Acme\Lib\GoneFactory', 'Acme\Lib\Grouped', 'Acme\Lib\XmlGone'];
if ($rc !== 0 || $got !== $want) {
    echo "rc=$rc\nwant: " . implode(', ', $want) . "\ngot:  " . implode(', ', $got) . "\n";
    exit(1);
}
echo "ok\n";
