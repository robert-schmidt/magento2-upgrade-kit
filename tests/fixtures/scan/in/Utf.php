<?php
namespace Acme\Demo;

class Utf
{
    public function fixable($x, $y, array $r)
    {
        $s = utf8_encode(trim($x));
        $t = utf8_encode($x) . foo($y);
        $u = utf8_decode($r['k']);
        $v = utf8_encode(sprintf('%s (%s), %s', $x, $y, ')'));
        $w = \utf8_decode(
            $x
        );
        $z = @utf8_encode(implode(',', [$x, $y]));
        $c = utf8_encode($x // why
        );
        $n = utf8_encode($r['name'] . ';' . utf8_encode($r['city']));
        return [$s, $t, $u, $v, $w, $z, $c];
    }

    public function keep($x, array $args)
    {
        $a = utf8_encode(...$args);
        $b = utf8_encode(string: $x);
        $c = $this->utf8_encode($x);
        $d = Other\utf8_encode($x);
        $e = 'utf8_encode($x)';
        $f = utf8_encode(...);
        // utf8_decode($x)
        return [$a, $b, $c, $d, $e, $f];
    }

    public function utf8_encode($x)
    {
        return $x;
    }
}
