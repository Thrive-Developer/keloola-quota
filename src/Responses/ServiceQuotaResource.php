<?php

namespace Keloola\Quota\Responses;

use JsonSerializable;
use Keloola\Quota\Support\ServiceQuotaContext;
use Keloola\Quota\Support\ServiceQuotaData as Data;

/** The SSO deletion tombstone, after the caller has verified physical deletion. */
final class ServiceQuotaResource implements JsonSerializable
{
    public function __construct(private array $data, ServiceQuotaContext $context, string $reference)
    {
        Data::require(($data['organization_id'] ?? null) === $context->organizationId()
            && ($data['resource_reference'] ?? null) === $reference && ($data['state'] ?? null) === 'deleted');
        Data::text($data, 'metric_code');
        Data::quantity($data, 'size_bytes', false, 1);
    }

    public function reference(): string
    {
        return $this->data['resource_reference'];
    }

    /** In the metric's configured base unit; bytes when the storage unit is byte. */
    public function amount(): int
    {
        return $this->data['size_bytes'];
    }

    public function jsonSerialize(): array
    {
        return $this->data;
    }
}
