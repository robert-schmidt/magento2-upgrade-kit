<?php
namespace Acme\Demo;

use function Acme\Str\utf8_decode;
use function utf8_encode;

function mysqli_execute($stmt)
{
    return $stmt;
}

class Imported
{
    public function a($x, $fp, $stmt)
    {
        $d = utf8_decode($x);
        $e = mb_convert_encoding($x, 'UTF-8', 'ISO-8859-1');
        $m = mysqli_execute($stmt);
        stream_set_timeout($fp, 5);
        return [$d, $e, $m];
    }

    public function socket_set_timeout($fp, $s)
    {
        return $fp;
    }
}
