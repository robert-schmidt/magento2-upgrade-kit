<?php
namespace Acme\Log\Processor;

use Monolog\Processor\ProcessorInterface;

class Guid implements ProcessorInterface
{
    public function __invoke(\Monolog\LogRecord $record): \Monolog\LogRecord
    {
        $record['extra']['guid'] = 'x';
        return $record;
    }
}
