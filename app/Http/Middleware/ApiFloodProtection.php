<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Per-IP global API flood protection.
 *
 * Runs before authentication and route-model binding so abusive request
 * floods are rejected with HTTP 429 before touching the database.
 */
class ApiFloodProtection
{
    public function handle(Request $request, Closure $next): Response
    {
        // Always allow lightweight mobile/PWA connectivity probes without burning shared carrier CGNAT IP quota
        if ($request->is('api/health')) {
            return $next($request);
        }

        $maxAttempts = max(1, (int) config('ratelimit.global_per_minute', 300));
        $key = 'api:global-ip:' . $request->ip();

        if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
            $retryAfter = max(1, RateLimiter::availableIn($key));
            $waitLabel = self::formatWaitDuration($retryAfter);

            return response()->json([
                'success'     => false,
                'code'        => 'TOO_MANY_REQUESTS',
                'message'     => "Too many requests from your network. Please try again in {$waitLabel}.",
                'retry_after' => $retryAfter,
            ], 429)->withHeaders([
                'Retry-After'           => $retryAfter,
                'X-RateLimit-Limit'     => $maxAttempts,
                'X-RateLimit-Remaining' => 0,
            ]);
        }

        RateLimiter::hit($key, 60);
        $remaining = max(0, $maxAttempts - RateLimiter::attempts($key));

        $response = $next($request);

        // Preserve stricter route-level rate-limit headers if already set by ThrottleRequests
        if (!$response->headers->has('X-RateLimit-Limit')) {
            $response->headers->set('X-RateLimit-Limit', (string) $maxAttempts);
            $response->headers->set('X-RateLimit-Remaining', (string) $remaining);
        }

        return $response;
    }

    public static function formatWaitDuration(int $seconds): string
    {
        if ($seconds >= 60) {
            $minutes = (int) ceil($seconds / 60);
            return $minutes === 1 ? '1 minute' : "{$minutes} minutes";
        }

        return $seconds === 1 ? '1 second' : "{$seconds} seconds";
    }
}
