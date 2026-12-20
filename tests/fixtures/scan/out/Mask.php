<?php
namespace Acme\Demo;

class Mask
{
    public function count($connection, $table, $v, $ch)
    {
        $rows = $connection->fetchAll("SELECT COUNT(1) AS cnt FROM `{$table}`");
        $n = (int) $v;
        $h = <<<SQL
            SELECT {$table}"{$v}" FROM x
            SQL;
        $b = (bool) $h;
        $q = "a \" ` {$v} ` \" (integer) [null] utf8_encode($v)";
        return mb_convert_encoding($rows[0]['cnt'] . $n . $b . $q, 'UTF-8', 'ISO-8859-1');
    }
}
