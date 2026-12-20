<?php
namespace Acme\Cli\Helper;

use Magento\Framework\App\Helper\AbstractHelper;

class Data extends AbstractHelper
{
    public function isEnabled()
    {
        return $this->scopeConfig->getValue('acme/general/enabled');
    }
}
