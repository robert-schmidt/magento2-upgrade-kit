<?php
namespace Acme\Cli\Console;

use Symfony\Component\Console\Command\Command;

class DirectTyped extends Command
{
    public function isEnabled(): bool
    {
        return true;
    }
}
