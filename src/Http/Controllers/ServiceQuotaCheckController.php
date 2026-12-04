<?php

namespace Keloola\Quota\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Keloola\Quota\Exceptions\ServiceQuotaContextException;
use Keloola\Quota\Exceptions\ServiceQuotaException;
use Keloola\Quota\Http\Middleware\SetServiceQuotaContext;
use Keloola\Quota\Services\ServiceQuotaClient;
use Keloola\Quota\Support\ServiceQuotaContext;

class ServiceQuotaCheckController extends Controller
{
    private const HEADERS = ['Cache-Control' => 'no-store, private'];

    public function show(Request $request, string $serviceCode, string $metricCode): JsonResponse
    {
        $context = $request->attributes->get(SetServiceQuotaContext::CONTEXT_ATTRIBUTE);
        if (! $context instanceof ServiceQuotaContext || $context->serviceCode() !== $serviceCode
            || $context->bearerToken() !== $request->bearerToken()) {
            return $this->error('invalid_quota_context', 422);
        }
        if ($request->query->count() > 0 || $request->getContent() !== '') {
            return $this->error('invalid_request', 400);
        }
        try {
            // Resolve lazily after middleware has mapped this request, including failures in SSO configuration.
            $summary = app(ServiceQuotaClient::class)->check($context, $metricCode);

            return new JsonResponse(['status' => 'ok', 'data' => $summary->jsonSerialize()], 200, self::HEADERS);
        } catch (ServiceQuotaContextException) {
            return $this->error('invalid_quota_context', 422);
        } catch (ServiceQuotaException $exception) {
            $status = $exception->httpStatus();
            if (! in_array($status, [401, 403, 404, 409, 422, 429], true)) {
                $status = in_array($exception->errorCode(), ['service_unavailable', 'invalid_configuration'], true) ? 503 : 502;
            }

            return $this->error($exception->errorCode(), $status);
        }
    }

    private function error(string $code, int $status): JsonResponse
    {
        return new JsonResponse(['status' => 'error', 'code' => $code, 'message' => 'Service quota could not be read.'], $status, self::HEADERS);
    }
}
