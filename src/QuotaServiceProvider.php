<?php

namespace Keloola\Quota;

use Illuminate\Support\ServiceProvider;
use Illuminate\Routing\Router;
use Keloola\Quota\Console\ResetCounterQuotasCommand;
use Keloola\Quota\Console\ListMetricsCommand;
use Keloola\Quota\Http\Middleware\VerifySsoSignature;
use Keloola\Quota\Services\QuotaManager;
use Keloola\Quota\Services\QuotaProvisioner;

class QuotaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/keloola-quota.php', 'keloola-quota');

        $this->app->singleton('keloola.quota', fn () => new QuotaManager());
        $this->app->alias('keloola.quota', QuotaManager::class);

        $this->app->bindIf(\Keloola\Quota\Services\ServiceQuotaUsage::class, fn () => new \Keloola\Quota\Services\ServiceQuotaUsage(function () {
            throw new \Keloola\Quota\Exceptions\ServiceQuotaOperationException('invalid_context', 422);
        }));

        $this->app->singleton(\Keloola\Quota\Services\ServiceQuotaClient::class, fn ($app) => new \Keloola\Quota\Services\ServiceQuotaClient(
            $app->make(\Illuminate\Http\Client\Factory::class),
            config('keloola-quota.sso.base_url', 'http://localhost:8000'),
            (float) config('keloola-quota.sso.timeout', 15),
            (float) config('keloola-quota.sso.connect_timeout', 5),
        ));

        // The high-level operation API owns its durable evidence and short-lived credentials.
        if (config('keloola-quota.operations.enabled', false)) {
            config(['keloola-quota.outbox.enabled' => true]);
        }
        $this->app->bindIf(\Keloola\Quota\Contracts\ServiceQuotaEvidenceVerifier::class, function ($app) {
            return config('keloola-quota.operations.enabled', false)
                ? new \Keloola\Quota\Support\OperationQuotaEvidenceVerifier
                : new \Keloola\Quota\Support\UnconfiguredQuotaEvidenceVerifier;
        });
        $this->app->bindIf(\Keloola\Quota\Contracts\ServiceQuotaTokenResolver::class, function ($app) {
            return config('keloola-quota.operations.enabled', false)
                ? $app->make(\Keloola\Quota\Services\ServiceQuotaTokens::class)
                : new \Keloola\Quota\Support\UnconfiguredQuotaTokenResolver;
        });
        $this->app->bind(\Keloola\Quota\Services\ServiceQuotaOutbox::class, function ($app) {
            if (! config('keloola-quota.outbox.enabled', false)) {
                throw new \Keloola\Quota\Exceptions\ServiceQuotaOutboxException('outbox_disabled');
            }

            return new \Keloola\Quota\Services\ServiceQuotaOutbox(
                $app->make('db')->connection(config('keloola-quota.outbox.connection')),
                $app->make(\Keloola\Quota\Contracts\ServiceQuotaEvidenceVerifier::class),
                config('keloola-quota.outbox.table', 'service_quota_outbox'),
            );
        });

        $this->app->singleton(QuotaProvisioner::class, fn () => new QuotaProvisioner());
        $this->app->singleton(\Keloola\Quota\Services\QuotaCheckService::class, fn () => new \Keloola\Quota\Services\QuotaCheckService());
        $this->app->singleton(\Keloola\Quota\Services\StorageQuotaService::class, fn () => new \Keloola\Quota\Services\StorageQuotaService());
    }

    public function boot(): void
    {
        // Load and Publish translations
        $this->loadTranslationsFrom(__DIR__ . '/../lang', 'keloola-quota');
        $this->publishes([
            __DIR__ . '/../lang' => $this->app->langPath('vendor/keloola-quota'),
        ], 'keloola-quota-lang');

        // Publish config
        $this->publishes([
            __DIR__ . '/../config/keloola-quota.php' => config_path('keloola-quota.php'),
        ], 'keloola-quota-config');

        // Publish migrations
        $this->publishes([
            __DIR__ . '/../database/migrations' => database_path('migrations'),
        ], 'keloola-quota-migrations');

        $this->publishes([
            __DIR__ . '/../database/service-quota-migrations' => database_path('migrations'),
        ], 'keloola-quota-outbox-migrations');

        $this->publishes([
            __DIR__ . '/../database/service-quota-operation-migrations' => database_path('migrations'),
        ], 'keloola-quota-operation-migrations');

        // Publish seeders
        $this->publishes([
            __DIR__ . '/../database/seeders' => database_path('seeders'),
        ], 'keloola-quota-seeders');

        // Load migrations directly (so a host can run them without publishing)
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
        if (config('keloola-quota.outbox.enabled', false)) {
            $this->loadMigrationsFrom(__DIR__ . '/../database/service-quota-migrations');
        }

        if (config('keloola-quota.operations.enabled', false)) {
            $this->loadMigrationsFrom(__DIR__ . '/../database/service-quota-operation-migrations');
            if (config('keloola-quota.operations.schedule', true)) {
                $this->callAfterResolving(\Illuminate\Console\Scheduling\Schedule::class, function ($schedule) {
                    $schedule->command('keloola-quota:deliver-reports --limit=100')->everyMinute()->withoutOverlapping();
                });
            }
        }

        // Register the SSO signature middleware alias.
        $router = $this->app->make(Router::class);
        $router->aliasMiddleware('keloola.quota.sso', VerifySsoSignature::class);
        $router->aliasMiddleware('keloola.quota.context', \Keloola\Quota\Http\Middleware\SetQuotaContext::class);
        $router->aliasMiddleware('keloola.quota.service.context', \Keloola\Quota\Http\Middleware\SetServiceQuotaContext::class);
        $router->aliasMiddleware('keloola.quota.check', \Keloola\Quota\Http\Middleware\CheckQuota::class);
        $router->aliasMiddleware('keloola.quota.storage', \Keloola\Quota\Http\Middleware\CheckStorageQuota::class);

        // Register provisioning routes (SSO push endpoints).
        if (config('keloola-quota.provisioning.register_routes', true)) {
            $this->loadRoutesFrom(__DIR__ . '/../routes/provisioning.php');
        }

        if (config('keloola-quota.service_routes.enabled', false)) {
            $this->loadRoutesFrom(__DIR__ . '/../routes/services.php');
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                ResetCounterQuotasCommand::class,
                ListMetricsCommand::class,
                \Keloola\Quota\Console\DeliverServiceQuotaReportsCommand::class,
            ]);
        }
    }
}
