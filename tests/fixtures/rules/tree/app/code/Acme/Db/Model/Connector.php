<?php
namespace Acme\Db\Model;

class Connector
{
    public function connect(string $dsn, string $user, string $password): \PDO
    {
        return new \PDO($dsn, $user, $password, [
            1002 => 'SET NAMES utf8',
            1014 => false,
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);
    }
}
