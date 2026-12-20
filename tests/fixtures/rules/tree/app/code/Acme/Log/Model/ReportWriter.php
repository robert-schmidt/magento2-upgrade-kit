<?php
namespace Acme\Log\Model;

use Monolog\Handler\StreamHandler;

// Imports a Monolog handler but extends something else: write(array) is not Monolog's.
class ReportWriter extends AbstractWriter
{
    public function write(array $rows)
    {
        return new StreamHandler('php://stdout');
    }
}
