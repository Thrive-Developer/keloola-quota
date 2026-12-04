<?php

namespace Keloola\Quota\Exceptions;

use RuntimeException;

class ServiceQuotaOutboxException extends RuntimeException
{
    public function __construct(private string $errorCode)
    {
        parent::__construct('The shared quota report could not be recorded or delivered.');
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
