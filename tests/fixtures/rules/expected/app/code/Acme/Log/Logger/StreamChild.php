<?php
declare(strict_types=1);

namespace Acme\Log\Logger;

use Monolog\Handler\StreamHandler;

class StreamChild extends StreamHandler
{
    protected function write(\Monolog\LogRecord $record): void
    {
        parent::write($record);
    }
}
