<?php
namespace Acme\Log\Logger;

use Magento\Framework\Logger\Handler\Base;
use Monolog\Logger;

class TypedProps extends Base
{
    /** @var int 0 = everything */
    protected $level = 0;
    protected $bubble = false;
    public $processors = [];
    protected $loggerType = Logger::INFO;
    protected $formatter;
}
