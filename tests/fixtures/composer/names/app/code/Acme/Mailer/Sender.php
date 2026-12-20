<?php
namespace Acme\Mailer;

use Laminas\Mail;
use Laminas\Mime as LaminasMime;

class Sender
{
    public function build(): Mail\Message
    {
        $message = new Mail\Message();
        $message->setBody(new LaminasMime\Message());
        return $message;
    }
}
