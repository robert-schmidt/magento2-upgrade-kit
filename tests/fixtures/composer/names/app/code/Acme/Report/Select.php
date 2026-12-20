<?php
namespace Acme\Report;

use Laminas\{Db\Sql\Select as SqlSelect, Server\Reflection};

class Select
{
    public function build(): SqlSelect
    {
        Reflection::reflectClass(self::class);
        return new SqlSelect('sales_order');
    }
}
