<?php
namespace Acme\Log\Logger;

use Magento\Framework\Logger\Handler\Base;
use Monolog\Logger;

class TypedProps extends Base
{
    /** @var int 0 = everything */
    protected \Monolog\Level $level = \Monolog\Level::Debug;
    protected bool $bubble = false;
    public array $processors = [];
    protected $loggerType = Logger::INFO;
    protected $formatter;
}
