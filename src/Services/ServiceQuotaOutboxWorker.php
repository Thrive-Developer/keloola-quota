<?php

namespace Keloola\Quota\Services;

use Keloola\Quota\Contracts\ServiceQuotaTokenResolver;
use Keloola\Quota\Exceptions\ServiceQuotaContextException;
use Keloola\Quota\Exceptions\ServiceQuotaException;
use Throwable;

final class ServiceQuotaOutboxWorker
{
    public function __construct(private ServiceQuotaOutbox $outbox, private ServiceQuotaClient $client, private ServiceQuotaTokenResolver $tokens) {}

    public function deliver(string $id): string
    {
        $claim = $this->outbox->claim($id);
        if (! $claim) {
            return 'skipped';
        }
        try {
            $report = $this->outbox->report($claim);
        } catch (Throwable) {
            $this->outbox->blocked($claim, 'invalid_report');

            return 'blocked';
        }
        try {
            $verified = $this->outbox->verified($report);
        } catch (Throwable) {
            $verified = false;
        }
        if (! $verified) {
            $this->outbox->blocked($claim, 'evidence_unverified');

            return 'blocked';
        }
        try {
            $token = $this->tokens->resolve($report);
            $context = $token === null ? null : $report->context($token);
        } catch (Throwable) {
            $context = null;
        }
        if ($context === null) {
            $this->outbox->blocked($claim, 'authentication_required');

            return 'blocked';
        }
        try {
            $reference = $report->get('reference');
            $reservation = $report->get('reservation_reference');
            $evidence = $report->get('evidence_reference');
            switch ($report->get('operation')) {
                case 'committed':
                    $result = $this->client->commit($context, $reservation, $reference, $report->get('completion_reference'), $report->get('actual_amount'), $evidence);
                    break;
                case 'released':
                    $result = $this->client->release($context, $reservation, $reference, $evidence);
                    break;
                case 'uncertain':
                    $result = $this->client->uncertain($context, $reservation, $reference);
                    break;
                case 'deleted':
                    $result = $this->client->deleteResource($context, $reference, $evidence);
                    break;
            }
            // SSO replays the exact immutable event. Do not infer a previous amount solely from reservation state.
            $data = $result->jsonSerialize();
            if (($data['metric_code'] ?? null) !== $report->get('metric_code')) {
                throw new ServiceQuotaException('invalid_response', null, false, true);
            }
            $this->outbox->delivered($claim);

            return 'delivered';
        } catch (ServiceQuotaContextException) {
            $this->outbox->blocked($claim, 'invalid_report');
        } catch (ServiceQuotaException $exception) {
            if ($exception->isRetryable() || $exception->outcomeUnknown()) {
                $this->outbox->retry($claim, $exception->errorCode());

                return 'pending';
            }
            $this->outbox->blocked($claim, $exception->httpStatus() === 401 ? 'authentication_required' : $exception->errorCode());
        } catch (Throwable) {
            // Never save raw exception/request strings. A crash after SSO applied a write is recoverable by replay.
            $this->outbox->retry($claim, 'delivery_failed');

            return 'pending';
        }

        return 'blocked';
    }
}
