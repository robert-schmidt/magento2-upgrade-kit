<?php
namespace Acme\Demo;

function acme_alias($fp, $stmt, $obj)
{
    stream_set_timeout($fp, 5);
    \mysqli_stmt_execute($stmt);
    $obj->socket_set_timeout($fp, 5);
    return 'socket_set_timeout(' . mysqli_stmt_execute($stmt);
}

class Cast
{
    public function a($v)
    {
        $i = (int) $v;
        $b = (bool)$v;
        $d = (float) $v;
        $s = (string) $v;
        $keep = " (double) in string" . '(integer)';
        // (integer) in a comment
        $h = <<<'NOW'
        (boolean) nowdoc
        NOW;
        return [$i, $b, $d, $s, $keep, $h];
    }
}
