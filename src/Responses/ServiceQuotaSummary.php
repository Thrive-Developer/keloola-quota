<?php

namespace Keloola\Quota\Responses;

use JsonSerializable;
use Keloola\Quota\Support\ServiceQuotaContext;
use Keloola\Quota\Support\ServiceQuotaData as Data;

final class ServiceQuotaSummary implements JsonSerializable
{
    private array $grants;

    public function __construct(private array $data, ServiceQuotaContext $context, string $metricCode)
    {
        Data::bound($data, $context);
        Data::require(isset($data['metric']) && is_array($data['metric']) && ($data['metric']['code'] ?? null) === $metricCode);
        Data::text($data['metric'], 'name');
        Data::text($data['metric'], 'unit');
        Data::require(in_array($data['metric']['measurement_type'] ?? null, ['counter', 'snapshot'], true));
        foreach (['usage_status', 'availability', 'as_of'] as $key) {
            Data::text($data, $key);
        }
        Data::text($data, 'resets_at', true);
        Data::boolean($data, 'is_unlimited');
        foreach (['limit', 'used', 'reserved', 'available'] as $key) {
            Data::quantity($data, $key);
        }
        Data::require($data['is_unlimited'] ? ($data['limit'] === null && $data['available'] === null) : $data['limit'] !== null);
        if ($data['usage_status'] === 'ready') {
            Data::require($data['used'] !== null && $data['reserved'] !== null && ($data['is_unlimited'] || $data['available'] !== null));
        }
        Data::rows($data, 'grants');
        $this->grants = array_map(fn (array $row) => new ServiceQuotaGrant($row), $data['grants']);
        Data::rows($data, 'usage_by_app');
        foreach ($data['usage_by_app'] as $row) {
            Data::quantity($row, 'used', false);
        }
    }

    public function metric(): array
    {
        return $this->data['metric'];
    }

    public function usageStatus(): string
    {
        return $this->data['usage_status'];
    }

    public function availability(): string
    {
        return $this->data['availability'];
    }

    public function isReady(): bool
    {
        return $this->usageStatus() === 'ready' && in_array($this->availability(), ['ready', 'depleted', 'over_capacity'], true);
    }

    public function isUnlimited(): bool
    {
        return $this->data['is_unlimited'];
    }

    public function limit(): ?int
    {
        return $this->data['limit'];
    }

    public function used(): ?int
    {
        return $this->data['used'];
    }

    public function reserved(): ?int
    {
        return $this->data['reserved'];
    }

    public function available(): ?int
    {
        return $this->data['available'];
    }

    /** @return ServiceQuotaGrant[] */
    public function grants(): array
    {
        return $this->grants;
    }

    public function jsonSerialize(): array
    {
        return $this->data;
    }
}
