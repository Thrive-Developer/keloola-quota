<?php

namespace Keloola\Quota\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Keloola\Quota\Exceptions\ServiceQuotaContextException;
use Keloola\Quota\Exceptions\ServiceQuotaException;
use Keloola\Quota\Services\ServiceQuotaClient;
use Keloola\Quota\Services\ServiceQuotaScope;
use Keloola\Quota\Support\ServiceQuotaContext;
use PHPUnit\Framework\TestCase;

class ServiceQuotaClientTest extends TestCase
{
    private Factory $http;

    private ServiceQuotaClient $client;

    private ServiceQuotaContext $context;

    private function summary(): array
    {
        return json_decode(file_get_contents(__DIR__.'/Fixtures/quota-summary.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    private function reservation(): array
    {
        return json_decode(file_get_contents(__DIR__.'/Fixtures/quota-reservation.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->http = new Factory;
        $this->http->preventStrayRequests();
        $this->client = new ServiceQuotaClient($this->http, 'https://sso.example.test/base', 2, 1);
        $this->context = new ServiceQuotaContext('ai-chat', '11111111-1111-4111-8111-111111111111', 2, 'fixture.alice.token');
    }

    private function failure(callable $call, string $code, ?int $status = null, bool $retryable = false): void
    {
        try {
            $call();
            $this->fail('Expected '.$code);
        } catch (ServiceQuotaException $exception) {
            $this->assertSame($code, $exception->errorCode());
            $this->assertSame($status, $exception->httpStatus());
            $this->assertSame($retryable, $exception->isRetryable());
            $this->assertFalse($exception->outcomeUnknown());
            $this->assertStringNotContainsString('fixture.alice.token', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
    }

    public function test_check_sends_explicit_app_organization_and_bearer_only_to_the_configured_sso_host(): void
    {
        $data = $this->summary();
        $this->http->fake(fn ($request) => $this->http->response(['status' => 'ok', 'data' => $data]));
        $scope = (new ServiceQuotaScope('ai-chat', $this->client))->app(2)->for($data['organization_id'])->withToken('fixture.alice.token');
        $quota = $scope->check('chat');
        $this->assertTrue($quota->isReady());
        $this->assertFalse($quota->isUnlimited());
        $this->assertSame(122, $quota->available());
        $this->assertSame(40, $quota->used());
        $this->assertSame(3, $quota->reserved());
        $this->assertSame(170, $quota->limit());
        $this->assertSame(['subscription', 'subscription', 'purchase'], array_map(fn ($grant) => $grant->sourceType(), $quota->grants()));
        $this->assertSame($data, $quota->jsonSerialize());
        $this->http->assertSent(function ($request) use ($data) {
            $this->assertSame('https://sso.example.test/base/api/services/ai-chat/quota/v1/check/chat', strtok($request->url(), '?'));
            $this->assertSame('GET', $request->method());
            $this->assertSame(['organization_id' => $data['organization_id'], 'app_id' => 2], $request->data());
            $this->assertSame(['Bearer fixture.alice.token'], $request->header('Authorization'));

            return true;
        });
        $this->http->assertSentCount(1);
    }

    public function test_zero_and_unlimited_are_distinct_and_unknown_usage_stays_null(): void
    {
        foreach (['zero', 'unlimited', 'unavailable', 'inactive', 'unknown'] as $state) {
            $data = $this->summary();
            if ($state === 'zero') {
                $data = array_replace($data, ['limit' => 0, 'used' => 0, 'reserved' => 0, 'available' => 0, 'availability' => 'depleted']);
            } elseif ($state === 'unlimited') {
                $data = array_replace($data, ['is_unlimited' => true, 'limit' => null, 'available' => null]);
            } else {
                $data = array_replace($data, ['usage_status' => $state, 'availability' => $state, 'used' => null, 'reserved' => null, 'available' => null]);
            }
            $http = new Factory;
            $http->fake(fn () => $http->response(['status' => 'ok', 'data' => $data]));
            $quota = (new ServiceQuotaClient($http, 'https://sso.example.test'))->check($this->context, 'chat');
            $this->assertSame($state === 'unlimited', $quota->isUnlimited());
            $this->assertSame(in_array($state, ['zero', 'unlimited']), $quota->isReady());
            $this->assertSame($data['used'], $quota->used());
            $this->assertSame($data['available'], $quota->available());
        }
    }

    public function test_snapshot_capacity_and_usage_are_not_reset_or_converted_by_the_client(): void
    {
        $data = $this->summary();
        $data['metric'] = ['code' => 'storage', 'name' => 'Storage', 'measurement_type' => 'snapshot', 'unit' => 'byte'];
        $data = array_replace($data, ['limit' => 1000000000, 'used' => 1500000000, 'reserved' => 0, 'available' => 0, 'availability' => 'over_capacity', 'resets_at' => null, 'grants' => [], 'usage_by_app' => []]);
        $this->http->fake(fn () => $this->http->response(['status' => 'ok', 'data' => $data]));
        $quota = $this->client->check($this->context, 'storage');
        $this->assertTrue($quota->isReady());
        $this->assertSame(1500000000, $quota->used());
        $this->assertSame('byte', $quota->metric()['unit']);
        $this->assertNull($quota->jsonSerialize()['resets_at']);
    }

    public function test_grant_and_reservation_reads_keep_opaque_references_and_states(): void
    {
        $grant = $this->summary()['grants'][2];
        $reservation = $this->reservation();
        $reservation['state'] = 'uncertain';
        $this->http->fake(fn ($r) => $this->http->response(['status' => 'ok', 'data' => str_contains($r->url(), '/grants/') ? $grant : $reservation]));
        $source = $this->client->grant($this->context, $grant['grant_reference']);
        $this->assertSame('purchase', $source->sourceType());
        $this->assertSame($grant, $source->jsonSerialize());
        $hold = $this->client->reservation($this->context, $reservation['reference']);
        $this->assertSame('uncertain', $hold->state());
        $this->assertSame(1, $hold->amount());
        $this->assertSame($reservation, $hold->jsonSerialize());
    }

    public function test_invalid_selectors_cannot_turn_into_arbitrary_urls_or_network_calls(): void
    {
        foreach (['../chat', 'https://other.example.test', '', "chat\n"] as $metric) {
            try {
                $this->client->check($this->context, $metric);
                $this->fail('Invalid selector was accepted.');
            } catch (ServiceQuotaContextException $exception) {
                $this->assertSame('metric_code', $exception->field());
            }
        }
        foreach (['../file', 'a/b', 'https://other.example.test'] as $reference) {
            try {
                $this->client->reservation($this->context, $reference);
                $this->fail('Invalid reference was accepted.');
            } catch (ServiceQuotaContextException $exception) {
                $this->assertSame('reference', $exception->field());
            }
        }
        $this->http->assertNothingSent();
    }

    public function test_invalid_context_is_rejected_before_resolving_the_client(): void
    {
        $scope = new ServiceQuotaScope('ai-chat', $this->client);
        $this->expectException(ServiceQuotaContextException::class);
        $scope->check('chat');
    }

    public function test_http_errors_preserve_classification_without_body_credentials_or_local_fallback(): void
    {
        foreach ([[401, 'invalid_token'], [403, 'forbidden'], [404, 'metric_not_found'], [429, 'rate_limited'], [503, 'unavailable']] as [$status, $code]) {
            $http = new Factory;
            $http->fake(fn () => $http->response(['status' => 'error', 'code' => $code, 'message' => 'fixture.alice.token'], $status));
            $client = new ServiceQuotaClient($http, 'https://sso.example.test');
            $this->failure(fn () => $client->check($this->context, 'chat'), $code, $status, $status >= 500 || $status === 429);
            $http->assertSentCount(1);
        }
    }

    public function test_connection_failure_is_not_unlimited_and_does_not_retain_credential_bearing_exception(): void
    {
        $this->http->fake(fn () => throw new ConnectionException('fixture.alice.token'));
        $this->failure(fn () => $this->client->check($this->context, 'chat'), 'service_unavailable', null, true);
    }

    public function test_malformed_or_incomplete_success_responses_are_not_zero_or_unlimited(): void
    {
        foreach (['not json', ['status' => 'ok'], ['status' => 'ok', 'data' => []], ['status' => 'error', 'data' => $this->summary()]] as $body) {
            $http = new Factory;
            $http->fake(fn () => $http->response($body, 200));
            $this->failure(fn () => (new ServiceQuotaClient($http, 'https://sso.example.test'))->check($this->context, 'chat'), 'invalid_response');
        }
    }

    public function test_cross_organization_service_metric_or_reference_responses_are_rejected(): void
    {
        foreach (['organization_id' => '22222222-2222-4222-8222-222222222222', 'service_code' => 'other-service', 'metric' => ['code' => 'other']] as $key => $value) {
            $data = $this->summary();
            $data[$key] = $value;
            $http = new Factory;
            $http->fake(fn () => $http->response(['status' => 'ok', 'data' => $data]));
            $this->failure(fn () => (new ServiceQuotaClient($http, 'https://sso.example.test'))->check($this->context, 'chat'), 'invalid_response');
        }
        $grant = $this->summary()['grants'][0];
        $this->http->fake(fn () => $this->http->response(['status' => 'ok', 'data' => $grant]));
        $this->failure(fn () => $this->client->grant($this->context, 'different-reference'), 'invalid_response');
    }

    public function test_invalid_numeric_or_unlimited_success_data_is_rejected(): void
    {
        foreach ([['used', '40'], ['available', -1], ['limit', 9007199254740992], ['is_unlimited', 1], ['is_unlimited', true], ['used', null]] as [$key, $value]) {
            $data = $this->summary();
            $data[$key] = $value;
            $http = new Factory;
            $http->fake(fn () => $http->response(['status' => 'ok', 'data' => $data]));
            $this->failure(fn () => (new ServiceQuotaClient($http, 'https://sso.example.test'))->check($this->context, 'chat'), 'invalid_response');
        }
    }

    public function test_client_rejects_unsafe_host_configuration_and_invalid_timeouts(): void
    {
        foreach (['http://sso.example.test', 'ftp://sso.example.test', 'https://user:pass@sso.example.test', 'https://sso.example.test?token=fixture.alice.token', 'https://sso.example.test#fragment', "https://sso.example.test\r\n"] as $url) {
            $this->failure(fn () => new ServiceQuotaClient($this->http, $url), 'invalid_configuration');
        }
        foreach ([[0, 1], [2, 3], [INF, 1], [1, 0]] as [$timeout, $connect]) {
            $this->failure(fn () => new ServiceQuotaClient($this->http, 'https://sso.example.test', $timeout, $connect), 'invalid_configuration');
        }
    }

    public function test_the_same_client_never_caches_or_reuses_another_users_credentials(): void
    {
        $this->http->fake(function ($request) {
            $data = $this->summary();
            $data['organization_id'] = $request['organization_id'];

            return $this->http->response(['status' => 'ok', 'data' => $data]);
        });
        $other = new ServiceQuotaContext('ai-chat', '22222222-2222-4222-8222-222222222222', 7, 'fixture.bob.token');
        $this->client->check($this->context, 'chat');
        $this->client->check($other, 'chat');
        $this->client->check($this->context, 'chat');
        $requests = $this->http->recorded()->map(fn ($pair) => $pair[0])->all();
        $this->assertSame([2, 7, 2], array_map(fn ($r) => $r['app_id'], $requests));
        $this->assertSame(['Bearer fixture.alice.token', 'Bearer fixture.bob.token', 'Bearer fixture.alice.token'], array_map(fn ($r) => $r->header('Authorization')[0], $requests));
        $this->http->assertSentCount(3);
    }
}
