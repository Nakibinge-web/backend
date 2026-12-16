<?php

use App\Http\Middleware\ApiFloodProtection;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');
        $middleware->append(\Illuminate\Http\Middleware\HandleCors::class);
        $middleware->alias([
            'tenant'    => \App\Http\Middleware\EnsureTenantMiddleware::class,
            'role'      => \App\Http\Middleware\RequireRole::class,
            'developer' => \App\Http\Middleware\EnsureDeveloper::class,
            'module'    => \App\Http\Middleware\CheckModuleAccess::class,
        ]);
        $middleware->api(prepend: [
            \App\Http\Middleware\LogApiRequests::class,
            \App\Http\Middleware\ApiFloodProtection::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                $headers = $e->getHeaders();
                $retryAfter = max(1, (int) ($headers['Retry-After'] ?? 60));
                $waitLabel = ApiFloodProtection::formatWaitDuration($retryAfter);

                return response()->json([
                    'success'     => false,
                    'code'        => 'TOO_MANY_REQUESTS',
                    'message'     => "Too many requests. Please try again in {$waitLabel}.",
                    'retry_after' => $retryAfter,
                ], 429, $headers);
            }

            return null;
        });
    })->create();
