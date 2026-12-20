<?php
namespace Acme\Log\Plugin;

class HandlerPlugin
{
    public function beforeWrite(\Acme\Log\Logger\StreamChild $subject, \Monolog\LogRecord $record)
    {
        $record->extra['skip'] = true; // $record['gone'] = 1;
        $record = $record->with(channel: 'acme');
        $record = $record->with(context: ['shop' => $this->shop(1, [2])] + $record->context);
        $record = $record->with(message: $record->message . (' (acme)'));
        $record['level'] = 200;
        $record['datetime'] = 'a;b';
        if (isset($record->extra['skip']) && $x = $record['channel'] = 'y') {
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
