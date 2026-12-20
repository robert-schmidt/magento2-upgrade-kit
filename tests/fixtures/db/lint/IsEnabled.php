<?php
namespace Acme\Cli\Console\Command;

class Sync extends \Symfony\Component\Console\Command\Command
{
    private array $stores = [];

    public function isEnabled(): bool
    {
        $active = array_filter($this->stores, function ($store): int {
            return (int)$store['is_active'];
        });
        if (!$active) {
            return;
        }
        return true;
    }
}
