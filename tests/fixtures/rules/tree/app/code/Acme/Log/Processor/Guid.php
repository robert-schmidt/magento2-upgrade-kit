<?php
namespace Acme\Log\Processor;

use Monolog\Processor\ProcessorInterface;

class Guid implements ProcessorInterface
{
    public function __invoke(array $record): array
    {
        $record['extra']['guid'] = 'x';
        return $record;
    }
}
