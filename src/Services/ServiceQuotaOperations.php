<?php

namespace Keloola\Quota\Services;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Keloola\Quota\Exceptions\ServiceQuotaException;
use Keloola\Quota\Exceptions\ServiceQuotaOperationException;
use Keloola\Quota\Models\ServiceQuotaOperation;
use Keloola\Quota\Support\ServiceQuotaContext;
use Keloola\Quota\Support\ServiceQuotaReport;
use Throwable;

/** Durable execution/replay and reporting. The caller owns authorization and the actual service work. */
final class ServiceQuotaOperations
{
    public function begin(ServiceQuotaContext $context, string $actor, string $requestId, string $metric, int $amount, array $input): ServiceQuotaOperation
    {
        if (! config('keloola-quota.operations.enabled', false)
            || DB::connection(config('keloola-quota.outbox.connection'))->transactionLevel() > 0
            || ! Schema::connection(config('keloola-quota.outbox.connection'))->hasTable('service_quota_operations')
            || ! Schema::connection(config('keloola-quota.outbox.connection'))->hasTable(config('keloola-quota.outbox.table', 'service_quota_outbox'))) {
            throw new ServiceQuotaOperationException('quota_unavailable', 503);
        }
        if (! Str::isUuid($requestId)) {
            throw new ServiceQuotaOperationException('request_id_required', 422);
        }
        if (! preg_match('/^[a-zA-Z0-9_.:-]{1,128}$/D', $actor)
            || ! preg_match('/^[a-z][a-z0-9_-]{1,63}$/D', $metric) || $amount < 1 || $amount > 9007199254740991) {
            throw new ServiceQuotaOperationException('invalid_context', 422);
        }
        app(ServiceQuotaTokens::class)->remember($actor, $context->organizationId(), $context->appId(), $context->bearerToken());
        $this->resumeAuthentication($actor, $context);
        $key = hash('sha256', json_encode([$context->serviceCode(), $context->organizationId(), $context->appId(), $actor, strtolower($requestId)], JSON_THROW_ON_ERROR));
        $fingerprint = $this->hash([$metric, $amount, $input]);
        $turn = ServiceQuotaOperation::firstOrCreate(['operation_key' => $key], [
            'fingerprint' => $fingerprint, 'request_id' => strtolower($requestId), 'actor_reference' => $actor,
            'organization_id' => $context->organizationId(), 'app_id' => $context->appId(), 'service_code' => $context->serviceCode(),
            'metric_code' => $metric, 'amount' => $amount, 'state' => 'created',
        ]);
        if (! hash_equals($turn->fingerprint, $fingerprint)) {
            throw new ServiceQuotaOperationException('request_conflict', 409);
        }
        if ($turn->state === 'completed') {
            return $turn;
        }
        if ($turn->state === 'failed') {
            throw new ServiceQuotaOperationException('request_finished', 409);
        }
        $claim = (string) Str::uuid();
        $claimed = ServiceQuotaOperation::whereKey($turn->id)->where(function ($query) {
            $query->whereIn('state', ['created', 'rejected'])->orWhere(function ($q) {
                $q->where('state', 'reserving')->where('claim_until', '<=', now());
            });
        })->update(['state' => 'reserving', 'execution_token' => $claim, 'claim_until' => now()->addMinute()]);
        if (! $claimed) {
            throw new ServiceQuotaOperationException('request_pending', 409);
        }
        try {
            $hold = app(ServiceQuotaClient::class)->reserve($context, $turn->metric_code, $turn->amount, 'quota-operation:'.$turn->id, 'quota-request:'.$turn->id);
        } catch (ServiceQuotaException $exception) {
            ServiceQuotaOperation::whereKey($turn->id)->where('execution_token', $claim)->update([
                'state' => $exception->outcomeUnknown() || $exception->isRetryable() ? 'reserving' : 'rejected',
                'claim_until' => now()->addSeconds(30),
            ]);
            $reason = $exception->errorCode() === 'quota_exhausted' ? 'quota_exhausted'
                : match ($exception->httpStatus()) {
                    401 => 'auth_required', 403 => 'quota_forbidden', 409 => 'request_conflict', default => 'quota_unavailable'
                };
            throw new ServiceQuotaOperationException($reason, match ($reason) {
                'quota_exhausted' => 429, 'auth_required' => 401, 'quota_forbidden' => 403, 'request_conflict' => 409, default => 503
            });
        }
        if ($hold->state() !== 'held') {
            ServiceQuotaOperation::whereKey($turn->id)->where('execution_token', $claim)->update(['state' => 'uncertain', 'uncertain_at' => now()]);
            throw new ServiceQuotaOperationException('request_pending', 409);
        }
        // A replayed hold is executable only while this local claim proves no worker ever started execution.
        if (! ServiceQuotaOperation::whereKey($turn->id)->where('state', 'reserving')->where('execution_token', $claim)
            ->whereNull('execution_started_at')->update(['state' => 'running', 'execution_started_at' => now(),
                'claim_until' => now()->addSeconds(max(60, min(3600, (int) config('keloola-quota.operations.execution_lease_seconds', 900))))])) {
            throw new ServiceQuotaOperationException('request_pending', 409);
        }

        return $turn->fresh();
    }

    /** Persist a replayable result and optional host writes in the same transaction as the outbox. */
    public function complete(ServiceQuotaOperation $turn, array $result, ?callable $persist = null, bool $billable = true): void
    {
        if ($result === []) {
            $this->recordFailure($turn, true);

            return;
        }
        $reportId = DB::connection(config('keloola-quota.outbox.connection'))->transaction(function () use ($turn, $result, $persist, $billable) {
            $current = ServiceQuotaOperation::whereKey($turn->id)->lockForUpdate()->firstOrFail();
            if ($current->state === 'completed') {
                if ($current->billable !== $billable || ! hash_equals($current->result_hash, $this->hash($result))) {
                    throw new ServiceQuotaOperationException('request_conflict', 409);
                }

                return $current->result_outbox_id;
            }
            if (! in_array($current->state, ['running', 'uncertain'], true) || $current->execution_token !== $turn->execution_token) {
                throw new ServiceQuotaOperationException('request_pending', 409);
            }
            $id = app(ServiceQuotaOutbox::class)->record($this->report($current, $billable ? 'committed' : 'released'), function (ConnectionInterface $connection) use ($current, $result, $persist, $billable) {
                if ($persist !== null) {
                    $persist($connection);
                }
                $current->update(['state' => 'completed', 'result' => $result, 'result_hash' => $this->hash($result),
                    'completed_at' => now(), 'billable' => $billable, 'failure_kind' => $billable ? null : 'unbilled_result']);
            }, $current->uncertain_outbox_id);
            $current->update(['result_outbox_id' => $id]);

            return $id;
        });
        $this->deliver($reportId);
    }

    /** The host may release only when it has verified that the operation produced no result or effects. */
    public function failed(ServiceQuotaOperation $turn, bool $definitive = false): void
    {
        try {
            $this->recordFailure($turn, $definitive);
        } catch (Throwable) {
            Log::warning('Service quota outcome remains pending', ['operation_id' => $turn->id]);
        }
    }

    public function recover(): int
    {
        if (! config('keloola-quota.operations.enabled', false)) {
            return 0;
        }
        $ids = ServiceQuotaOperation::where('state', 'running')->where('claim_until', '<=', now())->limit(100)->pluck('id');
        foreach ($ids as $id) {
            $turn = ServiceQuotaOperation::find($id);
            if ($turn !== null) {
                $this->recordFailure($turn, false);
            }
        }

        return $ids->count();
    }

    private function recordFailure(ServiceQuotaOperation $turn, bool $definitive): void
    {
        $operation = $definitive ? 'released' : 'uncertain';
        $id = DB::connection(config('keloola-quota.outbox.connection'))->transaction(function () use ($turn, $definitive, $operation) {
            $current = ServiceQuotaOperation::whereKey($turn->id)->lockForUpdate()->firstOrFail();
            if ($current->state !== 'running' || $current->execution_token !== $turn->execution_token) {
                return null;
            }
            $id = app(ServiceQuotaOutbox::class)->record($this->report($current, $operation), function () use ($current, $definitive) {
                $current->update($definitive
                    ? ['state' => 'failed', 'failed_at' => now(), 'failure_kind' => 'verified_no_result']
                    : ['state' => 'uncertain', 'uncertain_at' => now(), 'failure_kind' => 'unknown_execution_result']);
            });
            $current->update([$definitive ? 'result_outbox_id' : 'uncertain_outbox_id' => $id]);

            return $id;
        });
        if (is_string($id)) {
            $this->deliver($id);
        }
    }

    private function report(ServiceQuotaOperation $turn, string $operation): ServiceQuotaReport
    {
        return new ServiceQuotaReport($turn->service_code, $turn->organization_id, $turn->app_id,
            $turn->actor_reference, $turn->metric_code, $operation, 'quota-report:'.$turn->id.':'.$operation,
            'quota-operation:'.$turn->id, $operation === 'committed' ? 'quota-result:'.$turn->id : null,
            $operation === 'committed' ? $turn->amount : null, 'quota-evidence:'.$turn->id.':'.$operation);
    }

    private function deliver(string $id): void
    {
        try {
            app(ServiceQuotaOutboxWorker::class)->deliver($id);
        } catch (Throwable) {
            Log::warning('Service quota report awaits recovery', ['report_id' => $id]);
        }
    }

    private function resumeAuthentication(string $actor, ServiceQuotaContext $context): void
    {
        $outbox = app(ServiceQuotaOutbox::class);
        $ids = DB::connection(config('keloola-quota.outbox.connection'))->table(config('keloola-quota.outbox.table', 'service_quota_outbox'))
            ->where('state', 'blocked')->where('last_error', 'authentication_required')
            ->where('report->actor_reference', $actor)->where('report->organization_id', $context->organizationId())
            ->where('report->app_id', $context->appId())->limit(100)->pluck('id');
        foreach ($ids as $id) {
            $report = $outbox->inspect($id)['report'];
            if ($report['actor_reference'] === $actor && $report['organization_id'] === $context->organizationId() && $report['app_id'] === $context->appId()) {
                $outbox->resume($id);
            }
        }
    }

    public static function hash(array $value): string
    {
        return hash('sha256', json_encode(self::sorted($value), JSON_THROW_ON_ERROR));
    }

    private static function sorted(array $value): array
    {
        foreach ($value as &$item) {
            if (is_array($item)) {
                $item = self::sorted($item);
            }
        }
        unset($item);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
