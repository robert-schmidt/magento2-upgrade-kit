<?php
namespace Acme\Log\Model;

/**
 * Batches rows for the CSV export. Unlike a handler that extends \Monolog\Handler\StreamHandler,
 * this writer is called with plain arrays: write() must keep array.
 */
class DocMention
{
    public function write(array $rows): void
    {
        file_put_contents('php://memory', implode(',', $rows));
    }
}
