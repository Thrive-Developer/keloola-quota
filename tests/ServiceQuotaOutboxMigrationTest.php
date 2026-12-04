<?php

namespace Keloola\Quota\Tests;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

class ServiceQuotaOutboxMigrationTest extends TestCase
{
    private $previousContainer;

    private $previousFacade;

    private Container $container;

    private Capsule $database;

    protected function setUp(): void
    {
        $this->previousContainer = Container::getInstance();
        $this->previousFacade = Facade::getFacadeApplication();
        $this->container = new Container;
        Container::setInstance($this->container);
        $this->container->instance('config', new Repository(['keloola-quota' => ['outbox' => ['table' => 'service_quota_outbox']]]));
        $this->database = new Capsule($this->container);
        $this->container->instance('db', $this->database->getDatabaseManager());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->container);
    }

    protected function tearDown(): void
    {
        $this->database->getDatabaseManager()->disconnect();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousFacade);
        Container::setInstance($this->previousContainer);
    }

    private function migration()
    {
        return require dirname(__DIR__).'/database/service-quota-migrations/2026_12_04_000001_create_service_quota_outbox_table.php';
    }

    public function test_postgres_primary_key_is_created_before_the_self_referencing_foreign_key(): void
    {
        // SQL compilation only: pretend never connects to this deliberately unusable address.
        $this->database->addConnection(['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'unused', 'prefix' => '']);
        $connection = $this->database->getConnection();
        foreach (['service_quota_outbox', 'custom_service_reports'] as $table) {
            $this->container->make('config')->set('keloola-quota.outbox.table', $table);
            $queries = $connection->pretend(fn () => $this->migration()->up());
            $primary = array_keys(array_filter($queries, fn ($query) => str_contains($query['query'], ' primary key ')));
            $foreign = array_keys(array_filter($queries, fn ($query) => str_contains($query['query'], ' foreign key ')));
            $this->assertCount(1, $primary);
            $this->assertCount(1, $foreign);
            $this->assertLessThan($foreign[0], $primary[0], 'PostgreSQL requires a unique/primary key before adding a self-reference.');
        }
    }

    public function test_real_postgres_migration_enforces_primary_and_dependency_constraints_and_rolls_back(): void
    {
        $socket = getenv('KELOOLA_QUOTA_TEST_PG_SOCKET');
        if (! $socket) {
            $this->markTestSkipped('Set KELOOLA_QUOTA_TEST_PG_SOCKET to an isolated /tmp/keloola-quota-pg-* cluster socket.');
        }
        $this->assertMatchesRegularExpression('#^/(?:private/)?tmp/keloola-quota-pg-[a-zA-Z0-9_-]+/socket$#D', $socket);
        $this->database->addConnection(['driver' => 'pgsql', 'host' => $socket, 'port' => 55437, 'database' => 'postgres',
            'username' => get_current_user(), 'password' => '', 'prefix' => '']);
        $connection = $this->database->getConnection();
        $migration = $this->migration();
        try {
            $connection->transaction(fn () => $migration->up());
            $schema = $connection->getSchemaBuilder();
            $this->assertTrue($schema->hasTable('service_quota_outbox'));
            $parent = '11111111-1111-4111-8111-111111111111';
            $child = '22222222-2222-4222-8222-222222222222';
            $row = ['fingerprint' => str_repeat('f', 64), 'report' => '{}', 'state' => 'pending', 'attempts' => 0, 'available_at' => '2026-12-04 00:00:00'];
            $connection->table('service_quota_outbox')->insert($row + ['id' => $parent, 'idempotency_key' => str_repeat('a', 64)]);
            $connection->table('service_quota_outbox')->insert($row + ['id' => $child, 'idempotency_key' => str_repeat('b', 64), 'depends_on' => $parent]);
            $this->assertSame(2, $connection->table('service_quota_outbox')->count());
            try {
                $connection->transaction(fn () => $connection->table('service_quota_outbox')->where('id', $parent)->delete());
                $this->fail('A depended-on report cannot be deleted.');
            } catch (QueryException $error) {
                $this->assertSame('23503', (string) $error->getCode());
            }
            try {
                $connection->transaction(fn () => $connection->table('service_quota_outbox')->insert($row + ['id' => $parent, 'idempotency_key' => str_repeat('c', 64)]));
                $this->fail('Duplicate primary keys must be rejected.');
            } catch (QueryException $error) {
                $this->assertSame('23505', (string) $error->getCode());
            }
            $migration->down();
            $this->assertFalse($schema->hasTable('service_quota_outbox'));
            $connection->transaction(fn () => $migration->up());
            $this->assertTrue($schema->hasTable('service_quota_outbox'), 'Migration can run again after rollback.');
        } finally {
            $migration->down();
        }
    }
}
