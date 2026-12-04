<?php

namespace Keloola\Quota\Support;

use Keloola\Quota\Contracts\ServiceQuotaTokenResolver;

final class UnconfiguredQuotaTokenResolver implements ServiceQuotaTokenResolver
{
    public function resolve(ServiceQuotaReport $report): ?string
    {
        return null;
    }
}
