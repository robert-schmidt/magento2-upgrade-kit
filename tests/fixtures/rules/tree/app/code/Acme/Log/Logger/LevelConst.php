<?php
namespace Acme\Log\Logger;

class LevelConst extends \Monolog\Handler\AbstractHandler
{
    protected $level = \Monolog\Logger::WARNING;
    protected $bubble = SOME_FLAG;
}
