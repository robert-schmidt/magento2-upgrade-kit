<?php
namespace Acme\Linked\Model;

use Laminas\OAuth\Consumer;

class Client
{
    public function consumer(): Consumer
    {
        return new Consumer([]);
    }
}
