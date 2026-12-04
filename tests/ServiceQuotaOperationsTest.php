<?php

namespace Keloola\Quota\Tests;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Keloola\Quota\Exceptions\ServiceQuotaOperationException;
use Keloola\Quota\Models\ServiceQuotaOperation;
use Keloola\Quota\Services\ServiceQuotaOperations;
use Keloola\Quota\Services\ServiceQuotaTokens;
use Keloola\Quota\Support\ServiceQuotaContext;
use Keloola\Quota\Support\ServiceQuotaReport;
use Keloola\Quota\Tests\Support\ServiceQuotaOperationFixture;
use PHPUnit\Framework\TestCase;

class ServiceQuotaOperationsTest extends TestCase
{
    private ServiceQuotaOperationFixture $fixture;

    private ServiceQuotaOperations $operations;

    protected function setUp(): void
    {
        $http = new Factory;
        $http->preventStrayRequests();
        $this->fixture = new ServiceQuotaOperationFixture($http);
        $http->fake(function ($request) use ($http) {
            $reference = $request['reservation_reference'] ?? rawurldecode(basename(parse_url($request->url(), PHP_URL_PATH)));
            $operation = ServiceQuotaOperation::where('id', substr($reference, strlen('quota-operation:')))->first();

            return $http->response(['status' => 'ok', 'data' => [
                'reference' => $reference, 'organization_id' => $operation->organization_id, 'service_code' => $operation->service_code,
                'metric_code' => $operation->metric_code, 'amount' => $operation->amount, 'request_reference' => $request['request_reference'] ?? 'request:synthetic',
                'state' => $request['outcome'] ?? 'held', 'reserved_at' => now()->toIso8601ZuluString(),
                'lease_expires_at' => now()->addMinutes(10)->toIso8601ZuluString(), 'committed_at' => null, 'released_at' => null,
                'completion_reference' => $request['completion_reference'] ?? null, 'allocations' => [],
            ]], 201);
        });
        $this->operations = new ServiceQuotaOperations;
    }

    protected function tearDown(): void
    {
        $this->fixture->close();
    }

    private function context(string $service = 'ai-chat', int $app = 2): ServiceQuotaContext
    {
        return new ServiceQuotaContext($service, '11111111-1111-4111-8111-111111111111', $app, 'fixture.token');
    }

    private function begin(string $service = 'ai-chat', int $app = 2, array $input = ['prompt' => 'hello']): ServiceQuotaOperation
    {
        return $this->operations->begin($this->context($service, $app), 'user:one', 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'chat', 1, $input);
    }

    public function test_same_request_id_is_isolated_between_apps_and_services(): void
    {
        $a = $this->begin();
        $b = $this->begin(app: 7);
        $c = $this->begin(service: 'other-service');
        $this->assertCount(3, array_unique([$a->id, $b->id, $c->id]));
        $this->fixture->http->assertSentCount(3);
    }

    public function test_completed_payload_replay_ignores_object_key_order_but_does_not_repeat_persistence(): void
    {
        $turn = $this->begin(input: ['a' => 1, 'b' => 2]);
        $this->operations->complete($turn, ['resource' => ['id' => 'saved', 'size' => 1]]);
        $again = $this->begin(input: ['b' => 2, 'a' => 1]);
        $this->assertSame('completed', $again->state);
        $this->operations->complete($again, ['resource' => ['size' => 1, 'id' => 'saved']], fn () => $this->fail('Must not repeat persistence'));
        $this->assertSame('saved', $again->result['resource']['id']);
        $this->fixture->http->assertSentCount(2);
    }

    public function test_metric_or_amount_change_conflicts_before_a_second_reservation(): void
    {
        $this->begin();
        $this->expectException(ServiceQuotaOperationException::class);
        $this->expectExceptionMessage('different input');
        $this->operations->begin($this->context(), 'user:one', 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'chat', 2, ['prompt' => 'hello']);
    }

    public function test_completed_charge_decision_cannot_be_changed_by_replaying_result(): void
    {
        $turn = $this->begin();
        $this->operations->complete($turn, ['answer' => 'done']);
        $this->expectException(ServiceQuotaOperationException::class);
        $this->operations->complete($turn, ['answer' => 'done'], billable: false);
    }

    public function test_package_registers_one_scheduler_and_both_opt_in_migration_paths(): void
    {
        $schedule = new Schedule;
        $this->fixture->app->singleton(Schedule::class, fn () => $schedule);
        // Resolving after the provider boot exercises callAfterResolving.
        $events = $this->fixture->app->make(Schedule::class)->events();
        $this->assertCount(1, $events);
        $this->assertStringContainsString('keloola-quota:deliver-reports', $events[0]->command);
        $paths = $this->fixture->app->make('migrator')->paths();
        $this->assertContains(dirname(__DIR__).'/src/../database/service-quota-migrations', $paths);
        $this->assertContains(dirname(__DIR__).'/src/../database/service-quota-operation-migrations', $paths);
    }

    public function test_execution_cannot_begin_inside_an_uncommitted_host_transaction(): void
    {
        $connection = $this->fixture->database->getConnection();
        $connection->beginTransaction();
        try {
            $this->begin();
            $this->fail('Provider execution needs a durable claim before it starts.');
        } catch (ServiceQuotaOperationException $error) {
            $this->assertSame('quota_unavailable', $error->reason);
            $this->fixture->http->assertNothingSent();
            $this->assertSame(0, ServiceQuotaOperation::count());
        } finally {
            $connection->rollBack();
        }
    }

    public function test_cached_credentials_are_encrypted_and_cannot_cross_actor_or_app_scope(): void
    {
        $turn = $this->begin();
        $tokens = app(ServiceQuotaTokens::class);
        $report = new ServiceQuotaReport($turn->service_code, $turn->organization_id, 2, 'user:one', 'chat', 'uncertain', 'event:one', 'hold:one', null, null, 'proof:one');
        $this->assertSame('fixture.token', $tokens->resolve($report));
        $key = 'service-quota:auth:'.hash('sha256', json_encode(['user:one', $turn->organization_id, 2], JSON_THROW_ON_ERROR));
        $cached = Cache::get($key);
        $this->assertIsString($cached);
        $this->assertStringNotContainsString('fixture.token', $cached);
        $this->assertSame('fixture.token', \Illuminate\Support\Facades\Crypt::decryptString($cached));
        $other = new ServiceQuotaReport($turn->service_code, $turn->organization_id, 7, 'user:one', 'chat', 'uncertain', 'event:two', 'hold:two', null, null, 'proof:two');
        $this->assertNull($tokens->resolve($other));
        $other = new ServiceQuotaReport($turn->service_code, $turn->organization_id, 2, 'user:two', 'chat', 'uncertain', 'event:three', 'hold:three', null, null, 'proof:three');
        $this->assertNull($tokens->resolve($other));
    }
}
