<?php
class Cmd
{
    protected function execute(
        $input,
        $output
    ): int
    {
        if (!$input) { return 1; }
        return 0;
    }
}
