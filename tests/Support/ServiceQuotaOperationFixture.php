<?php

namespace Keloola\Quota\Tests\Support;

use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\MigrationServiceProvider;
use Illuminate\Encryption\EncryptionServiceProvider;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\Factory;
use Illuminate\Routing\RoutingServiceProvider;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\TranslationServiceProvider;
use Keloola\Quota\QuotaServiceProvider;
use Psr\Log\NullLogger;

/** No consumer source, .env, business tables or live credentials are loaded. */
final class ServiceQuotaOperationFixture
{
    public Application $app;

    public Capsule $database;

    private $previousContainer;

    private $previousFacade;

    public function __construct(public Factory $http)
    {
        $this->previousContainer = Container::getInstance();
        $this->previousFacade = Facade::getFacadeApplication();
        $this->app = new Application(dirname(__DIR__, 2));
        $this->app->instance('env', 'testing');
        $this->app->instance('config', new Repository([
            'app' => ['key' => 'base64:'.base64_encode(str_repeat('x', 32)), 'cipher' => 'AES-256-CBC', 'locale' => 'en'],
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]],
            'keloola-quota' => ['operations' => ['enabled' => true], 'provisioning' => ['register_routes' => false]],
        ]));
        $this->app->instance('log', new NullLogger);
        $this->app->instance(Factory::class, $http);
        foreach ([FilesystemServiceProvider::class, MigrationServiceProvider::class, CacheServiceProvider::class, EncryptionServiceProvider::class, TranslationServiceProvider::class, RoutingServiceProvider::class] as $provider) {
            $this->app->register($provider);
        }
        $this->database = new Capsule($this->app);
        $this->database->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->database->setAsGlobal();
        $this->database->setEventDispatcher($this->app->make('events'));
        $this->database->bootEloquent();
        $this->app->instance('db', $this->database->getDatabaseManager());
        $this->app->bind('db.schema', fn () => $this->database->schema());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        $provider = new QuotaServiceProvider($this->app);
        $provider->register();
        $provider->boot();
        foreach (array_merge(glob(dirname(__DIR__, 2).'/database/service-quota-migrations/*.php'), glob(dirname(__DIR__, 2).'/database/service-quota-operation-migrations/*.php')) as $path) {
            (require $path)->up();
        }
    }

    public function close(): void
    {
        $this->database->getDatabaseManager()->disconnect();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousFacade);
        Container::setInstance($this->previousContainer);
    }
}
