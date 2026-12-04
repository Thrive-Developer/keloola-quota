<?php

namespace Keloola\Quota\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Keloola\Quota\Exceptions\ServiceQuotaContextException;
use Keloola\Quota\Exceptions\ServiceQuotaException;
use Keloola\Quota\Responses\ServiceQuotaGrant;
use Keloola\Quota\Responses\ServiceQuotaReservation;
use Keloola\Quota\Responses\ServiceQuotaSummary;
use Keloola\Quota\Support\ServiceQuotaContext;

/** Stateless SSO client. No local balance, profile cache, redirect or implicit retry. */
class ServiceQuotaClient
{
    private string $baseUrl;

    public function __construct(private Factory $http, string $baseUrl, private float $timeout = 15, private float $connectTimeout = 5)
    {
        $url = parse_url($baseUrl);
        $loopback = is_array($url) && in_array(strtolower(trim($url['host'] ?? '', '[]')), ['localhost', '127.0.0.1', '::1'], true);
        if (! is_array($url) || empty($url['host']) || ! in_array($url['scheme'] ?? '', ['http', 'https'], true)
            || ($url['scheme'] !== 'https' && ! $loopback) || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])
            || preg_match('/[\\\\\x00-\x20\x7f]/', $baseUrl) || ! is_finite($timeout) || ! is_finite($connectTimeout)
            || $timeout <= 0 || $timeout > 120 || $connectTimeout <= 0 || $connectTimeout > 30 || $connectTimeout > $timeout) {
            throw new ServiceQuotaException('invalid_configuration');
        }
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public function check(ServiceQuotaContext $context, mixed $metricCode): ServiceQuotaSummary
    {
        $this->metric($metricCode);

        return new ServiceQuotaSummary($this->read($context, 'check', $metricCode), $context, $metricCode);
    }

    public function grant(ServiceQuotaContext $context, mixed $reference): ServiceQuotaGrant
    {
        $this->reference($reference);
        $grant = new ServiceQuotaGrant($this->read($context, 'grants', $reference));
        if ($grant->reference() !== $reference) {
            throw new ServiceQuotaException('invalid_response');
        }

        return $grant;
    }

    public function reservation(ServiceQuotaContext $context, mixed $reference): ServiceQuotaReservation
    {
        $this->reference($reference);

        return new ServiceQuotaReservation($this->read($context, 'reservations', $reference), $context, $reference);
    }








    private function read(ServiceQuotaContext $context, string $resource, string $reference): array
    {
        return $this->request($context, 'GET', $resource, $reference)['data'];
    }

    private function request(ServiceQuotaContext $context, string $method, string $resource, string $reference, array $parameters = []): array
    {
        $endpoint = $this->baseUrl.'/api/services/'.rawurlencode($context->serviceCode()).'/quota/v1/'.$resource.'/'.rawurlencode($reference);
        $write = $method !== 'GET';
        $parameters = $context->parameters() + $parameters;
        try {
            $request = $this->http->withToken($context->bearerToken())->acceptJson()->withoutRedirecting()
                ->timeout($this->timeout)->connectTimeout($this->connectTimeout);
            $response = $method === 'PUT'
                ? $request->asJson()->put($endpoint, $parameters)
                : $request->send($method, $endpoint, ['query' => $parameters]);
        } catch (ConnectionException) {
            // Do not retain a previous exception that may contain a credential-bearing request.
            throw new ServiceQuotaException('service_unavailable', null, true, $write);
        }
        if (! $response->successful()) {
            $code = $response->json('code');
            $code = is_string($code) && preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $code) ? $code : 'request_failed';
            $status = $response->status();
            throw new ServiceQuotaException($code, $status, $status === 429 || $status >= 500,
                $write && ($status >= 500 || $status === 408 || ($status >= 300 && $status < 400)));
        }
        $body = $response->json();
        if (! is_array($body) || ($body['status'] ?? null) !== 'ok' || ! isset($body['data']) || ! is_array($body['data'])) {
            throw new ServiceQuotaException('invalid_response', null, false, $write);
        }

        return ['data' => $body['data'], 'status' => $response->status()];
    }

    private function reference(mixed $reference, string $field = 'reference'): void
    {
        if (! is_string($reference) || ! preg_match('/^[a-zA-Z0-9_.:-]{1,128}$/D', $reference)) {
            throw new ServiceQuotaContextException($field);
        }
    }

    private function metric(mixed $metricCode): void
    {
        if (! is_string($metricCode) || ! preg_match('/^[a-z][a-z0-9_-]{1,63}$/D', $metricCode)) {
            throw new ServiceQuotaContextException('metric_code');
        }
    }

}
