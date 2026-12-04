<?php

namespace Keloola\Quota\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Keloola\Quota\Contracts\ServiceQuotaTokenResolver;
use Keloola\Quota\Exceptions\ServiceQuotaOperationException;
use Keloola\Quota\Support\ServiceQuotaReport;
use Throwable;

class ServiceQuotaTokens implements ServiceQuotaTokenResolver
{
    /** Call only after Accounting has authorized this actor's organization/app context. */
    public function remember(string $actor, string $organization, int $app, string $token): void
    {
        $ttl = max(1, min(900, (int) config('keloola-quota.operations.token_cache_seconds', 900)));
        $expiry = $this->expiry($token);
        if ($expiry !== null) {
            $ttl = min($ttl, $expiry - time());
        }
        if ($ttl <= 0) {
            throw new ServiceQuotaOperationException('auth_required', 401);
        }
        Cache::put($this->key($actor, $organization, $app), Crypt::encryptString($token), $ttl);
    }

    public function resolve(ServiceQuotaReport $report): ?string
    {
        try {
            $value = Cache::get($this->key($report->get('actor_reference'), $report->get('organization_id'), $report->get('app_id')));
            $token = is_string($value) ? Crypt::decryptString($value) : null;
            $expiry = $token === null ? null : $this->expiry($token);

            return $token !== null && ($expiry === null || $expiry > time()) ? $token : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function key(string $actor, string $organization, int $app): string
    {
        return 'service-quota:auth:'.hash('sha256', json_encode([$actor, strtolower($organization), $app], JSON_THROW_ON_ERROR));
    }

    private function expiry(string $token): ?int
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }
        $claims = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true);

        return is_array($claims) && is_numeric($claims['exp'] ?? null) ? (int) $claims['exp'] : null;
    }
}
