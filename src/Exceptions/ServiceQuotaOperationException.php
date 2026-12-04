<?php

namespace Keloola\Quota\Exceptions;

use RuntimeException;

class ServiceQuotaOperationException extends RuntimeException
{
    public function __construct(public string $reason, public int $httpStatus)
    {
        parent::__construct(__('keloola-quota::operations.'.$reason), $httpStatus);
    }

    public function response()
    {
        return response()->json(['message' => $this->getMessage(), 'code' => $this->reason], $this->httpStatus,
            ['Cache-Control' => 'no-store, private']);
    }
}
