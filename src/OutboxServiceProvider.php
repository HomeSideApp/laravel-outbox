<?php

declare(strict_types=1);

namespace HomeSide\Outbox;

use Illuminate\Support\ServiceProvider;

/**
 * Registra la cola offline: configuración, migraciones y los dos servicios que
 * la app resuelve (`Outbox` para encolar, `OutboxFlusher` para vaciar).
 */
final class OutboxServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/outbox.php', 'outbox');

        $this->app->singleton(Outbox::class);
        $this->app->singleton(OutboxFlusher::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../config/outbox.php' => config_path('outbox.php'),
        ], 'outbox-config');

        $this->publishes([
            __DIR__.'/../database/migrations' => database_path('migrations'),
        ], 'outbox-migrations');
    }
}
