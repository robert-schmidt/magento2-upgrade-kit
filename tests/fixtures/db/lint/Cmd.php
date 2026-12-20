<?php
class Cmd
{
    protected function execute(
        $input,
        $output
    ): int
    {
        if (!$input) { return; }
        return 0;
    }
}
