<?php

namespace Keloola\Quota\Support;

use JsonSerializable;
use Keloola\Quota\Exceptions\ServiceQuotaContextException;
use LogicException;

/** Explicit, immutable context. SSO remains responsible for live authorization. */
final class ServiceQuotaContext implements JsonSerializable
{
    private string $serviceCode;

    private string $organizationId;

    private int $appId;

    private string $token;

    public function __construct(mixed $serviceCode, mixed $organizationId, mixed $appId, mixed $token)
    {
        $identity = self::identity($serviceCode, $organizationId, $appId);
        if (! is_string($token) || ! preg_match('/^[\x21-\x7E]+$/D', $token)) {
            throw new ServiceQuotaContextException('bearer_token');
        }
        $this->serviceCode = $identity['service_code'];
        $this->organizationId = $identity['organization_id'];
        $this->appId = $identity['app_id'];
        $this->token = $token;
    }

    /** Validate identifiers for persisted reports without accepting or creating a credential. */
    public static function identity(mixed $serviceCode, mixed $organizationId, mixed $appId): array
    {
        if (! is_string($serviceCode) || ! preg_match('/^[a-z][a-z0-9_-]{1,63}$/D', $serviceCode)) {
            throw new ServiceQuotaContextException('service_code');
        }
        if (! is_string($organizationId) || ! preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/Di', $organizationId)) {
            throw new ServiceQuotaContextException('organization_id');
        }
        if ((! is_int($appId) && ! is_string($appId)) || ! preg_match('/^\d+$/D', (string) $appId)
            || strlen(ltrim((string) $appId, '0')) > 16 || (int) $appId < 1 || (int) $appId > 9007199254740991) {
            throw new ServiceQuotaContextException('app_id');
        }

        return ['service_code' => $serviceCode, 'organization_id' => strtolower($organizationId), 'app_id' => (int) $appId];
    }

    public function serviceCode(): string
    {
        return $this->serviceCode;
    }

    public function organizationId(): string
    {
        return $this->organizationId;
    }

    public function appId(): int
    {
        return $this->appId;
    }

    /** Only hand this to the SSO HTTP client; never persist it in an outbox or object metadata. */
    public function bearerToken(): string
    {
        return $this->token;
    }

    /** Shared runtime GET/DELETE query or PUT body context, without the credential. */
    public function parameters(): array
    {
        return ['organization_id' => $this->organizationId, 'app_id' => $this->appId];
    }

    public function jsonSerialize(): array
    {
        return ['service_code' => $this->serviceCode] + $this->parameters();
    }

    public function __debugInfo(): array
    {
        return $this->jsonSerialize() + ['bearer_token' => '[redacted]'];
    }

    public function __serialize(): array
    {
        throw new LogicException('Do not serialize a shared quota credential. Store context identifiers and resolve a Bearer token when reporting.');
    }
}
