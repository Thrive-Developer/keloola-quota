<?php

namespace Keloola\Quota\Exceptions;

use InvalidArgumentException;

class ServiceQuotaContextException extends InvalidArgumentException
{
    public function __construct(private string $field)
    {
        // Never include the supplied value: it may be a Bearer credential.
        parent::__construct('Shared quota requires a valid '.$field.'.');
    }

    public function field(): string
    {
        return $this->field;
    }
}
