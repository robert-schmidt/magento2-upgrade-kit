<?php
namespace Acme\Log\Logger;

use Magento\Framework\Logger\Handler\Base as BaseHandler;
use Monolog\Logger;

class BaseAlias extends BaseHandler
{
    protected $loggerType = Logger::INFO;

    public function write(\Monolog\LogRecord $entry): void
    {
        parent::write($entry);
    }
}
