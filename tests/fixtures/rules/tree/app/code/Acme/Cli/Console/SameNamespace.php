<?php
namespace Acme\Cli\Console;

// No Symfony import: "Command" is Acme\Cli\Console\Command, so the kit cannot prove the parent.
class SameNamespace extends Command
{
    public function isEnabled()
    {
        return true;
    }
}
