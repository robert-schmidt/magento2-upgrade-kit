<?php
namespace Acme\Shop\Model;

class Report
{
    public function select(): \Zend\Db\Sql\Select
    {
        return new \Zend\Db\Sql\Select('sales_order');
    }
}
