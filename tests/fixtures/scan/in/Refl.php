<?php
namespace Acme\Demo;

class Refl
{
    private $prop;

    public function fixable($obj)
    {
        $p = new \ReflectionProperty($obj, 'x');
        $p->setAccessible(true);
        $m = (new \ReflectionClass($obj))->getMethod('run');
        if ($m)
            $m->setAccessible(true);
        $this->prop = $this->refl()->getProperty('y');
        $this->prop->setAccessible(true);
        foreach ((new \ReflectionClass($obj))->getProperties() as $q)
            $q->setAccessible(true);
        $s = Helper::getProperty($obj, 'z');
        $s->setAccessible(true);
        return [$p, $m, $q, $s];
    }

    public function typed(\ReflectionMethod $rm)
    {
        $rm->setAccessible(true);
        return $rm;
    }

    public function keep($block, $p)
    {
        $block->setAccessible(true);
        $p->setAccessible(true);
        $this->prop->setAccessible(true);
        $this->refl()->getProperty('z')->setAccessible(true);
        return $block;
    }

    public function reassigned(\ReflectionClass $reflection, $factory, $refl, $helper, $obj, $c)
    {
        foreach (['a', 'b'] as $name) {
            $prop = $reflection->getProperty($name);
            $prop->setAccessible(true);
        }
        $prop = $factory->create();
        $prop->setAccessible(true);
        $w = $helper->wrap($refl->getProperty('x'));
        $w->setAccessible(true);
        $t = $c ? $obj : $refl->getProperty('x');
        $t->setAccessible(true);
        if ($c):
            $b = $obj->getBlock();
        else:
            $b = $refl->getMethod('m');
        endif;
        $b->setAccessible(true);
        $n = $refl?->getProperty('x');
        $n->setAccessible(true);
        return [$prop, $w, $t, $b, $n];
    }

    public function viaParam(\ReflectionProperty $p, $obj)
    {
        $p->setAccessible(true);
        $p = $obj->getBlock();
        $p->setAccessible(true);
        return $p;
    }

    public function nullable(?\ReflectionMethod $q)
    {
        $q->setAccessible(true);
        return $q;
    }

    public function viaList($mixin)
    {
        $methods = (new \ReflectionClass($mixin))->getMethods(
            \ReflectionMethod::IS_PUBLIC | \ReflectionMethod::IS_PROTECTED
        );

        foreach ($methods as $method) {
            $method->setAccessible(true);
            $method->invoke($mixin);
        }
    }

    public function viaListWrittenTwice($mixin, $other)
    {
        $methods = (new \ReflectionClass($mixin))->getMethods();
        $methods[] = $other;
        foreach ($methods as $method) {
            $method->setAccessible(true);
        }
    }

    public function viaListParam(array $methods)
    {
        foreach ($methods as $method) {
            $method->setAccessible(true);
        }
    }

    public function viaProjectGetter($schema)
    {
        $field = $schema->getProperty('email');
        $field->setAccessible(true);
        $m = Schema::getMethod('save');
        $m->setAccessible(true);
        foreach ($schema->getProperties() as $f) {
            $f->setAccessible(true);
        }
        foreach ($this->refl()->getMethods() as $g) {
            $g->setAccessible(true);
        }
    }

    public function viaLocal($obj)
    {
        $r = new \ReflectionObject($obj);
        $p = $r->getProperty('x');
        $p->setAccessible(true);
        foreach ($r->getMethods() as $g) {
            $g->setAccessible(true);
        }
        $list = $r->getProperties();
        foreach ($list as $f) {
            $f->setAccessible(true);
        }
        return $p;
    }

    public function viaLocalNotOnce($obj, $other)
    {
        $r = new \ReflectionClass($obj);
        $this->swap($r);
        $p = $r->getProperty('x');
        $p->setAccessible(true);
        $s = new \ReflectionClass($obj);
        for ($i = 0; $i < 2; $i++) {
            $q = $s->getProperty('x');
            $q->setAccessible(true);
            $s = $other;
        }
        return [$p, $q];
    }

    public function listNotOnce($extra)
    {
        $a = (new \ReflectionClass($this))->getProperties();
        array_push($a, $extra);
        foreach ($a as $p) {
            $p->setAccessible(true);
        }
        $b = (new \ReflectionClass($this))->getProperties();
        [$b] = [[$extra]];
        foreach ($b as $p) {
            $p->setAccessible(true);
        }
        $c = (new \ReflectionClass($this))->getProperties();
        for ($i = 0; $i < 2; $i++) {
            foreach ($c as $p) {
                $p->setAccessible(true);
            }
            $c = [$extra];
        }
    }

    private function refl(): \ReflectionClass
    {
        return new \ReflectionClass($this);
    }
}
