<?php
namespace Acme\Shop\Model;

use Laminas\Mail\Message;

class Mailer
{
    public function build(): Message
    {
        return new Message();
    }
}
