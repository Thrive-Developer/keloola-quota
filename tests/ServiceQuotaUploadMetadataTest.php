<?php

namespace Keloola\Quota\Tests;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Keloola\Quota\Exceptions\ServiceQuotaOperationException;
use Keloola\Quota\Models\ServiceQuotaOperation;
use Keloola\Quota\Services\ServiceQuotaUsage;
use Keloola\Quota\Support\ServiceQuotaContext;
use Keloola\Quota\Support\ServiceQuotaUploadMetadata;
use Keloola\Quota\Tests\Support\ServiceQuotaOperationFixture;
use PHPUnit\Framework\TestCase;

class ServiceQuotaUploadMetadataTest extends TestCase
{
    private ServiceQuotaOperationFixture $fixture;

    private ServiceQuotaUsage $usage;

    protected function setUp(): void
    {
        $http = new Factory;
        $http->preventStrayRequests();
        $this->fixture = new ServiceQuotaOperationFixture($http);
        config(['keloola-quota.services.storage' => [
            'enabled' => true, 'service_code' => 'keloola-file', 'metric_code' => 'storage_space',
        ]]);
        $this->usage = new ServiceQuotaUsage(fn ($request, $service, $scope) => [
            'context' => new ServiceQuotaContext($service, $scope['organization_id'], $scope['app_id'], 'fixture.private.token'),
            'actor_reference' => 'user:one',
        ]);
        $http->fake(function ($request) use ($http) {
            $reference = rawurldecode(basename(parse_url($request->url(), PHP_URL_PATH)));
            $operation = ServiceQuotaOperation::findOrFail(substr($reference, strlen('quota-operation:')));

            return $http->response(['status' => 'ok', 'data' => [
                'reference' => $reference, 'organization_id' => $operation->organization_id,
                'service_code' => $operation->service_code, 'metric_code' => $operation->metric_code,
                'amount' => $operation->amount, 'request_reference' => $request['request_reference'],
                'state' => 'held', 'reserved_at' => now()->toIso8601ZuluString(),
                'lease_expires_at' => now()->addMinutes(10)->toIso8601ZuluString(),
                'committed_at' => null, 'released_at' => null, 'completion_reference' => null, 'allocations' => [],
            ]], 201);
        });
    }

    protected function tearDown(): void
    {
        $this->fixture->close();
    }

    public function test_metadata_matches_the_actual_reservation_and_repeated_reads_do_not_reserve_again(): void
    {
        $operation = $this->begin();
        $expected = [
            'keloola-service-code' => 'keloola-file',
            'keloola-organization-id' => '11111111-1111-4111-8111-111111111111',
            'keloola-app-id' => '2',
            'keloola-metric-code' => 'storage_space',
            'keloola-quota-reference' => 'quota-operation:'.$operation->id,
        ];
        $this->assertSame($expected, $this->usage->uploadMetadata($operation));
        $this->assertSame($expected, app(ServiceQuotaUploadMetadata::class)->fromOperation($operation->fresh()));
        $this->fixture->http->assertSent(fn ($request) => str_ends_with($request->url(), '/reservations/'.rawurlencode($expected['keloola-quota-reference'])));
        $this->fixture->http->assertSentCount(1);
        $this->assertSame(1, ServiceQuotaOperation::count());
        $this->assertSame(0, $this->fixture->database->table('service_quota_outbox')->count());
        $this->assertStringNotContainsString('fixture.private.token', json_encode($expected));
        $this->assertStringNotContainsString($operation->execution_token, json_encode($expected));
    }

    public function test_metadata_reads_persisted_identity_and_keeps_organizations_and_apps_separate(): void
    {
        $first = $this->begin();
        $second = $this->begin('22222222-2222-4222-8222-222222222222', 9);
        $first->organization_id = $second->organization_id;
        $first->app_id = $second->app_id;
        $first->service_code = 'caller-edited';
        $first->metric_code = 'caller-edited';
        $first->result = ['token' => 'private-result'];
        $metadata = $this->usage->uploadMetadata($first);
        $otherMetadata = $this->usage->uploadMetadata($second);
        $this->assertSame('11111111-1111-4111-8111-111111111111', $metadata['keloola-organization-id']);
        $this->assertSame('2', $metadata['keloola-app-id']);
        $this->assertSame('keloola-file', $metadata['keloola-service-code']);
        $this->assertSame('storage_space', $metadata['keloola-metric-code']);
        $this->assertSame('22222222-2222-4222-8222-222222222222', $otherMetadata['keloola-organization-id']);
        $this->assertSame('9', $otherMetadata['keloola-app-id']);
        $this->assertNotSame($metadata['keloola-quota-reference'], $otherMetadata['keloola-quota-reference']);
        $this->assertCount(5, $metadata);
        $this->assertStringNotContainsString('private-result', json_encode($metadata));
    }

    public function test_disabled_service_returns_empty_metadata_without_database_or_http_work(): void
    {
        config(['keloola-quota.services.storage.enabled' => false]);
        $connection = $this->fixture->database->getConnection();
        $connection->enableQueryLog();
        $connection->flushQueryLog();
        $operation = $this->begin();
        $this->assertNull($operation);
        $this->assertSame([], $this->usage->uploadMetadata($operation));
        $this->assertSame([], $connection->getQueryLog());
        $this->fixture->http->assertNothingSent();
    }

    public function test_service_and_metric_are_selected_from_the_operation_without_hardcoded_file_codes(): void
    {
        config([
            'keloola-quota.services.storage.service_code' => 'organization-storage',
            'keloola-quota.services.storage.metric_code' => 'file_bytes',
        ]);
        $operation = $this->begin();
        $metadata = $this->usage->uploadMetadata($operation);
        $this->assertSame('organization-storage', $metadata['keloola-service-code']);
        $this->assertSame('file_bytes', $metadata['keloola-metric-code']);
        $this->assertSame('quota-operation:'.$operation->id, $metadata['keloola-quota-reference']);
    }

    public function test_unsaved_fabricated_and_deleted_operations_cannot_produce_quota_metadata(): void
    {
        $unsaved = new ServiceQuotaOperation(['id' => (string) Str::uuid(), 'state' => 'running']);
        $this->assertRejected($unsaved, 'invalid_context');
        $unsaved->exists = true;
        $this->assertRejected($unsaved, 'invalid_context');
        $operation = $this->begin();
        ServiceQuotaOperation::whereKey($operation->id)->delete();
        $this->assertRejected($operation, 'invalid_context');
    }

    public function test_stale_operation_models_do_not_allow_upload_after_state_changes(): void
    {
        $operation = $this->begin();
        foreach (['created', 'reserving', 'rejected', 'completed', 'failed', 'uncertain'] as $state) {
            ServiceQuotaOperation::whereKey($operation->id)->update(['state' => $state]);
            $this->assertRejected($operation, 'request_pending');
        }
        $this->fixture->http->assertSentCount(1);
    }

    public function test_expired_missing_or_replaced_execution_claims_are_rejected(): void
    {
        $operation = $this->begin();
        $this->fixture->database->table('service_quota_operations')->where('id', $operation->id)->update(['claim_until' => now()]);
        $this->assertRejected($operation, 'request_pending');
        ServiceQuotaOperation::whereKey($operation->id)->update(['claim_until' => now()->addMinute(), 'execution_token' => (string) Str::uuid()]);
        $this->assertRejected($operation, 'request_pending');
        $operation->refresh();
        ServiceQuotaOperation::whereKey($operation->id)->update(['execution_started_at' => null]);
        $this->assertRejected($operation, 'request_pending');
    }

    public function test_invalid_persisted_context_is_not_emitted_as_object_metadata(): void
    {
        $operation = $this->begin();
        ServiceQuotaOperation::whereKey($operation->id)->update(['organization_id' => 'local-org-slug']);
        $this->assertRejected($operation, 'invalid_context');
        ServiceQuotaOperation::whereKey($operation->id)->update([
            'organization_id' => '11111111-1111-4111-8111-111111111111', 'metric_code' => "storage\r\ninvalid",
        ]);
        $this->assertRejected($operation, 'invalid_context');
    }

    private function begin(string $organization = '11111111-1111-4111-8111-111111111111', int $appId = 2): ?ServiceQuotaOperation
    {
        return $this->usage->begin(Request::create('/upload'), 'storage', [
            'organization_id' => $organization, 'app_id' => $appId,
        ], ['object_key' => 'invoices/synthetic.pdf'], 2048);
    }

    private function assertRejected(ServiceQuotaOperation $operation, string $reason): void
    {
        try {
            $this->usage->uploadMetadata($operation);
            $this->fail('Inactive or invalid operations must not produce upload metadata.');
        } catch (ServiceQuotaOperationException $exception) {
            $this->assertSame($reason, $exception->reason);
        }
    }
}
