<?php

use App\Http\Api\Problem;
use App\Http\Api\ProblemRenderer;
use App\Http\Api\V1\Middleware\AssignRequestId;
use App\Http\Api\V1\Middleware\AuthenticateApiClient;
use App\Http\Api\V1\Middleware\RateLimitApiClient;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TrustConfiguredProxies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Sentry\Laravel\Integration;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->replace(TrustProxies::class, TrustConfiguredProxies::class);
        $middleware->append(SecurityHeaders::class);
        $middleware->redirectGuestsTo('/entrar');
        $middleware->redirectUsersTo('/painel');
        $middleware->alias([
            'ane.request_id' => AssignRequestId::class,
            'ane.auth' => AuthenticateApiClient::class,
            'ane.rate_limit' => RateLimitApiClient::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(fn (Throwable $e, Request $request) => ProblemRenderer::render($e, $request));
        $exceptions->dontReport([Problem::class]);
        Integration::handles($exceptions); // Sentry: só envia com SENTRY_LARAVEL_DSN definido
    })->create();
