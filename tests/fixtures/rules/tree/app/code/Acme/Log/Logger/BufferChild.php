<?php
namespace Acme\Log\Logger;

use Monolog\Handler\BufferHandler;

// BufferHandler has no write(): this write(array) is an unrelated helper and must not be retyped.
class BufferChild extends BufferHandler
{
    public function write(array $rows): void
    {
        foreach ($rows as $row) {
            $this->handle($row);
        }
    }
}
