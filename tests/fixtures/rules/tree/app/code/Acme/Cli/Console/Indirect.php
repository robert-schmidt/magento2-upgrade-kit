<?php
namespace Acme\Cli\Console;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Indirect extends AbstractAcmeCommand
{
    public function isEnabled()
    {
        return false;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return 0;
    }
}
