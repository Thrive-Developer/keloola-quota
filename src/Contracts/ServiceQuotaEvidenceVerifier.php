<?php

namespace Keloola\Quota\Contracts;

use Illuminate\Database\ConnectionInterface;
use Keloola\Quota\Support\ServiceQuotaReport;

interface ServiceQuotaEvidenceVerifier
{
    /** Check durable local business evidence and identity using this same database connection. No provider calls. */
    public function verify(ServiceQuotaReport $report, ConnectionInterface $connection): bool;
}
