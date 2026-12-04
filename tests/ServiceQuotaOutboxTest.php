<?php

namespace Keloola\Quota\Tests;

use Carbon\CarbonImmutable;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\QueryException;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Routing\Router;
use Keloola\Quota\Console\DeliverServiceQuotaReportsCommand;
use Keloola\Quota\Contracts\ServiceQuotaEvidenceVerifier;
use Keloola\Quota\Contracts\ServiceQuotaTokenResolver;
use Keloola\Quota\Exceptions\ServiceQuotaOutboxException;
use Keloola\Quota\Jobs\DeliverServiceQuotaReport;
use Keloola\Quota\QuotaServiceProvider;
use Keloola\Quota\Services\ServiceQuotaClient;
use Keloola\Quota\Services\ServiceQuotaOutbox;
use Keloola\Quota\Services\ServiceQuotaOutboxWorker;
use Keloola\Quota\Support\ServiceQuotaReport;
use Keloola\Quota\Tests\Support\ServiceQuotaOutboxFixture;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;

class ServiceQuotaOutboxTest extends TestCase
{
    private ServiceQuotaOutboxFixture $fixture;

    private Factory $http;

    private ServiceQuotaOutboxWorker $worker;

    private ServiceQuotaTokenResolver $tokens;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-12-31 16:59:00 UTC');
        $this->fixture = new ServiceQuotaOutboxFixture;
        $this->http = new Factory;
        $this->http->preventStrayRequests();
        $this->tokens = new class implements ServiceQuotaTokenResolver
        {
            public ?string $token = 'fixture.alice.token';

            public function resolve(ServiceQuotaReport $report): ?string
            {
                return $this->token;
            }
        };
        $this->worker = new ServiceQuotaOutboxWorker($this->fixture->outbox, new ServiceQuotaClient($this->http, 'https://sso.example.test'), $this->tokens);
    }

    protected function tearDown(): void
    {
        $this->fixture->close();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function report(array $changes = []): ServiceQuotaReport
    {
        return ServiceQuotaReport::fromArray(array_replace(['service_code' => 'ai-chat', 'organization_id' => '11111111-1111-4111-8111-111111111111',
            'app_id' => 2, 'actor_reference' => 'user:52', 'metric_code' => 'chat', 'operation' => 'committed', 'reference' => 'result:one',
            'reservation_reference' => 'upload:fixture-1', 'completion_reference' => 'reply:one', 'actual_amount' => 1, 'evidence_reference' => 'evidence:one'], $changes));
    }

    private function record(?ServiceQuotaReport $report = null, ?string $parent = null): string
    {
        $report = $report ?? $this->report();

        return $this->fixture->outbox->record($report, $this->fixture->persist($report), $parent);
    }

    private function reservation(array $changes = []): array
    {
        return array_replace(json_decode(file_get_contents(__DIR__.'/Fixtures/quota-reservation.json'), true),
            ['state' => 'committed', 'completion_reference' => 'reply:one', 'committed_at' => '2026-12-31T16:59:00Z'], $changes);
    }

    private function failure(callable $call, string $code): void
    {
        try {
            $call();
            $this->fail('Expected '.$code);
        } catch (ServiceQuotaOutboxException $exception) {
            $this->assertSame($code, $exception->errorCode());
        }
    }

    public function test_business_state_and_report_roll_back_together_when_persistence_fails(): void
    {
        $report = $this->report();
        try {
            $this->fixture->outbox->record($report, function ($connection) use ($report) {
                ($this->fixture->persist($report))($connection);
                throw new RuntimeException('Business write failed.');
            });
            $this->fail('Expected persistence failure');
        } catch (RuntimeException $exception) {
            $this->assertSame('Business write failed.', $exception->getMessage());
        }
        $this->assertSame(0, $this->fixture->connection->table('business_evidence')->count());
        $this->assertSame(0, $this->fixture->connection->table('service_quota_outbox')->count());
        $this->http->assertNothingSent();
    }

    public function test_unverified_or_foreign_evidence_cannot_create_a_report(): void
    {
        $report = $this->report();
        $this->failure(fn () => $this->fixture->outbox->record($report, function ($connection) use ($report) {
            ($this->fixture->persist($report))($connection);
            $connection->table('business_evidence')->update(['app_id' => 7]);
        }), 'evidence_unverified');
        $this->assertSame(0, $this->fixture->connection->table('business_evidence')->count());
        $this->assertSame(0, $this->fixture->connection->table('service_quota_outbox')->count());
    }

    public function test_outbox_insert_failure_rolls_back_a_business_result_that_was_already_written(): void
    {
        $this->fixture->connection->unprepared("CREATE TRIGGER reject_outbox BEFORE INSERT ON service_quota_outbox BEGIN SELECT RAISE(ABORT, 'fixture rejected report'); END");
        try {
            $this->record();
            $this->fail('Expected report insertion failure');
        } catch (QueryException) {
            $this->assertSame(0, $this->fixture->connection->table('business_evidence')->count());
            $this->assertSame(0, $this->fixture->connection->table('service_quota_outbox')->count());
        }
    }

    public function test_outer_transaction_rollback_removes_both_and_http_cannot_start_before_commit(): void
    {
        $connection = $this->fixture->connection;
        $connection->beginTransaction();
        $id = $this->record();
        $this->failure(fn () => $this->worker->deliver($id), 'delivery_inside_transaction');
        $connection->rollBack();
        $this->assertNull($this->fixture->outbox->inspect($id));
        $this->assertSame(0, $connection->table('business_evidence')->count());
        $this->http->assertNothingSent();
    }

    public function test_duplicate_record_does_not_repeat_business_persistence_or_copy_body_or_token(): void
    {
        $report = $this->report();
        $id = $this->record($report);
        $again = $this->fixture->outbox->record($report, fn () => throw new RuntimeException('Do not persist twice.'));
        $this->assertSame($id, $again);
        $this->assertSame(1, $this->fixture->connection->table('business_evidence')->count());
        $this->assertSame(1, $this->fixture->connection->table('service_quota_outbox')->count());
        $stored = json_encode($this->fixture->outbox->inspect($id));
        $this->assertStringNotContainsString('fixture.alice.token', $stored);
        $this->assertStringNotContainsString('Private final result', $stored);
        $this->failure(fn () => $this->record($this->report(['actual_amount' => 2])), 'idempotency_conflict');
        $this->http->assertNothingSent();
    }

    public function test_report_rejects_credentials_extra_fields_and_coerced_quantities(): void
    {
        foreach ([['bearer_token' => 'fixture.alice.token'], ['actual_amount' => '1'], ['actual_amount' => 1.5], ['actual_amount' => 0], ['reference' => 'https://elsewhere.test']] as $changes) {
            $this->failure(fn () => $this->report($changes), 'invalid_report');
        }
    }

    public function test_worker_uses_current_resolved_token_and_sends_the_original_evidence(): void
    {
        $id = $this->record();
        $this->tokens->token = 'fixture.refreshed.token';
        $this->http->fake(fn () => $this->http->response(['status' => 'ok', 'data' => $this->reservation()], 201));
        $this->assertSame('delivered', $this->worker->deliver($id));
        $this->assertSame('delivered', $this->fixture->outbox->inspect($id)['state']);
        $this->assertSame('skipped', $this->worker->deliver($id));
        $this->http->assertSent(fn ($request) => $request->method() === 'PUT' && $request['app_id'] === 2
            && $request['evidence_reference'] === 'evidence:one' && $request['actual_amount'] === 1
            && $request->header('Authorization') === ['Bearer fixture.refreshed.token']);
        $this->http->assertSentCount(1);
    }

    public function test_timeout_preserves_a_pending_report_and_replays_same_payload_after_backoff(): void
    {
        $id = $this->record();
        $before = $this->fixture->outbox->inspect($id)['report'];
        $calls = 0;
        $this->http->fake(function () use (&$calls) {
            if (++$calls === 1) {
                throw new ConnectionException('Sensitive fixture.alice.token request');
            }

            return $this->http->response(['status' => 'ok', 'data' => $this->reservation()], 200);
        });
        $this->assertSame('pending', $this->worker->deliver($id));
        $this->assertSame('service_unavailable', $this->fixture->outbox->inspect($id)['last_error']);
        $this->assertSame('skipped', $this->worker->deliver($id));
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(31));
        $this->assertSame('delivered', $this->worker->deliver($id));
        $this->assertSame($before, $this->fixture->outbox->inspect($id)['report']);
        $this->assertSame(2, $this->fixture->outbox->inspect($id)['attempts']);
        $this->assertSame(1, $this->fixture->connection->table('business_evidence')->count());
        $this->assertSame(2, $calls);
    }

    public function test_missing_worker_auth_blocks_until_reconnected_without_storing_a_token(): void
    {
        $id = $this->record();
        $this->tokens->token = null;
        $this->assertSame('blocked', $this->worker->deliver($id));
        $this->assertSame('authentication_required', $this->fixture->outbox->inspect($id)['last_error']);
        $this->http->assertNothingSent();
        $this->assertSame([], $this->fixture->outbox->dueIds());
        $this->tokens->token = 'fixture.refreshed.token';
        $this->assertTrue($this->fixture->outbox->resume($id));
        $this->http->fake(fn () => $this->http->response(['status' => 'ok', 'data' => $this->reservation()], 201));
        $this->assertSame('delivered', $this->worker->deliver($id));
        $this->assertFalse($this->fixture->outbox->resume($id));
    }

    public function test_transient_and_malformed_acknowledgements_keep_the_same_report_pending(): void
    {
        $id = $this->record();
        $this->http->fakeSequence()->push(['code' => 'service_unavailable'], 503)
            ->push('invalid JSON', 201)->push(['status' => 'ok', 'data' => $this->reservation()], 200);
        $this->assertSame('pending', $this->worker->deliver($id));
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(31));
        $this->assertSame('pending', $this->worker->deliver($id));
        $this->assertSame('invalid_response', $this->fixture->outbox->inspect($id)['last_error']);
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(61));
        $this->assertSame('delivered', $this->worker->deliver($id));
        $requests = $this->http->recorded();
        $this->assertSame($requests[0][0]->body(), $requests[1][0]->body());
        $this->assertSame($requests[0][0]->body(), $requests[2][0]->body());
        $this->assertSame(1, $this->fixture->connection->table('business_evidence')->count());
    }

    public function test_expired_or_forbidden_token_and_business_conflicts_do_not_auto_release_or_reserve(): void
    {
        $sequence = $this->http->fakeSequence();
        foreach ([[401, 'invalid_token'], [403, 'forbidden'], [409, 'capacity_changed']] as [$status, $code]) {
            $sequence->push(['code' => $code, 'message' => 'sensitive fixture.alice.token'], $status);
        }
        foreach ([[401, 'authentication_required'], [403, 'forbidden'], [409, 'capacity_changed']] as $i => [$status, $code]) {
            $id = $this->record($this->report(['reference' => 'result:'.$i, 'evidence_reference' => 'evidence:'.$i]));
            $this->assertSame('blocked', $this->worker->deliver($id));
            $this->assertSame($code, $this->fixture->outbox->inspect($id)['last_error']);
        }
        $this->http->assertSentCount(3);
        $this->http->assertNotSent(fn ($r) => str_contains($r->url(), '/reservations/') || $r['outcome'] !== 'committed');
    }

    public function test_evidence_is_rechecked_before_every_delivery_and_tampered_reports_are_blocked(): void
    {
        $id = $this->record();
        $this->fixture->connection->table('business_evidence')->update(['verified' => false]);
        $this->assertSame('blocked', $this->worker->deliver($id));
        $this->assertSame('evidence_unverified', $this->fixture->outbox->inspect($id)['last_error']);
        $this->fixture->connection->table('business_evidence')->update(['verified' => true]);
        $this->fixture->outbox->resume($id);
        $this->fixture->connection->table('service_quota_outbox')->where('id', $id)->update(['fingerprint' => str_repeat('0', 64)]);
        $this->assertSame('blocked', $this->worker->deliver($id));
        $this->assertSame('invalid_report', $this->fixture->connection->table('service_quota_outbox')->where('id', $id)->value('last_error'));
        $this->http->assertNothingSent();
    }

    public function test_claim_is_exclusive_and_an_expired_workers_ack_cannot_overwrite_a_new_claim(): void
    {
        $id = $this->record();
        $first = $this->fixture->outbox->claim($id);
        $this->assertNotNull($first);
        $this->assertNull($this->fixture->outbox->claim($id));
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(6));
        $second = $this->fixture->outbox->claim($id);
        $this->assertNotSame($first->claim_token, $second->claim_token);
        $this->fixture->outbox->delivered($first);
        $this->assertSame('processing', $this->fixture->outbox->inspect($id)['state']);
        $this->fixture->outbox->delivered($second);
        $this->assertSame('delivered', $this->fixture->outbox->inspect($id)['state']);
    }

    public function test_a_crashed_worker_claim_can_be_replayed_after_the_lease_without_resetting_the_report(): void
    {
        $id = $this->record();
        $claim = $this->fixture->outbox->claim($id);
        $this->assertNotNull($claim);
        $this->assertSame('skipped', $this->worker->deliver($id));
        CarbonImmutable::setTestNow('2027-02-01 00:00:00 UTC');
        $this->http->fake(fn () => $this->http->response(['status' => 'ok', 'data' => $this->reservation()], 200));
        $this->assertSame('delivered', $this->worker->deliver($id));
        $this->assertSame('upload:fixture-1', $this->fixture->outbox->inspect($id)['report']['reservation_reference']);
        $this->http->assertSent(fn ($r) => $r['completion_reference'] === 'reply:one' && $r['actual_amount'] === 1 && $r['evidence_reference'] === 'evidence:one');
    }

    public function test_file_deletion_waits_for_commit_and_never_creates_a_second_upload(): void
    {
        $parent = $this->record($this->report(['service_code' => 'keloola-file', 'metric_code' => 'storage']));
        $child = $this->record($this->report(['service_code' => 'keloola-file', 'metric_code' => 'storage', 'operation' => 'deleted',
            'reference' => 'reply:one', 'reservation_reference' => null, 'completion_reference' => null, 'actual_amount' => null, 'evidence_reference' => 'evidence:deleted']), $parent);
        $this->assertSame([$parent], $this->fixture->outbox->dueIds());
        $this->assertSame('skipped', $this->worker->deliver($child));
        $this->http->fakeSequence()->push(['status' => 'ok', 'data' => $this->reservation(['service_code' => 'keloola-file', 'metric_code' => 'storage'])], 201)
            ->push(['status' => 'ok', 'data' => ['organization_id' => '11111111-1111-4111-8111-111111111111', 'metric_code' => 'storage', 'resource_reference' => 'reply:one', 'size_bytes' => 1, 'state' => 'deleted']], 200);
        $this->assertSame('delivered', $this->worker->deliver($parent));
        $this->assertSame([$child], $this->fixture->outbox->dueIds());
        $this->assertSame('delivered', $this->worker->deliver($child));
        $this->assertSame('skipped', $this->worker->deliver($child));
        $this->http->assertSentCount(2);
    }

    public function test_dependencies_cannot_cross_organization_or_resource_identity(): void
    {
        $parent = $this->record();
        $this->failure(fn () => $this->record($this->report(['reference' => 'result:other', 'organization_id' => '22222222-2222-4222-8222-222222222222']), $parent), 'invalid_dependency');
        $this->failure(fn () => $this->record($this->report(['operation' => 'deleted', 'reference' => 'file:unrelated', 'reservation_reference' => null,
            'completion_reference' => null, 'actual_amount' => null]), $parent), 'invalid_dependency');
        $this->assertSame(1, $this->fixture->connection->table('business_evidence')->count());
    }

    public function test_uncertain_result_can_be_resolved_by_a_dependent_report_with_verified_evidence(): void
    {
        $uncertain = $this->record($this->report(['operation' => 'uncertain', 'reference' => 'result:uncertain',
            'completion_reference' => null, 'actual_amount' => null, 'evidence_reference' => 'evidence:uncertain']));
        $resolved = $this->record($this->report(), $uncertain);
        $this->http->fakeSequence()->push(['status' => 'ok', 'data' => $this->reservation(['state' => 'uncertain', 'completion_reference' => null, 'committed_at' => null])], 201)
            ->push(['status' => 'ok', 'data' => $this->reservation()], 201);
        $this->assertSame('skipped', $this->worker->deliver($resolved));
        $this->assertSame('delivered', $this->worker->deliver($uncertain));
        $this->assertSame('delivered', $this->worker->deliver($resolved));
        $this->http->assertSent(fn ($r) => $r['outcome'] === 'committed' && $r['evidence_reference'] === 'evidence:one');
    }

    public function test_command_is_opt_in_and_delivers_only_due_reports_with_a_bounded_limit(): void
    {
        $configuration = Container::getInstance()->make('config');
        // A fresh unbooted app supplies the console lifecycle without loading consumer config or .env.
        $container = new Application(dirname(__DIR__));
        $container->instance('config', $configuration);
        $container->instance(ServiceQuotaOutbox::class, $this->fixture->outbox);
        $container->instance(ServiceQuotaOutboxWorker::class, $this->worker);
        $command = new DeliverServiceQuotaReportsCommand;
        $command->setLaravel($container);
        $tester = new CommandTester($command);
        config(['keloola-quota.outbox.enabled' => false]);
        $this->assertSame(0, $tester->execute([]));
        $this->assertStringContainsString('disabled', $tester->getDisplay());
        config(['keloola-quota.outbox.enabled' => true]);
        $this->assertSame(2, $tester->execute(['--limit' => '1001']));
        $this->assertSame(2, $tester->execute(['--limit' => '1.5']));
        $id = $this->record();
        $this->http->fake(fn () => $this->http->response(['status' => 'ok', 'data' => $this->reservation()], 201));
        $this->assertSame(0, $tester->execute(['--limit' => '1']));
        $this->assertSame('delivered', $this->fixture->outbox->inspect($id)['state']);
    }

    public function test_provider_loads_outbox_migrations_only_after_opt_in_and_default_adapters_deny_delivery(): void
    {
        foreach ([false, true] as $enabled) {
            $app = new Application(dirname(__DIR__));
            $app->instance('config', new Repository(['keloola-quota' => [
                'outbox' => ['enabled' => $enabled], 'provisioning' => ['register_routes' => false],
            ]]));
            $app->instance(Router::class, new Router(new Dispatcher($app), $app));
            $migrator = new class
            {
                public array $paths = [];

                public function path(string $path): void
                {
                    $this->paths[] = $path;
                }
            };
            $app->instance('migrator', $migrator);
            $provider = new QuotaServiceProvider($app);
            $provider->register();
            $provider->boot();
            $this->assertCount($enabled ? 2 : 1, $migrator->paths);
            $this->assertSame($enabled, count(array_filter($migrator->paths, fn ($p) => str_ends_with($p, '/database/service-quota-migrations'))) === 1);
            $this->assertNull($app->make(ServiceQuotaTokenResolver::class)->resolve($this->report()));
            $this->assertFalse($app->make(ServiceQuotaEvidenceVerifier::class)->verify($this->report(), $this->fixture->connection));
            if (! $enabled) {
                $this->failure(fn () => $app->make(ServiceQuotaOutbox::class), 'outbox_disabled');
            }
        }
    }

    public function test_legacy_resource_deletion_only_reports_its_known_reference_and_unknown_resource_is_blocked(): void
    {
        $id = $this->record($this->report(['operation' => 'deleted', 'reference' => 'legacy:file-1', 'reservation_reference' => null,
            'completion_reference' => null, 'actual_amount' => null]));
        $this->http->fake(fn () => $this->http->response(['code' => 'resource_not_found'], 404));
        $this->assertSame('blocked', $this->worker->deliver($id));
        $this->assertSame('resource_not_found', $this->fixture->outbox->inspect($id)['last_error']);
        $this->http->assertSent(fn ($request) => $request->method() === 'DELETE' && str_contains($request->url(), '/resources/legacy%3Afile-1'));
        $this->http->assertSentCount(1);
    }

    public function test_queue_job_contains_only_outbox_id_and_uses_the_same_worker(): void
    {
        $id = $this->record();
        $job = new DeliverServiceQuotaReport($id);
        $encoded = serialize($job);
        $this->assertStringContainsString($id, $encoded);
        $this->assertStringNotContainsString('fixture.alice.token', $encoded);
        $this->assertStringNotContainsString('organization_id', $encoded);
        $this->http->fake(fn () => $this->http->response(['status' => 'ok', 'data' => $this->reservation()], 201));
        unserialize($encoded)->handle($this->worker);
        $this->assertSame('delivered', $this->fixture->outbox->inspect($id)['state']);
    }
}
