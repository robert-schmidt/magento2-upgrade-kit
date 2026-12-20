<?php
namespace Acme\Demo;

class Mask
{
    public function count($connection, $table, $v, $ch)
    {
        $rows = $connection->fetchAll("SELECT COUNT(1) AS cnt FROM `{$table}`");
        $n = (integer) $v;
        $h = <<<SQL
            SELECT {$table}"{$v}" FROM x
            SQL;
        $b = (boolean) $h;
        $q = "a \" ` {$v} ` \" (integer) [null] utf8_encode($v)";
        curl_close($ch);
        return utf8_encode($rows[0]['cnt'] . $n . $b . $q);
    }
}
