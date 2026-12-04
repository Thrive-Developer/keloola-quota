<?php

namespace Keloola\Quota\Support;

use Keloola\Quota\Exceptions\ServiceQuotaException;

/** Validate without coercing missing, unknown or malformed values into spendable capacity. */
final class ServiceQuotaData
{
    public static function require(bool $condition): void
    {
        if (! $condition) {
            throw new ServiceQuotaException('invalid_response');
        }
    }

    public static function text(array $data, string $key, bool $nullable = false): void
    {
        self::require(array_key_exists($key, $data) && (($nullable && $data[$key] === null)
            || (is_string($data[$key]) && $data[$key] !== '')));
    }

    public static function quantity(array $data, string $key, bool $nullable = true, int $minimum = 0): void
    {
        self::require(array_key_exists($key, $data) && (($nullable && $data[$key] === null)
            || (is_int($data[$key]) && $data[$key] >= $minimum && $data[$key] <= 9007199254740991)));
    }

    public static function boolean(array $data, string $key): void
    {
        self::require(array_key_exists($key, $data) && is_bool($data[$key]));
    }

    public static function rows(array $data, string $key): void
    {
        self::require(isset($data[$key]) && is_array($data[$key]) && array_values($data[$key]) === $data[$key]);
        foreach ($data[$key] as $row) {
            self::require(is_array($row));
        }
    }

    public static function bound(array $data, ServiceQuotaContext $context): void
    {
        self::require(($data['organization_id'] ?? null) === $context->organizationId()
            && ($data['service_code'] ?? null) === $context->serviceCode());
    }
}
