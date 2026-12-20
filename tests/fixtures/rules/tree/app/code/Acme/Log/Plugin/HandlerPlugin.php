<?php
namespace Acme\Log\Plugin;

class HandlerPlugin
{
    public function beforeWrite(\Acme\Log\Logger\StreamChild $subject, array $record)
    {
        $record['skip'] = true; // $record['gone'] = 1;
        $record['channel'] = 'acme';
        $record['context']['shop'] = $this->shop(1, [2]);
        $record['message'] .= ' (acme)';
        $record['level'] = 200;
        $record['datetime'] = 'a;b';
        if (isset($record['skip']) && $x = $record['channel'] = 'y') {
            return [$record];
        }
        return [$record];
    }

    public function beforeSave(\Acme\Model\Thing $subject, array $record)
    {
        $record['skip'] = true;
        $record['channel'] = 'x';
        return [$record];
    }
}
