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
        $e = utf8_encode($x);
        $m = mysqli_execute($stmt);
        socket_set_timeout($fp, 5);
        return [$d, $e, $m];
    }

    public function socket_set_timeout($fp, $s)
    {
        return $fp;
    }
}
