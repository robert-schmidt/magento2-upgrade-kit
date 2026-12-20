<?php
namespace Acme\Cli\Console;

use Symfony\Component\Console\Command\Command;

// The catch branch runs off the end (null): not autofixable.
class TryCatch extends Command
{
    public function isEnabled()
    {
        try {
            return (bool) $this->probe();
        } catch (\RuntimeException $e) {
            error_log($e->getMessage());
        }
    }

    private function probe(): int
    {
        throw new \RuntimeException('down');
    }
}
