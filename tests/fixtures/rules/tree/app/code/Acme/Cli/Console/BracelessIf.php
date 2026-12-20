<?php
namespace Acme\Cli\Console;

use Symfony\Component\Console\Command\Command;

// The last return is the brace-less body of an if, not a top-level statement: not autofixable.
class BracelessIf extends Command
{
    private array $flags = [];

    public function isEnabled()
    {
        if (!empty($this->flags)) return true;
    }
}
