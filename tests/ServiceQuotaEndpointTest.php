<?php

namespace Keloola\Quota\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Keloola\Quota\Services\ServiceQuotaClient;
use Keloola\Quota\Services\ServiceQuotaScope;
use Keloola\Quota\Tests\Support\ServiceQuotaHttpFixture;
use PHPUnit\Framework\TestCase;

class ServiceQuotaEndpointTest extends TestCase
{
    private Factory $http;

    private ServiceQuotaHttpFixture $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->http = new Factory;
        $this->http->preventStrayRequests();
        $this->fixture = new ServiceQuotaHttpFixture($this->http);
    }

    protected function tearDown(): void
    {
        $this->fixture->close();
        parent::tearDown();
    }

    private function summary(array $changes = []): array
    {
        return array_replace(json_decode(file_get_contents(__DIR__.'/Fixtures/quota-summary.json'), true, 512, JSON_THROW_ON_ERROR), $changes);
    }

    private function get(string $path, ?string $token = 'fixture.alice.token', array $cookies = [], string $body = '')
    {
        return $this->fixture->dispatch(Request::create($path, 'GET', [], $cookies, [], $token === null ? [] : ['HTTP_AUTHORIZATION' => 'Bearer '.$token], $body));
    }

    public function test_service_endpoint_returns_the_full_authoritative_report_without_touching_local_usage(): void
    {
        $data = $this->summary();
        $before = $this->fixture->database->table('quota_usages')->get()->toJson();
        $connection = $this->fixture->database->getConnection();
        $connection->enableQueryLog();
        $connection->flushQueryLog();
        $this->http->fake(fn () => $this->http->response(['status' => 'ok', 'data' => $data]));
        $response = $this->get('/api/quota/services/ai-chat/check/chat');
        $this->assertSame([], $connection->getQueryLog(), 'Service reads must not consult a second local quota balance.');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['status' => 'ok', 'data' => $data], $response->getData(true));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame($before, $this->fixture->database->table('quota_usages')->get()->toJson());
        $this->http->assertSent(fn ($r) => $r->method() === 'GET' && $r['app_id'] === 2
            && $r['organization_id'] === $data['organization_id'] && $r->header('Authorization') === ['Bearer fixture.alice.token']);
        $this->http->assertSentCount(1);
    }

    public function test_local_check_response_and_local_report_remain_compatible_and_do_not_call_sso(): void
    {
        $response = $this->get('/api/quota/check/invoices');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['status' => 'ok', 'data' => ['code' => 'invoices', 'name' => 'invoices', 'type' => 'counter', 'unit' => 'item',
            'used' => 3, 'limit' => 10, 'is_unlimited' => false, 'remaining' => 7, 'percent' => 30]], $response->getData(true));
        $storage = $this->get('/api/quota/check/storage_bytes')->getData(true)['data'];
        $this->assertSame(2048, $storage['used']);
        $this->assertSame(2048, $storage['remaining']);
        $this->assertSame('byte', $storage['unit']);
        $this->assertSame(404, $this->get('/api/quota/check/missing_metric')->getStatusCode());
        $report = $this->fixture->app->make('keloola.quota')->report();
        $this->assertSame(3, $report['invoices']['used']);
        $this->assertSame(2048, $report['storage_bytes']['used']);
        $this->http->assertNothingSent();
    }

    public function test_service_reads_never_inherit_a_previous_request_or_the_local_manager_context(): void
    {
        $this->http->fake(function ($request) {
            return $this->http->response(['status' => 'ok', 'data' => $this->summary(['organization_id' => $request['organization_id']])]);
        });
        $this->get('/api/quota/check/invoices');
        $alice = $this->get('/api/quota/services/ai-chat/check/chat')->getData(true)['data'];
        $bob = $this->get('/api/quota/services/ai-chat/check/chat', 'fixture.bob.token')->getData(true)['data'];
        $this->assertNotSame($alice['organization_id'], $bob['organization_id']);
        $this->assertSame(401, $this->get('/api/quota/services/ai-chat/check/chat', null)->getStatusCode());
        $this->http->assertSentCount(2);
        $requests = $this->http->recorded();
        $this->assertSame(2, $requests[0][0]['app_id']);
        $this->assertSame(7, $requests[1][0]['app_id']);
        $this->assertSame(['Bearer fixture.bob.token'], $requests[1][0]->header('Authorization'));
    }

    public function test_missing_bearer_cookie_tokens_and_query_or_body_scope_are_not_fallbacks(): void
    {
        $path = '/api/quota/services/ai-chat/check/chat';
        $this->assertSame(401, $this->get($path, null, ['token' => 'fixture.alice.token'])->getStatusCode());
        $this->assertSame(400, $this->get($path.'?app_id=7&organization_id=22222222-2222-4222-8222-222222222222')->getStatusCode());
        $this->assertSame(400, $this->get($path, 'fixture.alice.token', [], '{"app_id":7}')->getStatusCode());
        $this->fixture->close();
        $this->fixture = new ServiceQuotaHttpFixture($this->http, ['keloola-quota.service_routes.middleware' => []]);
        $missingMapping = $this->get($path.'?app_id=2&organization_id=11111111-1111-4111-8111-111111111111');
        $this->assertSame(422, $missingMapping->getStatusCode());
        $this->assertSame('invalid_quota_context', $missingMapping->getData(true)['code']);
        $this->http->assertNothingSent();
    }

    public function test_service_routes_are_opt_in_independent_of_local_provisioning_and_allow_a_custom_prefix(): void
    {
        $this->fixture->close();
        $this->fixture = new ServiceQuotaHttpFixture($this->http, ['keloola-quota.service_routes.enabled' => false]);
        $this->assertSame(404, $this->get('/api/quota/services/ai-chat/check/chat')->getStatusCode());
        $this->assertSame(200, $this->get('/api/quota/check/invoices')->getStatusCode());
        $this->fixture->close();
        $this->fixture = new ServiceQuotaHttpFixture($this->http, ['keloola-quota.provisioning.register_routes' => false, 'keloola-quota.service_routes.prefix' => 'internal/quota']);
        $this->http->fake(fn () => $this->http->response(['status' => 'ok', 'data' => $this->summary()]));
        $this->assertSame(200, $this->get('/internal/quota/services/ai-chat/check/chat')->getStatusCode());
        $this->assertSame(404, $this->get('/api/quota/check/invoices')->getStatusCode());
        $this->assertSame(404, $this->get('/api/quota/services/ai-chat/check/chat')->getStatusCode());
        $this->http->assertSentCount(1);
    }

    public function test_no_write_route_or_arbitrary_metric_url_can_be_requested(): void
    {
        $response = $this->fixture->dispatch(Request::create('/api/quota/services/ai-chat/check/chat', 'PUT'));
        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame(404, $this->get('/api/quota/services/ai-chat/check/%2e%2e%2fother')->getStatusCode());
        $this->http->assertNothingSent();
    }

    public function test_http_error_classification_is_sanitized_and_never_contains_a_fallback_balance(): void
    {
        $this->http->fakeSequence()->push(['code' => 'forbidden', 'message' => 'fixture.alice.token'], 403)
            ->push(['code' => 'rate_limited'], 429)->push('upstream html fixture.alice.token', 502)
            ->push('invalid JSON', 200)->push(['status' => 'ok', 'data' => $this->summary(['organization_id' => '22222222-2222-4222-8222-222222222222'])]);
        foreach ([[403, 'forbidden'], [429, 'rate_limited'], [502, 'request_failed'], [502, 'invalid_response'], [502, 'invalid_response']] as [$status, $code]) {
            $response = $this->get('/api/quota/services/ai-chat/check/chat');
            $this->assertSame($status, $response->getStatusCode());
            $this->assertSame($code, $response->getData(true)['code']);
            $this->assertArrayNotHasKey('data', $response->getData(true));
            $this->assertStringNotContainsString('fixture.alice.token', $response->getContent());
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        }
        $this->http->assertSentCount(5);
    }

    public function test_connection_and_configuration_failures_return_unavailable_without_a_local_quota_fallback(): void
    {
        $this->http->fake(fn () => throw new ConnectionException('fixture.alice.token'));
        $response = $this->get('/api/quota/services/ai-chat/check/chat');
        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame('service_unavailable', $response->getData(true)['code']);
        $this->fixture->app->forgetInstance(ServiceQuotaClient::class);
        config(['keloola-quota.sso.base_url' => 'http://arbitrary.example.test']);
        $invalid = $this->get('/api/quota/services/ai-chat/check/chat');
        $this->assertSame(503, $invalid->getStatusCode());
        $this->assertSame('invalid_configuration', $invalid->getData(true)['code']);
    }

    public function test_report_helper_keeps_unknown_zero_unlimited_and_snapshot_values_unchanged(): void
    {
        $this->http->fakeSequence()->push(['status' => 'ok', 'data' => $this->summary(['available' => 0, 'availability' => 'depleted'])])
            ->push(['status' => 'ok', 'data' => $this->summary(['is_unlimited' => true, 'limit' => null, 'available' => null])])
            ->push(['status' => 'ok', 'data' => $this->summary(['usage_status' => 'unavailable', 'availability' => 'unavailable', 'used' => null, 'reserved' => null, 'available' => null])])
            ->push(['status' => 'ok', 'data' => $this->summary(['metric' => ['code' => 'storage', 'name' => 'Storage', 'measurement_type' => 'snapshot', 'unit' => 'byte'],
                'limit' => 1000, 'used' => 2048, 'reserved' => 0, 'available' => 0, 'availability' => 'over_capacity', 'resets_at' => null])]);
        $scope = (new ServiceQuotaScope('ai-chat', $this->fixture->app->make(ServiceQuotaClient::class)))->app(2)
            ->for('11111111-1111-4111-8111-111111111111')->withToken('fixture.alice.token');
        $this->assertSame(0, $scope->report('chat')->available());
        $this->assertTrue($scope->report('chat')->isUnlimited());
        $unknown = $scope->report('chat');
        $this->assertFalse($unknown->isReady());
        $this->assertNull($unknown->used());
        $this->assertFalse($unknown->isUnlimited());
        $storage = $scope->report('storage');
        $this->assertSame(2048, $storage->used());
        $this->assertSame('byte', $storage->metric()['unit']);
        $this->assertNull($storage->jsonSerialize()['resets_at']);
        $this->http->assertSentCount(4);
    }
}
