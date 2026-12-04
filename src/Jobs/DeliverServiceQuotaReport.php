<?php

namespace Keloola\Quota\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Keloola\Quota\Services\ServiceQuotaOutboxWorker;

/** The queue payload contains only the local outbox UUID. Persist evidence before dispatching after commit. */
class DeliverServiceQuotaReport implements ShouldQueue
{
    public int $tries = 1;

    public function __construct(public string $reportId) {}

    public function handle(ServiceQuotaOutboxWorker $worker): void
    {
        $worker->deliver($this->reportId);
    }
}
