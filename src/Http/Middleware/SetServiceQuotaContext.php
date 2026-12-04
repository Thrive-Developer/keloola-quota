<?php

namespace Keloola\Quota\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Keloola\Quota\Exceptions\ServiceQuotaContextException;
use Keloola\Quota\Support\ServiceQuotaContext;

/** Host authentication middleware maps authorized identifiers into request attributes first. */
class SetServiceQuotaContext
{
    public const APP_ATTRIBUTE = 'keloola.quota.app_id';

    public const ORGANIZATION_ATTRIBUTE = 'keloola.quota.organization_id';

    public const CONTEXT_ATTRIBUTE = 'keloola.quota.service_context';

    public function handle(Request $request, Closure $next, ?string $serviceCode = null)
    {
        $request->attributes->remove(self::CONTEXT_ATTRIBUTE);
        try {
            $context = new ServiceQuotaContext($serviceCode ?? $request->route('serviceCode'), $request->attributes->get(self::ORGANIZATION_ATTRIBUTE),
                $request->attributes->get(self::APP_ATTRIBUTE), $request->bearerToken());
        } catch (ServiceQuotaContextException $exception) {
            return new JsonResponse(['status' => 'error', 'code' => 'invalid_quota_context', 'message' => $exception->getMessage()],
                $exception->field() === 'bearer_token' ? 401 : 422, ['Cache-Control' => 'no-store, private']);
        }
        $request->attributes->set(self::CONTEXT_ATTRIBUTE, $context);

        return $next($request);
    }
}
