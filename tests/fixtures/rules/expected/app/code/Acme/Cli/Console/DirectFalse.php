<?php
declare(strict_types=1);

namespace Acme\Cli\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class DirectFalse extends Command
{
    protected function configure()
    {
        $this->setName('acme:direct:false');
    }

    public function isEnabled(): bool
    {
        $label = '}';
        return false;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return Command::SUCCESS;
    }
}
