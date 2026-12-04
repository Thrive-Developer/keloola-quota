<?php

namespace Keloola\Quota\Exceptions;

use RuntimeException;

/** Safe to report without retaining the HTTP request, token or upstream response body. */
class ServiceQuotaException extends RuntimeException
{
    public function __construct(private string $errorCode, private ?int $httpStatus = null, private bool $retryable = false, private bool $outcomeUnknown = false)
    {
        parent::__construct('The shared quota request could not be completed.', $httpStatus ?? 0);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function httpStatus(): ?int
    {
        return $this->httpStatus;
    }

    public function isRetryable(): bool
    {
        return $this->retryable;
    }

    /** A write may already have been applied. Read/replay the same operation; do not repeat business work. */
    public function outcomeUnknown(): bool
    {
        return $this->outcomeUnknown;
    }
}
