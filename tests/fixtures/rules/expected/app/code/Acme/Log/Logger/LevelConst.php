<?php
namespace Acme\Log\Logger;

class LevelConst extends \Monolog\Handler\AbstractHandler
{
    protected \Monolog\Level $level = \Monolog\Level::Warning;
    protected $bubble = SOME_FLAG;
}
