<?php

namespace Keloola\Quota\Responses;

use JsonSerializable;
use Keloola\Quota\Support\ServiceQuotaData as Data;

final class ServiceQuotaGrant implements JsonSerializable
{
    public function __construct(private array $data)
    {
        foreach (['grant_reference', 'source_type', 'source_reference', 'state', 'availability', 'starts_at'] as $key) {
            Data::text($data, $key);
        }
        Data::text($data, 'expires_at', true);
        Data::quantity($data, 'version', false);
        Data::boolean($data, 'is_unlimited');
        foreach (['amount', 'consumed', 'reserved', 'remaining'] as $key) {
            Data::quantity($data, $key);
        }
        Data::require($data['is_unlimited'] || $data['amount'] !== null);
    }

    public function reference(): string
    {
        return $this->data['grant_reference'];
    }

    public function sourceType(): string
    {
        return $this->data['source_type'];
    }

    public function amount(): ?int
    {
        return $this->data['amount'];
    }

    public function availability(): string
    {
        return $this->data['availability'];
    }

    public function jsonSerialize(): array
    {
        return $this->data;
    }
}
