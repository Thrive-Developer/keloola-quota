<?php

namespace Keloola\Quota\Tests\Support;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use Keloola\Quota\Contracts\ServiceQuotaEvidenceVerifier;
use Keloola\Quota\Services\ServiceQuotaOutbox;
use Keloola\Quota\Support\ServiceQuotaReport;

/** Isolated host adapter with durable, scoped evidence. Never loads an application or its credentials. */
final class ServiceQuotaOutboxFixture
{
    public Capsule $database;

    public ConnectionInterface $connection;

    public ServiceQuotaOutbox $outbox;

    public ServiceQuotaEvidenceVerifier $verifier;

    private $previousContainer;

    private $previousFacade;

    public function __construct(string $path = ':memory:')
    {
        $this->previousContainer = Container::getInstance();
        $this->previousFacade = Facade::getFacadeApplication();
        $container = new Container;
        Container::setInstance($container);
        $container->instance('config', new Repository(['keloola-quota' => ['outbox' => ['enabled' => true, 'connection' => null, 'table' => 'service_quota_outbox']]]));
        $this->database = new Capsule($container);
        $this->database->addConnection(['driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => true]);
        $this->database->setEventDispatcher(new Dispatcher($container));
        $this->database->setAsGlobal();
        $this->database->bootEloquent();
        $container->instance('db', $this->database->getDatabaseManager());
        $container->bind('db.schema', fn () => $this->database->schema());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
        $this->connection = $this->database->getConnection();
        if (! $this->database->schema()->hasTable('service_quota_outbox')) {
            (require dirname(__DIR__, 2).'/database/service-quota-migrations/2026_12_04_000001_create_service_quota_outbox_table.php')->up();
            $this->database->schema()->create('business_evidence', function (Blueprint $table) {
                $table->string('reference')->primary();
                foreach (['organization_id', 'service_code', 'metric_code', 'actor_reference', 'kind'] as $key) {
                    $table->string($key);
                }
                $table->unsignedBigInteger('app_id');
                $table->string('completion_reference')->nullable();
                $table->unsignedBigInteger('amount')->nullable();
                $table->boolean('verified');
                $table->text('private_business_body');
            });
        }
        $this->verifier = new class implements ServiceQuotaEvidenceVerifier
        {
            public function verify(ServiceQuotaReport $report, ConnectionInterface $connection): bool
            {
                $row = $connection->table('business_evidence')->where('reference', $report->get('evidence_reference'))->first();
                if (! $row || ! $row->verified) {
                    return false;
                }
                foreach (['organization_id', 'service_code', 'metric_code', 'actor_reference', 'app_id', 'completion_reference'] as $key) {
                    if ($report->get($key) !== $row->$key) {
                        return false;
                    }
                }
                $kind = ['committed' => 'persisted_result', 'released' => 'verified_no_result', 'uncertain' => 'unresolved_operation', 'deleted' => 'verified_physical_deletion'];

                return $row->kind === $kind[$report->get('operation')] && $row->amount === $report->get('actual_amount');
            }
        };
        $this->outbox = new ServiceQuotaOutbox($this->connection, $this->verifier);
    }

    public function persist(ServiceQuotaReport $report): callable
    {
        return function (ConnectionInterface $connection) use ($report) {
            $kind = ['committed' => 'persisted_result', 'released' => 'verified_no_result', 'uncertain' => 'unresolved_operation', 'deleted' => 'verified_physical_deletion'];
            $connection->table('business_evidence')->insert(['reference' => $report->get('evidence_reference'),
                'organization_id' => $report->get('organization_id'), 'service_code' => $report->get('service_code'),
                'metric_code' => $report->get('metric_code'), 'actor_reference' => $report->get('actor_reference'), 'app_id' => $report->get('app_id'),
                'completion_reference' => $report->get('completion_reference'), 'amount' => $report->get('actual_amount'),
                'kind' => $kind[$report->get('operation')], 'verified' => true, 'private_business_body' => 'Private final result; never copied to a report.']);
        };
    }

    public function close(): void
    {
        $this->database->getDatabaseManager()->disconnect();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousFacade);
        Container::setInstance($this->previousContainer);
    }
}
