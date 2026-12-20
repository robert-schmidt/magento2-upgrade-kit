<?php
namespace Acme\Cli\Console;

use Magento\Framework\App\State;
use Symfony\Component\Console\Command\Command as SymfonyCommand;

class DirectAlias extends SymfonyCommand
{
    public function __construct(private State $state, private array $flags = [])
    {
        parent::__construct();
    }

    public function isEnabled(): bool
    {
        if ($this->state->getMode() === State::MODE_DEVELOPER) {
            return true;
        }
        if (isset($this->flags['legacy'])) {
            return (bool) $this->flags['legacy']['on'];
        }
        return !$this->state->isAreaCodeEmulated();
    }
}
