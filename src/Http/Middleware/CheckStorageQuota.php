<?php

namespace Keloola\Quota\Http\Middleware;

use Closure;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Keloola\Quota\Services\ServiceQuotaClient;
use Keloola\Quota\Support\ServiceQuotaContext;
use Throwable;

class CheckStorageQuota
{
    /** Shared storage is a best-effort attachment check, never a prerequisite for saving business data. */
    public function handle(Request $request, Closure $next, ?string $warningTranslation = null)
    {
        $quotaExceeded = $request->allFiles() !== [] && $this->quotaIsDepleted($request);
        if ($quotaExceeded) {
            $request->files->replace([]);
            // Keep this same request instance, including non-file inputs and authorized tenant context.
            (function () {
                $this->convertedFiles = [];
            })->call($request);
        }

        $response = $next($request);
        if ($quotaExceeded && $response instanceof JsonResponse && $response->isSuccessful()) {
            $data = $response->getData(true);
            if (is_array($data) && ! array_is_list($data) && (! isset($data['message']) || is_string($data['message']))) {
                $message = trim($data['message'] ?? '');
                $data['message'] = $message.($message === '' ? '' : '. ').__($warningTranslation ?? config('keloola-quota.storage.warning_translation', 'keloola-quota::messages.storage_quota_exceeded'));
                $response->setData($data);
            }
        }

        return $response;
    }

    private function quotaIsDepleted(Request $request): bool
    {
        try {
            $context = new ServiceQuotaContext(
                config('keloola-quota.storage.service_code', 'keloola-file'),
                $request->attributes->get(SetServiceQuotaContext::ORGANIZATION_ATTRIBUTE),
                $request->attributes->get(SetServiceQuotaContext::APP_ATTRIBUTE),
                $request->bearerToken() ?: $request->cookie('token'),
            );
            // A separate short-lived client bounds quota-check latency without changing AI/API timeouts.
            $client = new ServiceQuotaClient(app(Factory::class), (string) config('keloola-quota.sso.base_url'),
                (float) config('keloola-quota.storage.check_timeout', 2),
                (float) config('keloola-quota.storage.connect_timeout', 1));
            $quota = $client->check($context, config('keloola-quota.storage.shared_metric_code', 'storage_space'));
            if (! $quota->isReady() || $quota->metric()['measurement_type'] !== 'snapshot' || $quota->metric()['unit'] !== 'byte') {
                return false; // Unknown/unsupported usage is not evidence that quota is exhausted.
            }

            return ! $quota->isUnlimited() && $quota->available() !== null && $quota->available() <= 0;
        } catch (Throwable $exception) {
            try {
                Log::notice('Storage quota check unavailable; continuing the business request.', ['exception_class' => $exception::class]);
            } catch (Throwable) {
                // Diagnostics must not turn this optional check into a transaction dependency either.
            }

            return false;
        }
    }
}
