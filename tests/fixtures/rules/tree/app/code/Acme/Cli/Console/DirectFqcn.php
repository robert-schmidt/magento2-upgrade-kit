<?php
declare(strict_types=1);

namespace Acme\Cli\Console;

use Magento\Framework\App\DeploymentConfig;

// Returns a config value (string|null): adding ": bool" would throw a TypeError in every bin/magento run on 8.3.
class DirectFqcn extends \Symfony\Component\Console\Command\Command
{
    public function __construct(private DeploymentConfig $deploymentConfig)
    {
        parent::__construct('acme:direct:fqcn');
    }

    public function isEnabled()
    {
        return $this->deploymentConfig->get('acme/cli/enabled');
    }
}
