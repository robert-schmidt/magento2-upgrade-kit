<?php
namespace Acme\Demo;

function acme_alias($fp, $stmt, $obj)
{
    socket_set_timeout($fp, 5);
    \mysqli_execute($stmt);
    $obj->socket_set_timeout($fp, 5);
    return 'socket_set_timeout(' . mysqli_execute($stmt);
}

class Cast
{
    public function a($v)
    {
        $i = (integer) $v;
        $b = ( boolean )$v;
        $d = (DOUBLE) $v;
        $s = (binary) $v;
        $keep = " (double) in string" . '(integer)';
        // (integer) in a comment
        $h = <<<'NOW'
        (boolean) nowdoc
        NOW;
        return [$i, $b, $d, $s, $keep, $h];
    }
}
