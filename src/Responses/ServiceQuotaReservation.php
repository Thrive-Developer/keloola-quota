<?php

namespace Keloola\Quota\Responses;

use JsonSerializable;
use Keloola\Quota\Support\ServiceQuotaContext;
use Keloola\Quota\Support\ServiceQuotaData as Data;

final class ServiceQuotaReservation implements JsonSerializable
{
    public function __construct(private array $data, ServiceQuotaContext $context, string $reference, private ?bool $created = null)
    {
        Data::bound($data, $context);
        Data::require(($data['reference'] ?? null) === $reference);
        foreach (['metric_code', 'state', 'request_reference', 'reserved_at', 'lease_expires_at'] as $key) {
            Data::text($data, $key);
        }
        Data::quantity($data, 'amount', false, 1);
        Data::require(in_array($data['state'], ['held', 'committed', 'released', 'uncertain'], true));
        foreach (['committed_at', 'released_at', 'completion_reference'] as $key) {
            Data::text($data, $key, true);
        }
        Data::rows($data, 'allocations');
        foreach ($data['allocations'] as $allocation) {
            Data::text($allocation, 'grant_reference', true);
            Data::quantity($allocation, 'amount', false, 1);
        }
    }

    public function reference(): string
    {
        return $this->data['reference'];
    }

    public function state(): string
    {
        return $this->data['state'];
    }

    public function amount(): int
    {
        return $this->data['amount'];
    }

    /** null on reads; false on an idempotent write replay. */
    public function wasCreated(): ?bool
    {
        return $this->created;
    }

    public function metricCode(): string
    {
        return $this->data['metric_code'];
    }

    public function requestReference(): string
    {
        return $this->data['request_reference'];
    }

    public function completionReference(): ?string
    {
        return $this->data['completion_reference'];
    }

    public function jsonSerialize(): array
    {
        return $this->data;
    }
}
