<?php

namespace Keloola\Quota\Contracts;

use Keloola\Quota\Support\ServiceQuotaReport;

interface ServiceQuotaTokenResolver
{
    /** Resolve a current authorized Bearer via the host's auth integration. Never persist it in the report/job. */
    public function resolve(ServiceQuotaReport $report): ?string;
}
