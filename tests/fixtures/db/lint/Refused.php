<?php
class Refused
{
    public function dnf((A&B) | C $x = null) {}

    public function split(
        \Acme\Shop\Api\ProductInterface|
        \Acme\Shop\Api\CategoryInterface $entity = null
    ) {}

    public function later(
        Foo&Bar $item = null
    ) { $g = fn(mixed $item = null) => $item; return $g; }

    public function comment(Foo|/* x */Bar $z = null) {}
}
