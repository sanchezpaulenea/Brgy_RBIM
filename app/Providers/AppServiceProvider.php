<?php

namespace App\Providers;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->ensureFileCacheDirectory();
        $this->appendCurrentHostToSanctumStatefulDomains();
        $this->configureDatabaseTimezone();
    }

    /**
     * `config:cache` freezes sanctum.stateful before any HTTP request, so the
     * Laravel Cloud host is missing unless it was already in the environment.
     * Add the host that actually received this request.
     */
    private function appendCurrentHostToSanctumStatefulDomains(): void
    {
        if ($this->app->runningInConsole() || ! $this->app->bound('request')) {
            return;
        }

        $host = request()->getHttpHost();

        if ($host === '') {
            return;
        }

        $stateful = config('sanctum.stateful', []);

        if (! is_array($stateful) || in_array($host, $stateful, true)) {
            return;
        }

        config(['sanctum.stateful' => [...$stateful, $host]]);
    }

    private function ensureFileCacheDirectory(): void
    {
        $path = config('cache.stores.file.path');

        if (! is_string($path) || $path === '' || is_dir($path)) {
            return;
        }

        @mkdir($path, 0777, true);
    }

    private function configureDatabaseTimezone(): void
    {
        if (! in_array(config('database.default'), ['mysql', 'mariadb'], true)) {
            return;
        }

        $timezone = config('app.timezone', 'UTC');
        $offset = now($timezone)->format('P');

        DB::statement("SET time_zone = '{$offset}'");
    }
}
