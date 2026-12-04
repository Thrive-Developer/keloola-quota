<?php

namespace Keloola\Quota\Tests;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Keloola\Quota\Exceptions\ServiceQuotaOperationException;
use Keloola\Quota\Models\ServiceQuotaOperation;
use Keloola\Quota\Services\ServiceQuotaUsage;
use Keloola\Quota\Support\ServiceQuotaContext;
use Keloola\Quota\Tests\Support\ServiceQuotaOperationFixture;
use PHPUnit\Framework\TestCase;

class ServiceQuotaUsageTest extends TestCase
{
    private ServiceQuotaOperationFixture $fixture;

    private ServiceQuotaUsage $usage;

    protected function setUp(): void
    {
        $http = new Factory;
        $http->preventStrayRequests();
        $this->fixture = new ServiceQuotaOperationFixture($http);
        config(['keloola-quota.services' => [
            'chat' => ['enabled' => true, 'service_code' => 'ai-chat', 'metric_code' => 'chat', 'amount' => 1],
            'documents' => ['enabled' => true, 'service_code' => 'document-analysis', 'metric_code' => 'pages', 'amount' => 3],
            'off' => ['enabled' => false],
        ]]);
        $this->usage = new ServiceQuotaUsage(fn ($request, $service, $scope) => [
            'context' => new ServiceQuotaContext($service, '11111111-1111-4111-8111-111111111111', 2, 'fixture.token'),
            'actor_reference' => 'user:one',
        ]);
        $http->fake(function ($request) use ($http) {
            $reference = $request['reservation_reference'] ?? rawurldecode(basename(parse_url($request->url(), PHP_URL_PATH)));
            $operation = ServiceQuotaOperation::where('id', substr($reference, strlen('quota-operation:')))->firstOrFail();
            if (! isset($request['outcome'])) {
                $this->assertSame('reserving', $operation->state, 'Persist the operation before the first reserve request.');
                $this->assertNull($operation->execution_started_at);
            }

            return $http->response(['status' => 'ok', 'data' => [
                'reference' => $reference, 'organization_id' => $operation->organization_id, 'service_code' => $operation->service_code,
                'metric_code' => $operation->metric_code, 'amount' => $operation->amount,
                'request_reference' => $request['request_reference'] ?? 'request:synthetic',
                'state' => $request['outcome'] ?? 'held', 'reserved_at' => now()->toIso8601ZuluString(),
                'lease_expires_at' => now()->addMinutes(10)->toIso8601ZuluString(), 'committed_at' => null, 'released_at' => null,
                'completion_reference' => $request['completion_reference'] ?? null, 'allocations' => [],
            ]], 201);
        });
    }

    protected function tearDown(): void
    {
        $this->fixture->close();
    }

    public function test_disabled_profile_does_not_resolve_host_context_touch_the_database_or_reserve(): void
    {
        $usage = new ServiceQuotaUsage(fn () => $this->fail('Disabled service must not resolve context.'));
        $connection = $this->fixture->database->getConnection();
        $connection->enableQueryLog();
        $connection->flushQueryLog();
        $this->assertFalse($usage->enabled('off'));
        $this->assertNull($usage->begin(Request::create('/'), 'off', [], []));
        $this->assertSame([], $connection->getQueryLog());
        $this->fixture->http->assertNothingSent();
    }

    public function test_profiles_select_service_metric_enabled_state_and_amount_dynamically(): void
    {
        $operation = $this->usage->begin(Request::create('/'), 'documents', [], ['document' => 'synthetic']);
        $this->assertSame('document-analysis', $operation->service_code);
        $this->assertSame('pages', $operation->metric_code);
        $this->assertSame(3, $operation->amount);
        $this->usage->complete($operation, ['resource' => 'saved-document']);
        $this->fixture->http->assertSent(fn ($request) => ($request['outcome'] ?? null) === 'committed' && $request['actual_amount'] === 3);
        config(['keloola-quota.services.documents.enabled' => false]);
        $this->assertNull($this->usage->begin(Request::create('/'), 'documents', [], []));
        $this->fixture->http->assertSentCount(2);
    }

    public function test_each_http_request_gets_a_new_identity_ignoring_all_caller_identity_fields(): void
    {
        $clientId = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
        $ids = [];
        for ($i = 0; $i < 2; $i++) {
            $request = Request::create('/', 'POST', ['request_id' => $clientId, 'client_message_id' => $clientId], [], [], ['HTTP_IDEMPOTENCY_KEY' => $clientId]);
            $operation = $this->usage->begin($request, 'chat', [], ['question' => 'Same question']);
            $this->assertTrue(Str::isUuid($operation->request_id));
            $this->assertNotSame($clientId, $operation->request_id);
            $ids[] = $operation->request_id;
        }
        $this->assertCount(2, array_unique($ids));
        $this->assertSame(2, ServiceQuotaOperation::count());
        $this->fixture->http->assertSentCount(2);
    }

    public function test_internal_reentry_reuses_the_persisted_operation_and_completed_result(): void
    {
        $request = Request::create('/');
        $operation = $this->usage->begin($request, 'chat', [], ['question' => 'One question']);
        $this->usage->complete($operation, ['answer' => 'Saved once']);
        $replay = $this->usage->begin($request, 'chat', [], ['question' => 'One question']);
        $this->assertSame($operation->id, $replay->id);
        $this->assertSame('completed', $replay->state);
        $this->assertSame('Saved once', $replay->result['answer']);
        $this->fixture->http->assertSentCount(2);
    }

    public function test_one_http_request_keeps_service_profiles_separate(): void
    {
        $request = Request::create('/');
        $chat = $this->usage->begin($request, 'chat', [], []);
        $documents = $this->usage->begin($request, 'documents', [], []);
        $this->assertNotSame($chat->request_id, $documents->request_id);
        $this->assertSame(2, ServiceQuotaOperation::count());
    }

    public function test_unconfigured_profile_fails_closed_instead_of_disabling_quota(): void
    {
        $this->expectException(ServiceQuotaOperationException::class);
        $this->usage->begin(Request::create('/'), 'unknown', [], []);
    }

    public function test_default_host_mapping_fails_closed_without_an_authorized_context_resolver(): void
    {
        $this->expectException(ServiceQuotaOperationException::class);
        app(ServiceQuotaUsage::class)->begin(Request::create('/'), 'chat', [], []);
    }
}
