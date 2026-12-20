<?php
namespace Acme\Log\Logger;

final class FqcnProcessing extends \Monolog\Handler\AbstractProcessingHandler
{
    private array $lines = [];

    protected function write( \Monolog\LogRecord $record ): void
    {
        $this->lines[] = $record['formatted'];
    }
}
