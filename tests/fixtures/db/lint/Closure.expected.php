<?php
class Closure2
{
    protected function execute($input, $output): int
    {
        $f = function ($x) { return $x; };
        if ($f($input)) {
            return 0;
        }
        return 1;
    }
}
