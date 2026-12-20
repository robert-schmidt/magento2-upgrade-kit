<?php
namespace Acme\Form;

use ReflectionClass;

class ReflectionProperty
{
    public $on = false;

    public function setAccessible(bool $on): void
    {
        $this->on = $on;
    }
}

class Form
{
    public function viaNew()
    {
        $p = new ReflectionProperty();
        $p->setAccessible(true);
        return $p;
    }

    public function viaParam(ReflectionProperty $p)
    {
        $p->setAccessible(true);
    }

    public function viaUnion(Toggle | \ReflectionProperty $target)
    {
        $target->setAccessible(true);
    }

    public function imported($obj)
    {
        $r = new ReflectionClass($obj);
        $p = $r->getProperty('on');
        $p->setAccessible(true);
        return $p;
    }
}
