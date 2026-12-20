<?php
namespace Acme\Demo;

use function Acme\Str\mb_convert_encoding;

class Shadow
{
    public function a($x, $v)
    {
        $i = (integer) $v;
        return [utf8_encode($x), $i];
    }
}
