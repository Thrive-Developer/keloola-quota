<?php

namespace Keloola\Quota\Support;

use Illuminate\Database\ConnectionInterface;
use Keloola\Quota\Contracts\ServiceQuotaEvidenceVerifier;

final class UnconfiguredQuotaEvidenceVerifier implements ServiceQuotaEvidenceVerifier
{
    public function verify(ServiceQuotaReport $report, ConnectionInterface $connection): bool
    {
        return false;
    }
}
