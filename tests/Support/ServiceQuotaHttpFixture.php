<?php

namespace Keloola\Quota\Tests\Support;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use Illuminate\View\ViewServiceProvider;
use Keloola\Quota\Facades\Quota;
use Keloola\Quota\Http\Middleware\SetServiceQuotaContext;
use Keloola\Quota\Models\AppPlanQuota;
use Keloola\Quota\Models\QuotaMetric;
use Keloola\Quota\QuotaServiceProvider;
use Keloola\Quota\Services\QuotaManager;
use Psr\Log\NullLogger;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Isolated Laravel routing/SQLite host, with synthetic authorization adapters and no consumer bootstrap/.env. */
final class ServiceQuotaHttpFixture
{
    public Application $app;

    public Capsule $database;

    public Router $router;

    private $previousContainer;

    private $previousFacade;

    public function __construct(Factory $http, array $configuration = [])
    {
        $this->previousContainer = Container::getInstance();
        $this->previousFacade = Facade::getFacadeApplication();
        $this->app = new Application(dirname(__DIR__, 2));
        $config = new Repository(['keloola-quota' => require dirname(__DIR__, 2).'/config/keloola-quota.php',
            'app' => ['env' => 'testing', 'debug' => false], 'view' => ['paths' => [], 'compiled' => sys_get_temp_dir()]]);
        $config->set('keloola-quota.service_routes.enabled', true);
        $config->set('keloola-quota.service_routes.middleware', [SyntheticServiceQuotaMapper::class]);
        $config->set('keloola-quota.provisioning.middleware', [SyntheticLocalQuotaMapper::class]);
        $config->set('keloola-quota.sso.base_url', 'https://sso.example.test');
        foreach ($configuration as $key => $value) {
            $config->set($key, $value);
        }
        $this->app->instance('config', $config);
        $this->app->instance('log', new NullLogger);
        $this->app->instance(Factory::class, $http);
        $this->app->register(FilesystemServiceProvider::class);
        $this->app->register(ViewServiceProvider::class);
        $this->database = new Capsule($this->app);
        $this->database->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
        $this->database->setEventDispatcher($this->app->make('events'));
        $this->database->setAsGlobal();
        $this->database->bootEloquent();
        $this->app->instance('db', $this->database->getDatabaseManager());
        $this->app->bind('db.schema', fn () => $this->database->schema());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') as $path) {
            (require $path)->up();
        }
        foreach (['invoices' => ['counter', 'item', 10], 'storage_bytes' => ['snapshot', 'byte', 4096]] as $code => [$type, $unit, $limit]) {
            $metric = QuotaMetric::create(['app_id' => 2, 'name' => $code, 'code' => $code, 'type' => $type, 'unit' => $unit, 'is_active' => true]);
            AppPlanQuota::create(['app_plan_id' => 5, 'quota_metric_id' => $metric->id, 'limit' => $limit, 'is_unlimited' => false]);
        }
        $local = (new QuotaManager)->app(2)->for('11111111-1111-4111-8111-111111111111')->plan(5);
        $local->increment('invoices', 3);
        $local->increment('storage_bytes', 2048);
        $this->router = $this->app->make('router');
        $this->app->instance(Router::class, $this->router);
        $provider = new QuotaServiceProvider($this->app);
        $provider->register();
        $provider->boot();
    }

    public function dispatch(Request $request)
    {
        $this->app->instance('request', $request);
        try {
            return $this->router->dispatch($request);
        } catch (HttpExceptionInterface $exception) {
            return new JsonResponse(['status' => 'error', 'code' => 'route_not_available', 'message' => 'Route is unavailable.'], $exception->getStatusCode(), ['Cache-Control' => 'no-store, private']);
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

/** Test-only host mapping. Identity matching is synthetic, not JWT validation. */
class SyntheticServiceQuotaMapper
{
    public function handle(Request $request, \Closure $next)
    {
        $token = $request->bearerToken();
        if ($token !== null && ! in_array($token, ['fixture.alice.token', 'fixture.refreshed.token', 'fixture.bob.token'], true)) {
            return new JsonResponse(['status' => 'error', 'code' => 'invalid_token', 'message' => 'Authentication failed.'], 401, ['Cache-Control' => 'no-store, private']);
        }
        $request->attributes->set(SetServiceQuotaContext::APP_ATTRIBUTE, $token === 'fixture.bob.token' ? 7 : 2);
        $request->attributes->set(SetServiceQuotaContext::ORGANIZATION_ATTRIBUTE, $token === 'fixture.bob.token'
            ? '22222222-2222-4222-8222-222222222222' : '11111111-1111-4111-8111-111111111111');

        return $next($request);
    }
}

class SyntheticLocalQuotaMapper
{
    public function handle(Request $request, \Closure $next)
    {
        Quota::app(2)->for('11111111-1111-4111-8111-111111111111')->plan(5);

        return $next($request);
    }
}
