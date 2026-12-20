<?php
namespace Acme\Db\Model;

// Integer keys 1000-1015 that are not PDO attributes, and a utf8mb4 connection: no hits.
class Mapping
{
    public const STATUS = [1009 => 'shipped', 1014 => 'returned'];
    public const INIT = 'SET NAMES utf8mb4 COLLATE utf8mb4_general_ci';

    public function database(): array
    {
        return ['database' => 3, 'host' => 'db.example.com'];
    }
}
