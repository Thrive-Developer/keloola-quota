<?php

namespace Keloola\Quota\Services;

use JsonSerializable;
use Keloola\Quota\Exceptions\ServiceQuotaContextException;
use Keloola\Quota\Responses\ServiceQuotaGrant;
use Keloola\Quota\Responses\ServiceQuotaReservation;
use Keloola\Quota\Responses\ServiceQuotaResource;
use Keloola\Quota\Responses\ServiceQuotaSummary;
use Keloola\Quota\Support\ServiceQuotaContext;
use LogicException;

/** Each service() call and each fluent selector returns a separate scope. */
final class ServiceQuotaScope implements JsonSerializable
{
    private mixed $appId = null;

    private mixed $organizationId = null;

    private mixed $token = null;

    public function __construct(private string $serviceCode, private ?ServiceQuotaClient $client = null)
    {
        if (! preg_match('/^[a-z][a-z0-9_-]{1,63}$/D', $serviceCode)) {
            throw new ServiceQuotaContextException('service_code');
        }
    }

    public function app(mixed $appId): self
    {
        $scope = clone $this;
        $scope->appId = $appId;

        return $scope;
    }

    public function for(mixed $organizationId): self
    {
        $scope = clone $this;
        $scope->organizationId = $organizationId;

        return $scope;
    }

    public function withToken(mixed $token): self
    {
        $scope = clone $this;
        $scope->token = $token;

        return $scope;
    }

    public function context(): ServiceQuotaContext
    {
        return new ServiceQuotaContext($this->serviceCode, $this->organizationId, $this->appId, $this->token);
    }

    public function check(mixed $metricCode): ServiceQuotaSummary
    {
        $context = $this->context();

        return $this->client()->check($context, $metricCode);
    }

    /** Full authoritative breakdown for one explicitly selected metric; uses the same single read as check(). */
    public function report(mixed $metricCode): ServiceQuotaSummary
    {
        return $this->check($metricCode);
    }

    public function grant(mixed $reference): ServiceQuotaGrant
    {
        $context = $this->context();

        return $this->client()->grant($context, $reference);
    }

    public function reservation(mixed $reference): ServiceQuotaReservation
    {
        $context = $this->context();

        return $this->client()->reservation($context, $reference);
    }

    public function reserve(mixed $metricCode, mixed $amount, mixed $reservationReference, mixed $requestReference): ServiceQuotaReservation
    {
        $context = $this->context();

        return $this->client()->reserve($context, $metricCode, $amount, $reservationReference, $requestReference);
    }

    public function commit(mixed $reservationReference, mixed $resultReference, mixed $completionReference, mixed $actualAmount, mixed $evidenceReference = null): ServiceQuotaReservation
    {
        $context = $this->context();

        return $this->client()->commit($context, $reservationReference, $resultReference, $completionReference, $actualAmount, $evidenceReference);
    }

    public function release(mixed $reservationReference, mixed $resultReference, mixed $evidenceReference = null): ServiceQuotaReservation
    {
        $context = $this->context();

        return $this->client()->release($context, $reservationReference, $resultReference, $evidenceReference);
    }

    public function uncertain(mixed $reservationReference, mixed $resultReference): ServiceQuotaReservation
    {
        $context = $this->context();

        return $this->client()->uncertain($context, $reservationReference, $resultReference);
    }

    public function deleteResource(mixed $resourceReference, mixed $evidenceReference): ServiceQuotaResource
    {
        $context = $this->context();

        return $this->client()->deleteResource($context, $resourceReference, $evidenceReference);
    }

    private function client(): ServiceQuotaClient
    {
        return $this->client ?? app(ServiceQuotaClient::class);
    }

    public function jsonSerialize(): array
    {
        // Resolve first: partial or invalid values must never be passed along as usable context.
        return $this->context()->jsonSerialize();
    }

    public function __debugInfo(): array
    {
        return ['service_code' => $this->serviceCode, 'context' => '[explicit service scope]', 'bearer_token' => '[redacted]'];
    }

    public function __serialize(): array
    {
        throw new LogicException('Do not serialize a shared quota credential. Store context identifiers and resolve a Bearer token when reporting.');
    }
}
