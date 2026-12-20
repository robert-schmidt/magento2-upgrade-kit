<?php
namespace Acme\Log\Logger;

// Parent is a project base class: the kit cannot prove it is a Monolog handler, so no autofix here.
class IndirectHandler extends AbstractAcmeHandler
{
    protected function write(array $record): void
    {
        parent::write($record);
    }
}
