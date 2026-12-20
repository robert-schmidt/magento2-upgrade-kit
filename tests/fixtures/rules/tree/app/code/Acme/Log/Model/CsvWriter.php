<?php
namespace Acme\Log\Model;

use Monolog\Handler\StreamHandler;

class CsvWriter implements WriterInterface
{
    public function __construct(private StreamHandler $handler)
    {
    }

    public function write(array $rows)
    {
        return count($rows);
    }
}
