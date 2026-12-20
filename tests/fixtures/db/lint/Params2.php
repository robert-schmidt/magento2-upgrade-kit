<?php
class Params2
{
    // optional-before-required, one line and multi-line
    public function one(?Foo $a = null, $b) {}

    public function two(
        $x,
        $c = NULL,
        array $d
    ) {}
}
