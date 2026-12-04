<?php

namespace Keloola\Quota\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Keloola\Quota\Contracts\ServiceQuotaEvidenceVerifier;
use Keloola\Quota\Exceptions\ServiceQuotaOutboxException;
use Keloola\Quota\Support\ServiceQuotaReport;

final class ServiceQuotaOutbox
{
    public function __construct(private ConnectionInterface $connection, private ServiceQuotaEvidenceVerifier $verifier, private string $table = 'service_quota_outbox')
    {
        if (! preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,47}$/D', $table)) {
            throw new ServiceQuotaOutboxException('invalid_configuration');
        }
    }

    /** Callback persists local business state/evidence on the provided connection. Never call a provider here. */
    public function record(ServiceQuotaReport $report, callable $persist, ?string $dependsOn = null): string
    {
        if ($dependsOn !== null) {
            if (! Str::isUuid($dependsOn)) {
                throw new ServiceQuotaOutboxException('invalid_dependency');
            }
            $dependsOn = strtolower($dependsOn);
        }
        try {
            return $this->connection->transaction(function () use ($report, $persist, $dependsOn) {
                if ($existing = $this->query()->where('idempotency_key', $report->key())->first()) {
                    return $this->existing($existing, $report, $dependsOn);
                }
                if ($dependsOn !== null) {
                    $parent = $this->query()->where('id', $dependsOn)->first();
                    if (! $parent) {
                        throw new ServiceQuotaOutboxException('invalid_dependency');
                    }
                    $prior = $this->report($parent);
                    foreach (['organization_id', 'app_id', 'service_code', 'metric_code'] as $key) {
                        if ($prior->get($key) !== $report->get($key)) {
                            throw new ServiceQuotaOutboxException('invalid_dependency');
                        }
                    }
                    if ($report->get('operation') === 'deleted' && ($prior->get('operation') !== 'committed'
                        || $prior->get('completion_reference') !== $report->get('reference'))) {
                        throw new ServiceQuotaOutboxException('invalid_dependency');
                    }
                }
                $persist($this->connection);
                if (! $this->verified($report)) {
                    throw new ServiceQuotaOutboxException('evidence_unverified');
                }
                $id = (string) Str::uuid();
                $now = CarbonImmutable::now('UTC');
                $this->query()->insert(['id' => $id, 'idempotency_key' => $report->key(), 'fingerprint' => $report->fingerprint($dependsOn),
                    'report' => json_encode($report, JSON_THROW_ON_ERROR), 'depends_on' => $dependsOn,
                    'state' => 'pending', 'attempts' => 0, 'available_at' => $now, 'created_at' => $now, 'updated_at' => $now]);

                return $id;
            });
        } catch (QueryException $exception) {
            // A concurrent winner may have inserted this key. The failed callback transaction was rolled back.
            if (in_array((string) $exception->getCode(), ['23000', '23505'], true)
                && ($existing = $this->query()->where('idempotency_key', $report->key())->first())) {
                return $this->existing($existing, $report, $dependsOn);
            }
            throw $exception;
        }
    }

    public function verified(ServiceQuotaReport $report): bool
    {
        return $this->verifier->verify($report, $this->connection);
    }

    public function inspect(string $id): ?array
    {
        $row = $this->query()->where('id', $id)->first();
        if (! $row) {
            return null;
        }

        return ['id' => $row->id, 'report' => $this->report($row)->jsonSerialize(), 'depends_on' => $row->depends_on,
            'state' => $row->state, 'attempts' => (int) $row->attempts, 'last_error' => $row->last_error,
            'available_at' => $row->available_at, 'delivered_at' => $row->delivered_at];
    }

    public function dueIds(int $limit = 100): array
    {
        if ($limit < 1 || $limit > 1000) {
            throw new ServiceQuotaOutboxException('invalid_limit');
        }

        return $this->eligible()->orderBy('created_at')->orderBy('id')->limit($limit)->pluck('id')->all();
    }

    /** Compare-and-swap claim. No database transaction or row lock is held over HTTP. */
    public function claim(string $id): ?object
    {
        if ($this->connection->transactionLevel() > 0) {
            throw new ServiceQuotaOutboxException('delivery_inside_transaction');
        }
        // Delivered dependencies are immutable. Check them before the update to avoid a MySQL self-table subquery.
        if (! $this->eligible()->where('id', $id)->exists()) {
            return null;
        }
        $token = (string) Str::uuid();
        $now = CarbonImmutable::now('UTC');
        if (! $this->available()->where('id', $id)->update(['state' => 'processing', 'claim_token' => $token,
            'claim_until' => $now->addMinutes(5), 'attempts' => new Expression('attempts + 1'), 'updated_at' => $now])) {
            return null;
        }

        return $this->query()->where('id', $id)->where('claim_token', $token)->first();
    }

    public function report(object $row): ServiceQuotaReport
    {
        $report = ServiceQuotaReport::fromArray(json_decode($row->report, true, 512, JSON_THROW_ON_ERROR));
        if (! hash_equals($row->fingerprint, $report->fingerprint($row->depends_on)) || ! hash_equals($row->idempotency_key, $report->key())) {
            throw new ServiceQuotaOutboxException('invalid_report');
        }

        return $report;
    }

    public function delivered(object $claim): void
    {
        $this->finish($claim, ['state' => 'delivered', 'delivered_at' => CarbonImmutable::now('UTC'), 'last_error' => null]);
    }

    public function blocked(object $claim, string $code): void
    {
        $this->finish($claim, ['state' => 'blocked', 'last_error' => $this->safeCode($code)]);
    }

    public function retry(object $claim, string $code): void
    {
        $seconds = min(3600, 30 * (2 ** min(7, max(0, (int) $claim->attempts - 1))));
        $this->finish($claim, ['state' => 'pending', 'last_error' => $this->safeCode($code),
            'available_at' => CarbonImmutable::now('UTC')->addSeconds($seconds)]);
    }

    /** Resume only after the host has fixed auth/evidence/access; identifiers and payload remain immutable. */
    public function resume(string $id): bool
    {
        return (bool) $this->query()->where('id', $id)->where('state', 'blocked')->update([
            'state' => 'pending', 'available_at' => CarbonImmutable::now('UTC'), 'last_error' => null, 'updated_at' => CarbonImmutable::now('UTC'),
        ]);
    }

    private function existing(object $row, ServiceQuotaReport $report, ?string $dependsOn): string
    {
        if (! hash_equals($row->fingerprint, $report->fingerprint($dependsOn))) {
            throw new ServiceQuotaOutboxException('idempotency_conflict');
        }

        return $row->id;
    }

    private function query()
    {
        return $this->connection->table($this->table);
    }

    private function eligible()
    {
        return $this->available()->where(function ($query) {
            $query->whereNull('depends_on')->orWhereExists(function ($parent) {
                $parent->selectRaw('1')->from($this->table.' as quota_report_parent')
                    ->whereColumn('quota_report_parent.id', $this->table.'.depends_on')->where('quota_report_parent.state', 'delivered');
            });
        });
    }

    private function available()
    {
        $now = CarbonImmutable::now('UTC');

        return $this->query()->where(function ($query) use ($now) {
            $query->where(function ($q) use ($now) {
                $q->where('state', 'pending')->where('available_at', '<=', $now);
            })->orWhere(function ($q) use ($now) {
                $q->where('state', 'processing')->where('claim_until', '<=', $now);
            });
        });
    }

    private function finish(object $claim, array $values): void
    {
        $this->query()->where('id', $claim->id)->where('state', 'processing')->where('claim_token', $claim->claim_token)
            ->update($values + ['claim_token' => null, 'claim_until' => null, 'updated_at' => CarbonImmutable::now('UTC')]);
    }

    private function safeCode(string $code): string
    {
        return preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $code) ? $code : 'delivery_failed';
    }
}
