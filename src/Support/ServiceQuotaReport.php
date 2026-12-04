<?php

namespace Keloola\Quota\Support;

use JsonSerializable;
use Keloola\Quota\Exceptions\ServiceQuotaOutboxException;

/** Immutable reporting intent and evidence locator. Deliberately has no token, arbitrary metadata or business body. */
final class ServiceQuotaReport implements JsonSerializable
{
    private array $data;

    public function __construct(
        string $serviceCode,
        string $organizationId,
        mixed $appId,
        string $actorReference,
        string $metricCode,
        string $operation,
        string $reference,
        ?string $reservationReference,
        ?string $completionReference,
        mixed $actualAmount,
        string $evidenceReference
    ) {
        $identity = ServiceQuotaContext::identity($serviceCode, $organizationId, $appId);
        if (! preg_match('/^[a-z][a-z0-9_-]{1,63}$/D', $metricCode)
            || ! in_array($operation, ['committed', 'released', 'uncertain', 'deleted'], true)) {
            throw new ServiceQuotaOutboxException('invalid_report');
        }
        foreach ([$actorReference, $reference, $evidenceReference] as $value) {
            self::reference($value);
        }
        if ($operation === 'deleted') {
            if ($reservationReference !== null || $completionReference !== null || $actualAmount !== null) {
                throw new ServiceQuotaOutboxException('invalid_report');
            }
        } else {
            self::reference($reservationReference);
            if ($operation === 'committed') {
                self::reference($completionReference);
                if (! is_int($actualAmount) || $actualAmount < 1 || $actualAmount > 9007199254740991) {
                    throw new ServiceQuotaOutboxException('invalid_report');
                }
            } elseif ($completionReference !== null || $actualAmount !== null) {
                throw new ServiceQuotaOutboxException('invalid_report');
            }
        }
        $this->data = $identity + ['actor_reference' => $actorReference, 'metric_code' => $metricCode,
            'operation' => $operation, 'reference' => $reference, 'reservation_reference' => $reservationReference,
            'completion_reference' => $completionReference, 'actual_amount' => $actualAmount, 'evidence_reference' => $evidenceReference];
    }

    public static function fromArray(array $data): self
    {
        $keys = ['service_code', 'organization_id', 'app_id', 'actor_reference', 'metric_code', 'operation', 'reference',
            'reservation_reference', 'completion_reference', 'actual_amount', 'evidence_reference'];
        if (array_diff(array_keys($data), $keys) || array_diff($keys, array_keys($data))
            || ! is_int($data['app_id']) || ($data['actual_amount'] !== null && ! is_int($data['actual_amount']))) {
            throw new ServiceQuotaOutboxException('invalid_report');
        }
        foreach ($keys as $key) {
            if (in_array($key, ['app_id', 'actual_amount'], true)) {
                continue;
            }
            if (! is_string($data[$key]) && ! ($data[$key] === null && in_array($key, ['reservation_reference', 'completion_reference'], true))) {
                throw new ServiceQuotaOutboxException('invalid_report');
            }
        }

        return new self($data['service_code'], $data['organization_id'], $data['app_id'], $data['actor_reference'],
            $data['metric_code'], $data['operation'], $data['reference'], $data['reservation_reference'],
            $data['completion_reference'], $data['actual_amount'], $data['evidence_reference']);
    }

    public function get(string $key): mixed
    {
        return $this->data[$key] ?? null;
    }

    public function key(): string
    {
        return hash('sha256', json_encode([$this->get('organization_id'), $this->get('service_code'),
            $this->get('operation') === 'deleted' ? 'resources' : 'reservation-results', $this->get('reference')], JSON_THROW_ON_ERROR));
    }

    public function fingerprint(?string $dependsOn = null): string
    {
        return hash('sha256', json_encode([$this->data, $dependsOn], JSON_THROW_ON_ERROR));
    }

    public function context(string $bearer): ServiceQuotaContext
    {
        return new ServiceQuotaContext($this->get('service_code'), $this->get('organization_id'), $this->get('app_id'), $bearer);
    }

    public function jsonSerialize(): array
    {
        return $this->data;
    }

    private static function reference(?string $value): void
    {
        if ($value === null || ! preg_match('/^[a-zA-Z0-9_.:-]{1,128}$/D', $value)) {
            throw new ServiceQuotaOutboxException('invalid_report');
        }
    }
}
