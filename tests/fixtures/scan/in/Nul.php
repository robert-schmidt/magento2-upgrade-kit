<?php
namespace Acme\Demo;

class Nul
{
    private array $data = [];
    private static ?array $cache = null;
    protected $untyped = [];

    public function __construct(private array $promoted = [])
    {
    }

    public function fixable(array $a, ?array $b)
    {
        $x = $a[null];
        $a[null] = 1;
        $y = $this->data[ NULL ] ?? 0;
        $b [null] = $a['k'];
        $c = self::$cache[null] ?? static::$cache[null];
        $p = $this->promoted[null];
        $e = array_key_exists(null, $a);
        $g = \array_key_exists(NULL , $b);
        return [$x, $y, $c, $p, $e, $g];
    }

    public function keep(array $a, $obj, $loose, \ArrayObject $ao)
    {
        $lit = [null];
        $lit2 = array(null);
        $lit3 = in_array($a, [null]);
        $json = '{"a":[null]}';
        $str = "$a[null] {$a[null]}";
        $h = <<<EOT
        [null] $a[null]
        EOT;
        $k = array_key_exists(null ?? 'k', $a);
        // $a[null]
        $o = $obj->{'p'}[null];
        $n = $a['k'][null];
        $f = $this->get()[null];
        $l = $loose[null];
        $u = $this->untyped[null];
        $ao[null] = 'appended';
        $r = $this->array_key_exists(null, $a);
        return [$lit, $lit2, $lit3, $json, $str, $h, $k, $o, $n, $f, $l, $u, $r];
    }

    public function reassigned(array $a)
    {
        $a = new \ArrayObject($a);
        $a[null] = 1;
        return $a;
    }

    public function shadowed($a)
    {
        $f = function (array $a) {
            return $a;
        };
        $a[null] = 1;
        return $f;
    }

    public function literal()
    {
        return [null];
    }

    public function noLoop(array $a)
    {
        $a[null] = 1;
        return $a;
    }

    public function dynamic(array $a, array $vars, array &$r)
    {
        extract($vars);
        $a[null] = 1;
        $r[null] = 1;
        return $a;
    }

    public function loop(array $a, $obj)
    {
        while ($obj) {
            $a[null] = 1;
            $a = $obj;
        }
        return $a;
    }

    private function get(): array
    {
        return [];
    }

    private function array_key_exists($k, $a)
    {
        return false;
    }
}

class Other
{
    private $data;

    public function set()
    {
        $inner = new class {
            private array $data = [];

            public function set()
            {
                $this->data[null] = 1;
            }
        };
        $this->data[null] = 1;
        return $inner;
    }
}
