<?php
namespace Acme\Cli\Console;

use Symfony\Component\Console\Command\Command;

// Runs off its end (null) when the env var is unset: ": bool" would turn that into a TypeError on every bin/magento run.
class Fallthrough extends Command
{
    public function isEnabled()
    {
        if (getenv('ACME_FEATURE')) {
            return true;
        }
    }
}
