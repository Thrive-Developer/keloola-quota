<?php

namespace Keloola\Quota\Tests;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Keloola\Quota\Tests\Support\ServiceQuotaHttpFixture;
use PHPUnit\Framework\TestCase;

class ServiceQuotaPresentationTest extends TestCase
{
    private Factory $http;

    private ServiceQuotaHttpFixture $fixture;

    private array $data;

    protected function setUp(): void
    {
        parent::setUp();
        $this->http = new Factory;
        $this->http->preventStrayRequests();
        $this->fixture = new ServiceQuotaHttpFixture($this->http);
        $this->data = ['organization_id' => '11111111-1111-4111-8111-111111111111', 'service_code' => 'keloola-file',
            'metric' => ['code' => 'storage_space', 'name' => 'Storage', 'measurement_type' => 'snapshot', 'unit' => 'byte'],
            'service' => ['code' => 'keloola-file', 'name' => 'Keloola File', 'warning_threshold_percent' => 80, 'danger_threshold_percent' => 100],
            'usage_status' => 'ready', 'availability' => 'ready', 'is_unlimited' => false, 'limit' => 1000000000,
            'used' => 850000000, 'reserved' => 0, 'available' => 150000000, 'grants' => [], 'usage_by_app' => [],
            'as_of' => '2026-12-10T00:00:00Z', 'resets_at' => null];
        $this->http->fake(fn () => $this->http->response(['status' => 'ok', 'data' => $this->data]));
    }

    protected function tearDown(): void
    {
        $this->fixture->close();
        parent::tearDown();
    }

    private function response(?string $path = null)
    {
        return $this->fixture->dispatch(Request::create($path ?? '/api/quota/services/keloola-file/status/storage_space', 'GET', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer fixture.alice.token']));
    }

    private function presentation(): array
    {
        $response = $this->response();
        $this->assertSame(200, $response->getStatusCode());

        return $response->getData(true)['data']['presentation'];
    }

    public function test_status_adds_figma_hints_without_altering_raw_quota_or_existing_check_response(): void
    {
        $response = $this->response();
        $this->assertSame(200, $response->getStatusCode());
        $body = $response->getData(true)['data'];
        $this->assertSame($this->data, $body['quota']);
        $this->assertSame('warning', $body['presentation']['health']);
        $this->assertEquals(85, $body['presentation']['used_percent']);
        $this->assertSame(['used' => '850 MB', 'limit' => '1 GB', 'available' => '150 MB'], $body['presentation']['display']);
        $this->assertTrue($body['presentation']['can_use']);
        $this->assertTrue($body['presentation']['should_show_dialog']);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame($this->data, $this->response('/api/quota/services/keloola-file/check/storage_space')->getData(true)['data']);
        $this->http->assertSentCount(2);
        $this->http->assertSent(fn ($r) => $r->method() === 'GET' && $r['app_id'] === 2 && $r['organization_id'] === $this->data['organization_id']);
    }

    public function test_sso_threshold_changes_are_live_and_danger_does_not_block_positive_capacity(): void
    {
        $this->data['service']['warning_threshold_percent'] = 60;
        $this->data['service']['danger_threshold_percent'] = 80;
        $presentation = $this->presentation();
        $this->assertSame('danger', $presentation['health']);
        $this->assertSame(60, $presentation['warning_threshold_percent']);
        $this->assertSame(80, $presentation['danger_threshold_percent']);
        $this->assertTrue($presentation['can_use']);
        $this->data['service']['danger_threshold_percent'] = 90;
        $this->assertSame('warning', $this->presentation()['health']);
    }

    public function test_thresholds_compare_unrounded_integer_usage_at_boundaries(): void
    {
        $this->data['service']['warning_threshold_percent'] = 29;
        $this->data['service']['danger_threshold_percent'] = 58;
        $this->data['limit'] = 10000;
        $this->data['used'] = 2899;
        $this->assertSame('healthy', $this->presentation()['health']);
        $this->data['used'] = 2900;
        $this->assertSame('warning', $this->presentation()['health']);
        $this->data['used'] = 5800;
        $this->assertSame('danger', $this->presentation()['health']);
    }

    public function test_exhausted_reserved_zero_and_over_limit_capacity_do_not_allow_use(): void
    {
        $this->data['used'] = 1200000000;
        $this->data['available'] = 0;
        $this->data['availability'] = 'over_capacity';
        $presentation = $this->presentation();
        $this->assertSame('danger', $presentation['health']);
        $this->assertFalse($presentation['can_use']);
        $this->assertEquals(120, $presentation['used_percent']);
        $this->assertEquals(100, $presentation['progress_percent']);
        $this->data['limit'] = $this->data['used'] = 0;
        $this->data['availability'] = 'depleted';
        $presentation = $this->presentation();
        $this->assertNull($presentation['used_percent']);
        $this->assertSame('danger', $presentation['health']);
        $this->assertFalse($presentation['can_use']);
        $this->data['limit'] = 1000000000;
        $this->data['used'] = 850000000;
        $this->data['reserved'] = 150000000;
        $this->assertFalse($this->presentation()['can_use']);
    }

    public function test_unlimited_and_unknown_usage_have_no_fabricated_percentage(): void
    {
        $this->data['is_unlimited'] = true;
        $this->data['limit'] = $this->data['available'] = null;
        $presentation = $this->presentation();
        $this->assertSame('healthy', $presentation['health']);
        $this->assertNull($presentation['used_percent']);
        $this->assertNull($presentation['display']['limit']);
        $this->assertTrue($presentation['can_use']);
        $this->assertFalse($presentation['should_show_dialog']);
        $this->data['usage_status'] = 'unavailable';
        $this->data['availability'] = 'unavailable';
        $this->data['used'] = $this->data['reserved'] = null;
        $presentation = $this->presentation();
        $this->assertSame('unknown', $presentation['health']);
        $this->assertNull($presentation['display']['used']);
        $this->assertFalse($presentation['can_use']);
        $this->assertFalse($presentation['should_show_dialog']);
    }

    public function test_missing_invalid_and_foreign_thresholds_do_not_invent_admin_settings(): void
    {
        foreach ([[], ['code' => 'keloola-file', 'warning_threshold_percent' => 90, 'danger_threshold_percent' => 70],
            ['code' => 'other', 'warning_threshold_percent' => 80, 'danger_threshold_percent' => 100]] as $service) {
            $this->data['service'] = $service;
            $presentation = $this->presentation();
            $this->assertSame('unknown', $presentation['health']);
            $this->assertNull($presentation['warning_threshold_percent']);
            $this->assertNull($presentation['danger_threshold_percent']);
            $this->assertFalse($presentation['should_show_dialog']);
            $this->assertTrue($presentation['can_use'], 'Display thresholds do not change authoritative positive capacity.');
        }
    }

    public function test_counter_services_use_the_same_endpoint_and_keep_their_unit(): void
    {
        $this->data['service_code'] = $this->data['service']['code'] = 'ai-chat';
        $this->data['metric'] = ['code' => 'chat', 'name' => 'Chat', 'measurement_type' => 'counter', 'unit' => 'chat'];
        $this->data['limit'] = 100;
        $this->data['used'] = 85;
        $this->data['available'] = 15;
        $response = $this->response('/api/quota/services/ai-chat/status/chat')->getData(true)['data'];
        $this->assertSame('warning', $response['presentation']['health']);
        $this->assertSame(['used' => '85 chat', 'limit' => '100 chat', 'available' => '15 chat'], $response['presentation']['display']);
        $this->assertSame('counter', $response['quota']['metric']['measurement_type']);
    }

    public function test_authenticated_host_get_fields_do_not_look_like_client_scope_parameters(): void
    {
        $request = Request::create('/api/quota/services/keloola-file/status/storage_space', 'GET', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer fixture.alice.token']);
        $request->merge(['token' => 'fixture.alice.token', 'company_id' => 7, 'sso_user' => ['id' => 'synthetic']]);
        $this->assertSame('', (string) $request->server->get('QUERY_STRING', ''));
        $response = $this->fixture->dispatch($request);
        $this->assertSame(200, $response->getStatusCode());
        $this->http->assertSent(fn ($request) => $request['app_id'] === 2 && ! isset($request['company_id']) && ! isset($request['token']));
    }

    public function test_status_inherits_context_protection_and_rejects_client_scope_before_sso(): void
    {
        $this->assertSame(400, $this->response('/api/quota/services/keloola-file/status/storage_space?app_id=7')->getStatusCode());
        $request = Request::create('/api/quota/services/keloola-file/status/storage_space');
        $this->assertSame(401, $this->fixture->dispatch($request)->getStatusCode());
        $this->http->assertNothingSent();
    }
}
