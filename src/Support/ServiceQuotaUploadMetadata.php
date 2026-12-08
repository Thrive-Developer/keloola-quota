<?php

namespace Keloola\Quota\Support;

use Illuminate\Support\Str;
use Keloola\Quota\Exceptions\ServiceQuotaContextException;
use Keloola\Quota\Exceptions\ServiceQuotaOperationException;
use Keloola\Quota\Models\ServiceQuotaOperation;

/** Builds S3 Metadata options only. Does not authorize, reserve, sign URLs or upload objects. */
final class ServiceQuotaUploadMetadata
{
    public function fromOperation(?ServiceQuotaOperation $operation): array
    {
        // A configured disabled service returns no operation and needs no quota metadata.
        if ($operation === null) {
            return [];
        }
        if (! $operation->exists || ! is_string($operation->getKey()) || ! Str::isUuid($operation->getKey())) {
            throw new ServiceQuotaOperationException('invalid_context', 422);
        }

        // Use the package connection and persisted identity, never caller-edited model attributes.
        $current = ServiceQuotaOperation::find($operation->getKey());
        if ($current === null) {
            throw new ServiceQuotaOperationException('invalid_context', 422);
        }
        if ($current->state !== 'running' || $current->execution_started_at === null
            || $current->claim_until === null || $current->claim_until->lessThanOrEqualTo(now())
            || ! is_string($current->execution_token) || $current->execution_token === ''
            || ! is_string($operation->execution_token)
            || ! hash_equals($current->execution_token, $operation->execution_token)) {
            throw new ServiceQuotaOperationException('request_pending', 409);
        }
        try {
            $identity = ServiceQuotaContext::identity($current->service_code, $current->organization_id, $current->app_id);
        } catch (ServiceQuotaContextException) {
            throw new ServiceQuotaOperationException('invalid_context', 422);
        }
        if (! is_string($current->metric_code) || ! preg_match('/^[a-z][a-z0-9_-]{1,63}$/D', $current->metric_code)) {
            throw new ServiceQuotaOperationException('invalid_context', 422);
        }

        return [
            'keloola-service-code' => $identity['service_code'],
            'keloola-organization-id' => $identity['organization_id'],
            'keloola-app-id' => (string) $identity['app_id'],
            'keloola-metric-code' => $current->metric_code,
            'keloola-quota-reference' => 'quota-operation:'.$current->id,
        ];
    }
}
