<?php

use App\Support\ApiExceptionMessage;
use App\Http\Middleware\EnforceSessionTimeout;
use App\Http\Middleware\EnsureSystemAdministrator;
use App\Http\Middleware\EnsureUserHasPermission;
use App\Providers\AuthServiceProvider;
use App\Providers\RepositoryServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        /*
         * Sanctum stateful domains are configured via SANCTUM_STATEFUL_DOMAINS in .env.
         * The Vue SPA must send requests with the correct Origin header.
         */
        $middleware->statefulApi();

        $middleware->alias([
            'permission' => EnsureUserHasPermission::class,
            'system.admin' => EnsureSystemAdministrator::class,
            'session.timeout' => EnforceSessionTimeout::class,
        ]);
    })
    ->withProviders([
        RepositoryServiceProvider::class,
        AuthServiceProvider::class,
    ])
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );

        /*
         * Production hides every non-HTTP exception behind "Server Error".
         * The API should return the reason instead, without the SQL statement
         * or a stack trace.
         */
        $exceptions->respond(function ($response, Throwable $exception, Request $request) {
            if (! $request->is('api/*') || ! $response instanceof JsonResponse) {
                return $response;
            }

            $payload = $response->getData(true);

            if (! is_array($payload) || ($payload['message'] ?? null) !== 'Server Error') {
                return $response;
            }

            $payload['message'] = ApiExceptionMessage::from($exception);

            return response()->json($payload, $response->getStatusCode());
        });
    })->create();
