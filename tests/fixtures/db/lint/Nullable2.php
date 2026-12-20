<?php
class Nullable2
{
    public function before(\Foo\Bar $bar = null, $required) {}

    public function cased(mixed $ID = null, Foo $id = null) {}

    public function map(Foo $item = null) { return array_map(function (Bar $item = null) { return $item; }, []); }

    public function union(Foo|Baz $item = null) { return array_map(function (Bar $item = null) { return $item; }, []); }

    public function closure($y)
    {
        $f = function (
            \Foo $w = null
        ) use ($y) {
            return $w;
        };
        return $f;
    }
}
