<?php

namespace Keloola\Quota\Support;

use Illuminate\Database\ConnectionInterface;
use Keloola\Quota\Contracts\ServiceQuotaEvidenceVerifier;
use Keloola\Quota\Services\ServiceQuotaOperations;

class OperationQuotaEvidenceVerifier implements ServiceQuotaEvidenceVerifier
{
    public function verify(ServiceQuotaReport $report, ConnectionInterface $connection): bool
    {
        if (! preg_match('/^quota-evidence:([a-f0-9-]{36}):(committed|released|uncertain)$/D', $report->get('evidence_reference'), $match)) {
            return false;
        }
        $turn = $connection->table('service_quota_operations')->where('id', $match[1])->first();
        if (! $turn || $match[2] !== $report->get('operation') || $turn->actor_reference !== $report->get('actor_reference')
            || $turn->organization_id !== $report->get('organization_id') || (int) $turn->app_id !== $report->get('app_id')
            || $turn->service_code !== $report->get('service_code') || $turn->metric_code !== $report->get('metric_code')
            || 'quota-operation:'.$turn->id !== $report->get('reservation_reference')
            || 'quota-report:'.$turn->id.':'.$match[2] !== $report->get('reference')) {
            return false;
        }
        if ($match[2] === 'committed') {
            $result = json_decode($turn->result ?? '', true);

            return $turn->state === 'completed' && $turn->completed_at !== null && (bool) $turn->billable && is_array($result)
                && $result !== []
                && hash_equals($turn->result_hash ?? '', ServiceQuotaOperations::hash($result))
                && $report->get('completion_reference') === 'quota-result:'.$turn->id && $report->get('actual_amount') === (int) $turn->amount;
        }
        if ($report->get('completion_reference') !== null || $report->get('actual_amount') !== null) {
            return false;
        }

        if ($match[2] === 'released') {
            return ($turn->state === 'failed' && $turn->failed_at !== null && $turn->failure_kind === 'verified_no_result' && $turn->result === null)
                || ($turn->state === 'completed' && $turn->completed_at !== null && $turn->failure_kind === 'unbilled_result' && ! (bool) $turn->billable);
        }

        return $turn->uncertain_at !== null && $turn->execution_started_at !== null;
    }
}
