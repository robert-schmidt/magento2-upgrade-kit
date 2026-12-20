<?php
namespace Acme\Demo;

class Utf
{
    public function fixable($x, $y, array $r)
    {
        $s = mb_convert_encoding(trim($x), 'UTF-8', 'ISO-8859-1');
        $t = mb_convert_encoding($x, 'UTF-8', 'ISO-8859-1') . foo($y);
        $u = mb_convert_encoding($r['k'], 'ISO-8859-1', 'UTF-8');
        $v = mb_convert_encoding(sprintf('%s (%s), %s', $x, $y, ')'), 'UTF-8', 'ISO-8859-1');
        $w = \mb_convert_encoding(
            $x, 'ISO-8859-1', 'UTF-8'
        );
        $z = @mb_convert_encoding(implode(',', [$x, $y]), 'UTF-8', 'ISO-8859-1');
        $c = mb_convert_encoding($x, 'UTF-8', 'ISO-8859-1' // why
        );
        $n = mb_convert_encoding($r['name'] . ';' . mb_convert_encoding($r['city'], 'UTF-8', 'ISO-8859-1'), 'UTF-8', 'ISO-8859-1');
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
