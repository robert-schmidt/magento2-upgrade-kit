<?php
class Nullable
{
    public function one(array $options = null, \Foo\Bar $b = null, ?int $c = null)
    {
    }

    public function two(
        $name,
        Foo|Bar $u = null,
        Foo&Bar $i = null
    ) {
    }
}
