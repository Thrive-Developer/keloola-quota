<?php

namespace Keloola\Quota\Services;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Keloola\Quota\Exceptions\ServiceQuotaOperationException;
use Keloola\Quota\Models\ServiceQuotaOperation;
use Keloola\Quota\Support\ServiceQuotaContext;
use Keloola\Quota\Support\ServiceQuotaUploadMetadata;
use Throwable;

/** Configured service integration. Only the host knows how to authorize/map its organization and actor. */
final class ServiceQuotaUsage
{
    public const RESULT_RECEIVED = 'keloola.quota.service_result_received';

    public function __construct(private Closure $contextResolver) {}

    public function enabled(string $profile): bool
    {
        return (bool) config('keloola-quota.services.'.$profile.'.enabled', false);
    }

    public function begin(Request $request, string $profile, array $scope, array $input, ?int $amount = null): ?ServiceQuotaOperation
    {
        $configuration = config('keloola-quota.services.'.$profile);
        if (! is_array($configuration)) {
            throw new ServiceQuotaOperationException('invalid_context', 422);
        }
        if (! $this->enabled($profile)) {
            return null;
        }
        $request->attributes->set(self::RESULT_RECEIVED, false);
        $serviceCode = $configuration['service_code'] ?? null;
        if (! is_string($serviceCode)) {
            throw new ServiceQuotaOperationException('invalid_context', 422);
        }
        $resolved = ($this->contextResolver)($request, $serviceCode, $scope);
        if (! is_array($resolved) || ! ($resolved['context'] ?? null) instanceof ServiceQuotaContext
            || ! is_string($resolved['actor_reference'] ?? null)
            || $resolved['context']->serviceCode() !== $serviceCode) {
            throw new ServiceQuotaOperationException('invalid_context', 422);
        }
        // Only server-side request attributes can reuse this ID within the same HTTP lifecycle.
        // Body/query/header identities never select a persisted operation.
        $identityKey = 'keloola.quota.usage_identity.'.ServiceQuotaOperations::hash([
            $profile, $scope, $resolved['context']->jsonSerialize(), $resolved['actor_reference'],
        ]);
        $requestId = $request->attributes->get($identityKey);
        if ($requestId === null) {
            $requestId = (string) Str::uuid();
            $request->attributes->set($identityKey, $requestId);
        }
        $metric = $configuration['metric_code'] ?? null;
        $amount ??= $configuration['amount'] ?? 1;
        if (! is_string($metric) || ! is_int($amount)) {
            throw new ServiceQuotaOperationException('invalid_context', 422);
        }

        return app(ServiceQuotaOperations::class)->begin($resolved['context'], $resolved['actor_reference'], $requestId,
            $metric, $amount, [$scope, $input]);
    }

    /** S3 Metadata options from a persisted running operation, with no credentials. */
    public function uploadMetadata(?ServiceQuotaOperation $operation): array
    {
        return app(ServiceQuotaUploadMetadata::class)->fromOperation($operation);
    }

    public function complete(?ServiceQuotaOperation $operation, array $result, ?callable $persist = null, bool $billable = true): void
    {
        if ($operation === null) {
            if ($persist !== null) {
                $persist();
            }

            return;
        }
        app(ServiceQuotaOperations::class)->complete($operation, $result, $persist, $billable);
    }

    /** HTTP refusal without service progress is definitive; all other failures keep the hold uncertain. */
    public function failed(?ServiceQuotaOperation $operation, Throwable $error, bool $progress): void
    {
        if ($operation !== null) {
            app(ServiceQuotaOperations::class)->failed($operation, ! $progress && in_array((int) $error->getCode(), [400, 401, 403, 404, 422, 429], true));
        }
    }
}
