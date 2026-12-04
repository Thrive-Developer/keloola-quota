<?php

namespace Keloola\Quota\Tests;

use Carbon\Carbon;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Facade;
use Keloola\Quota\Exceptions\QuotaExceededException;
use Keloola\Quota\Models\AppPlanQuota;
use Keloola\Quota\Models\QuotaMetric;
use Keloola\Quota\Models\QuotaUsage;
use Keloola\Quota\Services\QuotaManager;
use Keloola\Quota\Services\ServiceQuotaClient;
use Keloola\Quota\Services\ServiceQuotaScope;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class LocalQuotaCompatibilityTest extends TestCase
{
    private Capsule $database;

    private $previousContainer;

    private $previousFacadeApplication;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->previousFacadeApplication = Facade::getFacadeApplication();
        $container = new Container;
        Container::setInstance($container);
        $container->instance('config', new Repository(['keloola-quota' => require dirname(__DIR__).'/config/keloola-quota.php']));
        $container->instance('log', new NullLogger);
        $this->database = new Capsule($container);
        $this->database->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
        $this->database->setEventDispatcher(new Dispatcher($container));
        $this->database->setAsGlobal();
        $this->database->bootEloquent();
        $container->instance('db', $this->database->getDatabaseManager());
        $container->bind('db.schema', fn () => $this->database->schema());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
        foreach (glob(dirname(__DIR__).'/database/migrations/*.php') as $path) {
            (require $path)->up();
        }
        Carbon::setTestNow('2026-12-04 12:00:00');
        foreach (['invoices' => 'counter', 'users' => 'snapshot'] as $code => $type) {
            $metric = QuotaMetric::create(['app_id' => 2, 'name' => $code, 'code' => $code, 'type' => $type, 'unit' => 'item', 'is_active' => true]);
            AppPlanQuota::create(['app_plan_id' => 5, 'quota_metric_id' => $metric->id, 'limit' => 10, 'is_unlimited' => false]);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->database->getDatabaseManager()->disconnect();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousFacadeApplication);
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    public function test_service_scope_does_not_touch_local_balances_or_change_the_active_local_context(): void
    {
        $local = (new QuotaManager)->app(2)->for('11111111-1111-4111-8111-111111111111')->plan(5);
        $local->increment('invoices', 3);
        $context = $local->service('keloola-file')->app(7)->for('22222222-2222-4222-8222-222222222222')->withToken('fixture.token')->context();
        $this->assertSame(7, $context->appId());
        $this->assertSame(3, $local->used('invoices'));
        $this->assertSame(7, $local->remaining('invoices'));
        $this->assertSame(1, QuotaUsage::count());
        $this->assertFalse(QuotaUsage::where('organization_id', $context->organizationId())->exists());
        $local->increment('invoices', 7);
        $this->expectException(QuotaExceededException::class);
        $local->increment('invoices');
    }

    public function test_local_counter_periods_and_snapshot_deletion_remain_compatible(): void
    {
        $local = (new QuotaManager)->app(2)->for('11111111-1111-4111-8111-111111111111')->plan(5);
        $local->increment('invoices', 3);
        $local->increment('users', 4);
        $local->decrement('users', 1);
        Carbon::setTestNow('2027-01-04 12:00:00');
        $this->assertSame(0, $local->used('invoices'));
        $this->assertSame(3, $local->used('users'));
        $this->assertSame('snapshot', $local->report()['users']['type']);
        $this->assertSame(3, $local->report()['users']['used']);
    }

    public function test_shared_reserve_and_commit_never_create_a_second_local_usage_balance(): void
    {
        $local = (new QuotaManager)->app(2)->for('11111111-1111-4111-8111-111111111111')->plan(5);
        $local->increment('invoices', 3);
        $tables = ['quota_metrics', 'app_plan_quotas', 'quota_usages', 'quota_usage_logs'];
        $before = [];
        foreach ($tables as $table) {
            $before[$table] = $this->database->table($table)->get()->toJson();
        }
        $http = new Factory;
        $http->preventStrayRequests();
        $data = json_decode(file_get_contents(__DIR__.'/Fixtures/quota-reservation.json'), true, 512, JSON_THROW_ON_ERROR);
        $http->fakeSequence()->push(['status' => 'ok', 'data' => $data], 201)
            ->push(['status' => 'ok', 'data' => array_replace($data, ['state' => 'committed', 'completion_reference' => 'reply:stored-1'])], 201);
        $scope = (new ServiceQuotaScope('ai-chat', new ServiceQuotaClient($http, 'https://sso.example.test')))
            ->app(2)->for($data['organization_id'])->withToken('fixture.alice.token');
        $this->assertTrue($scope->reserve('chat', 1, 'upload:fixture-1', 'request:fixture-1')->wasCreated());
        $this->assertSame('committed', $scope->commit('upload:fixture-1', 'result:1', 'reply:stored-1', 1)->state());
        foreach ($tables as $table) {
            $this->assertSame($before[$table], $this->database->table($table)->get()->toJson(), $table.' was changed');
        }
        $this->assertSame(3, $local->used('invoices'));
        $http->assertSentCount(2);
    }
}
