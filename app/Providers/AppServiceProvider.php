<?php

namespace App\Providers;

use App\Http\Middleware\ApiFloodProtection;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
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
        if ($this->app->environment('production')) {
            URL::forceScheme('https');
        }

        $this->configureRateLimiting();
    }

    /**
     * Define tiered rate limiters across all API endpoints to prevent
     * brute-force attacks and server overload.
     */
    protected function configureRateLimiting(): void
    {
        $buildResponse = static function (string $prefix = 'Too many requests.') {
            return static function (Request $request, array $headers) use ($prefix) {
                $retryAfter = max(1, (int) ($headers['Retry-After'] ?? 60));
                $waitLabel = ApiFloodProtection::formatWaitDuration($retryAfter);

                return response()->json([
                    'success'     => false,
                    'code'        => 'TOO_MANY_REQUESTS',
                    'message'     => "{$prefix} Please try again in {$waitLabel}.",
                    'retry_after' => $retryAfter,
                ], 429, $headers);
            };
        };

        // Route-level burst guard on /api/login (covers malformed/validation floods;
        // the 5-failure 10-minute brute-force lockout is enforced in AuthController::login)
        RateLimiter::for('login-burst', function (Request $request) use ($buildResponse) {
            return Limit::perMinute(max(1, (int) config('ratelimit.login_burst_per_minute', 20)))
                ->by('login-burst:' . $request->ip())
                ->response($buildResponse('Too many login requests.'));
        });

        // Account / business registration
        RateLimiter::for('auth-register', function (Request $request) use ($buildResponse) {
            return Limit::perMinutes(
                max(1, (int) config('ratelimit.register_decay_minutes', 10)),
                max(1, (int) config('ratelimit.register_max_attempts', 10))
            )
                ->by('auth-register:' . $request->ip())
                ->response($buildResponse('Too many registration attempts.'));
        });

        // Forgot password OTP send / verify / reset
        RateLimiter::for('auth-otp', function (Request $request) use ($buildResponse) {
            $email = strtolower(trim((string) $request->input('email', '')));
            return Limit::perMinute(max(1, (int) config('ratelimit.otp_per_minute', 10)))
                ->by('auth-otp:' . $request->ip() . ':' . sha1($email))
                ->response($buildResponse('Too many password reset requests.'));
        });

        // Public contact form
        RateLimiter::for('contact', function (Request $request) use ($buildResponse) {
            return Limit::perMinutes(
                max(1, (int) config('ratelimit.contact_decay_minutes', 10)),
                max(1, (int) config('ratelimit.contact_max_attempts', 10))
            )
                ->by('contact:' . $request->ip())
                ->response($buildResponse('Too many contact form submissions.'));
        });

        // Payment initiation & simulation endpoints (keyed strictly per authenticated user so
        // concurrent payers sharing one office/mobile Wi-Fi IP never block each other)
        RateLimiter::for('payments-initiate', function (Request $request) use ($buildResponse) {
            $actor = $request->user()?->id ? 'user:' . $request->user()->id : 'ip:' . $request->ip();
            return Limit::perMinute(max(1, (int) config('ratelimit.payments_init_per_minute', 10)))
                ->by('payments-init:' . $actor)
                ->response($buildResponse('Too many payment initiation requests.'));
        });

        // Payment plans / config / status polling (keyed per authenticated user + transaction reference
        // so 10+ concurrent users on the same Wi-Fi IP never trigger shared-IP 429 collisions)
        RateLimiter::for('payments-status', function (Request $request) use ($buildResponse) {
            $actor = $request->user()?->id ? 'user:' . $request->user()->id : 'ip:' . $request->ip();
            $ref = strtolower(trim((string) ($request->route('reference') ?? $request->route('referenceId') ?? 'general')));
            return Limit::perMinute(max(1, (int) config('ratelimit.payments_status_per_minute', 60)))
                ->by('payments-status:' . $actor . ':ref:' . sha1($ref))
                ->response($buildResponse('Too many payment status checks.'));
        });

        // Payment webhooks (external gateway callbacks)
        RateLimiter::for('payments-webhook', function (Request $request) use ($buildResponse) {
            return Limit::perMinute(max(1, (int) config('ratelimit.payments_webhook_per_minute', 120)))
                ->by('payments-webhook:' . $request->ip())
                ->response($buildResponse('Too many webhook requests.'));
        });

        // Public branding media (logos & signatures)
        RateLimiter::for('media', function (Request $request) use ($buildResponse) {
            return Limit::perMinute(max(1, (int) config('ratelimit.media_per_minute', 120)))
                ->by('media:' . $request->ip())
                ->response($buildResponse('Too many media requests.'));
        });

        // General authenticated API requests (per user, with IP fallback)
        RateLimiter::for('api', function (Request $request) use ($buildResponse) {
            $user = $request->user();
            $max = $user
                ? max(1, (int) config('ratelimit.api_per_minute', 120))
                : max(1, (int) config('ratelimit.api_guest_per_minute', 60));

            return Limit::perMinute($max)
                ->by($user ? 'api:user:' . $user->id : 'api:ip:' . $request->ip())
                ->response($buildResponse('Too many requests.'));
        });

        // Heavy / bulk write endpoints (bulk products, bulk sales, manual report execution)
        RateLimiter::for('api-writes', function (Request $request) use ($buildResponse) {
            $actor = $request->user()?->id ? 'user:' . $request->user()->id : 'ip:' . $request->ip();
            return Limit::perMinute(max(1, (int) config('ratelimit.api_writes_per_minute', 30)))
                ->by('api-writes:' . $actor)
                ->response($buildResponse('Too many write requests.'));
        });

        // CPU/memory-intensive PDF, Word, and Excel report exports
        RateLimiter::for('exports', function (Request $request) use ($buildResponse) {
            $actor = $request->user()?->id ? 'user:' . $request->user()->id : 'ip:' . $request->ip();
            return Limit::perMinute(max(1, (int) config('ratelimit.exports_per_minute', 15)))
                ->by('exports:' . $actor)
                ->response($buildResponse('Too many report export requests.'));
        });

        // AI assistant chat & provider endpoints
        RateLimiter::for('ai', function (Request $request) use ($buildResponse) {
            $actor = $request->user()?->id ? 'user:' . $request->user()->id : 'ip:' . $request->ip();
            return Limit::perMinute(max(1, (int) config('ratelimit.ai_per_minute', 20)))
                ->by('ai:' . $actor)
                ->response($buildResponse('Too many AI requests.'));
        });

        // Developer portal routes
        RateLimiter::for('developer', function (Request $request) use ($buildResponse) {
            $actor = $request->user()?->id ? 'user:' . $request->user()->id : 'ip:' . $request->ip();
            return Limit::perMinute(max(1, (int) config('ratelimit.developer_per_minute', 120)))
                ->by('developer:' . $actor)
                ->response($buildResponse('Too many developer portal requests.'));
        });
    }
}
