<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use App\Http\Middleware\ApiFloodProtection;
use App\Jobs\SendPasswordResetOtpJob;
use App\Mail\PasswordResetOtpMailable;
use App\Models\PasswordResetOtp;
use App\Models\Tenant;
use App\Models\User;

class AuthController extends Controller
{
    public function showLoginForm()
    {
        return view('auth.login');
    }

    public function login(Request $request)
    {
        $isApi = $request->wantsJson() || $request->isJson() || $request->expectsJson();

        // Accept 'login' (email or username) with backward-compat fallback to 'email'
        $loginValue = $request->input('login') ?? $request->input('email');
        $loginNormalized = strtolower(trim((string) $loginValue));

        $maxAttempts = max(1, (int) config('ratelimit.login_max_attempts', 5));
        $lockoutSeconds = max(60, (int) config('ratelimit.login_lockout_seconds', 600));
        $accountKey = $loginNormalized !== '' ? 'login:account:' . sha1($loginNormalized) : null;
        $ipKey = 'login:ip:' . $request->ip();

        // Enforce 10-minute lockout after 5 failed attempts BEFORE validation or DB queries
        $lockoutRetryAfter = $this->getLoginLockoutRetryAfter($accountKey, $ipKey, $maxAttempts);
        if ($lockoutRetryAfter > 0) {
            return $this->loginLockoutResponse($isApi, $lockoutRetryAfter, $maxAttempts);
        }

        // Guard against high-rate malformed/422 login floods without interfering with the 5-attempt lockout
        $burstMax = max($maxAttempts + 1, (int) config('ratelimit.login_burst_per_minute', 20));
        $burstKey = 'login:burst:' . $request->ip();
        if (RateLimiter::tooManyAttempts($burstKey, $burstMax)) {
            $retryAfter = max(1, RateLimiter::availableIn($burstKey));
            $waitLabel = ApiFloodProtection::formatWaitDuration($retryAfter);
            $burstMessage = "Too many login requests. Please try again in {$waitLabel}.";

            if ($isApi) {
                return response()->json([
                    'success'     => false,
                    'code'        => 'TOO_MANY_REQUESTS',
                    'message'     => $burstMessage,
                    'retry_after' => $retryAfter,
                ], 429)->withHeaders([
                    'Retry-After'           => $retryAfter,
                    'X-RateLimit-Limit'     => $burstMax,
                    'X-RateLimit-Remaining' => 0,
                ]);
            }

            throw ValidationException::withMessages(['login' => $burstMessage]);
        }
        RateLimiter::hit($burstKey, 60);

        $request->validate([
            'password' => 'required|string',
        ]);

        if ($loginNormalized === '') {
            if ($isApi) {
                return response()->json([
                    'success' => false,
                    'message' => 'The email or username field is required.',
                ], 422);
            }
            throw ValidationException::withMessages([
                'login' => 'The email or username field is required.',
            ]);
        }

        // Look up by email or username so staff can log in with either identifier
        $user = User::where('email', $loginNormalized)
                    ->orWhere('username', $loginNormalized)
                    ->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            $lockedSeconds = $this->recordFailedLoginAttempt($accountKey, $ipKey, $maxAttempts, $lockoutSeconds);
            if ($lockedSeconds > 0) {
                return $this->loginLockoutResponse($isApi, $lockedSeconds, $maxAttempts);
            }

            $attemptsUsed = max(RateLimiter::attempts($accountKey), RateLimiter::attempts($ipKey));
            $remaining = max(0, $maxAttempts - $attemptsUsed);

            if ($isApi) {
                return response()->json([
                    'success'            => false,
                    'message'            => 'The provided credentials do not match our records.',
                    'attempts_remaining' => $remaining,
                ], 401)->withHeaders([
                    'X-RateLimit-Limit'     => $maxAttempts,
                    'X-RateLimit-Remaining' => $remaining,
                ]);
            }

            return back()->withErrors([
                'login' => 'The provided credentials do not match our records.',
            ]);
        }

        // Credentials matched — check account status before creating a session
        if (isset($user->is_active) && !$user->is_active) {
            $lockedSeconds = $this->recordFailedLoginAttempt($accountKey, $ipKey, $maxAttempts, $lockoutSeconds);
            if ($lockedSeconds > 0) {
                return $this->loginLockoutResponse($isApi, $lockedSeconds, $maxAttempts);
            }

            if ($isApi) {
                return response()->json([
                    'success' => false,
                    'message' => 'Your account has been disabled. Please contact your system administrator.',
                ], 403);
            }
            return back()->withErrors(['login' => 'Your account has been disabled.']);
        }

        // Check tenant existence and whether its subscription period has ended
        $tenant = Tenant::find($user->tenant_id);
        if (!$tenant) {
            if ($isApi) {
                return response()->json([
                    'success' => false,
                    'message' => 'Business account not found. Please contact support.',
                ], 403);
            }
            return back()->withErrors(['login' => 'Business account not found. Please contact support.']);
        }

        // Allow users whose subscription expired to sign in so they can access System Settings
        // and renew/subscribe; all other modules remain locked until payment completes.
        $isSubscriptionExpired = !$user->hasRole('developer') && $tenant->isSubscriptionExpired();

        // Clear the login rate limiter now that credentials are valid
        RateLimiter::clear($accountKey);
        RateLimiter::clear($ipKey);

        if (!$isApi) {
            Auth::guard('web')->login($user);
            $request->session()->regenerate();
            return redirect()->intended('/');
        }

        $user->load('roles.permissions:id,name', 'tenant');
        $token = $user->createToken('api-token')->plainTextToken;

        $response = [
            'success'              => true,
            'user'                 => $user,
            'token'                => $token,
            'subscription_expired' => $isSubscriptionExpired,
            'message'              => $isSubscriptionExpired
                ? 'Login successful. Your subscription has expired; please subscribe to a plan in System Settings to unlock your modules.'
                : 'Login successful.',
        ];

        if ($isSubscriptionExpired) {
            $response['renewal_token'] = \Illuminate\Support\Facades\Crypt::encryptString((string) $tenant->id);
        }

        return response()->json($response);
    }

    /**
     * Return remaining lockout seconds if either account or IP limiter is locked.
     */
    private function getLoginLockoutRetryAfter(?string $accountKey, string $ipKey, int $maxAttempts): int
    {
        $retryAfter = 0;

        foreach (array_filter([$accountKey, $ipKey]) as $key) {
            if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
                $retryAfter = max($retryAfter, RateLimiter::availableIn($key));
            }
        }

        return $retryAfter;
    }

    /**
     * Record a failed login attempt on both account and IP keys.
     * When the failure threshold (5 attempts) is reached, locks out for a full
     * 10 minutes (600 seconds) starting immediately and returns the lockout seconds.
     */
    private function recordFailedLoginAttempt(
        string $accountKey,
        string $ipKey,
        int $maxAttempts,
        int $lockoutSeconds
    ): int {
        RateLimiter::hit($accountKey, $lockoutSeconds);
        RateLimiter::hit($ipKey, $lockoutSeconds);

        $locked = false;
        foreach ([$accountKey, $ipKey] as $key) {
            if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
                $locked = true;
                // Ensure the full lockout duration (10 minutes) starts from the 5th failed attempt
                RateLimiter::clear($key);
                for ($i = 0; $i < $maxAttempts; $i++) {
                    RateLimiter::hit($key, $lockoutSeconds);
                }
            }
        }

        if (!$locked) {
            return 0;
        }

        return max($lockoutSeconds, $this->getLoginLockoutRetryAfter($accountKey, $ipKey, $maxAttempts));
    }

    /**
     * Build a standardized HTTP 429 lockout response for failed login brute-force attempts.
     */
    private function loginLockoutResponse(bool $isApi, int $retryAfterSeconds, int $maxAttempts)
    {
        $retryAfter = max(1, $retryAfterSeconds);
        $waitLabel = ApiFloodProtection::formatWaitDuration($retryAfter);
        $message = "Too many failed login attempts. Please try again in {$waitLabel}.";

        if ($isApi) {
            return response()->json([
                'success'             => false,
                'code'                => 'LOGIN_RATE_LIMITED',
                'message'             => $message,
                'retry_after'         => $retryAfter,
                'retry_after_minutes' => (int) ceil($retryAfter / 60),
            ], 429)->withHeaders([
                'Retry-After'           => $retryAfter,
                'X-RateLimit-Limit'     => $maxAttempts,
                'X-RateLimit-Remaining' => 0,
            ]);
        }

        throw ValidationException::withMessages([
            'login' => $message,
        ]);
    }

    public function showRegisterForm()
    {
        return view('auth.register');
    }

    public function register(Request $request)
    {
        // Normalize email and username to lowercase before validation so duplicate
        // detection and database persistence remain strictly case-insensitive.
        if ($request->has('email')) {
            $request->merge(['email' => strtolower(trim((string) $request->email))]);
        }
        if ($request->has('username')) {
            $request->merge(['username' => strtolower(trim((string) $request->username))]);
        }

        $logoRule = 'nullable';
        if ($request->hasFile('logo')) {
            $logoRule = 'file|mimes:jpeg,png,jpg,gif,svg,webp|max:2048';
        } elseif ($request->filled('logo') && is_string($request->logo)) {
            $logoRule = ['string', 'regex:/^data:image\/(jpeg|png|jpg|gif|svg\+xml|webp);base64,/i'];
        }

        $request->validate([
            'name'          => 'required|string|max:255',
            'email'         => 'required|string|email|max:255|unique:users,email',
            'username'      => 'required|string|min:3|max:30|regex:/^[a-zA-Z0-9_]+$/|unique:users,username',
            'password'      => ['required', 'confirmed', Password::min(8)->mixedCase()->numbers()->symbols()],
            'business_name' => 'required|string|max:255',
            'phone'         => 'nullable|string|max:20',
            'address'       => 'nullable|string',
            'logo'          => $logoRule,
        ], [
            'email.unique'    => 'This email address is already registered to another user. Please use a different email.',
            'username.unique' => 'This username is already taken by another user. Please choose a different username.',
        ]);

        // Case-insensitive guard across all tenants (covers binary/case-sensitive DB collations)
        $normalizedEmail = strtolower(trim((string) $request->email));
        $normalizedUsername = strtolower(trim((string) $request->username));

        if (User::withoutGlobalScopes()->whereRaw('LOWER(email) = ?', [$normalizedEmail])->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'This email address is already registered to another user. Please use a different email.',
                'errors'  => ['email' => ['This email address is already registered to another user. Please use a different email.']],
            ], 422);
        }

        if (User::withoutGlobalScopes()->whereRaw('LOWER(username) = ?', [$normalizedUsername])->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'This username is already taken by another user. Please choose a different username.',
                'errors'  => ['username' => ['This username is already taken by another user. Please choose a different username.']],
            ], 422);
        }

        $logoPath = null;
        $logoData = null;
        if ($request->hasFile('logo') && $request->file('logo')->isValid()) {
            $uploadedLogo = $request->file('logo');
            $logoPath = $uploadedLogo->store('logos', 'public');
            $rawBytes = @file_get_contents($uploadedLogo->getRealPath());
            if ($rawBytes !== false && strlen($rawBytes) > 0 && strlen($rawBytes) <= 2 * 1024 * 1024) {
                $mime = $uploadedLogo->getMimeType() ?: 'image/png';
                $logoData = 'data:' . $mime . ';base64,' . base64_encode($rawBytes);
            }
        } elseif ($request->filled('logo') && is_string($request->logo)) {
            $allowedExtensions = [
                'jpeg'    => 'jpg',
                'jpg'     => 'jpg',
                'png'     => 'png',
                'gif'     => 'gif',
                'webp'    => 'webp',
                'svg+xml' => 'svg',
                'svg'     => 'svg',
            ];

            if (preg_match('/^data:image\/([a-zA-Z0-9\+\-\.]+);base64,/', $request->logo, $matches)) {
                $subtype = strtolower($matches[1]);
                if (isset($allowedExtensions[$subtype])) {
                    $ext = $allowedExtensions[$subtype];
                    $base64Data = substr($request->logo, strpos($request->logo, ',') + 1);
                    $decoded = base64_decode($base64Data, true);

                    // Verify valid decoded binary data within 2MB limit
                    if ($decoded === false || strlen($decoded) === 0 || strlen($decoded) > 2 * 1024 * 1024) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Logo image must not exceed 2MB.',
                            'errors'  => ['logo' => ['Logo image must not exceed 2MB.']],
                        ], 422);
                    }

                    $fileName = 'logos/' . \Illuminate\Support\Str::random(40) . '.' . $ext;
                    \Illuminate\Support\Facades\Storage::disk('public')->put($fileName, $decoded);
                    $logoPath = $fileName;
                    $logoData = $request->logo;
                }
            }
        }

        // Check if this email already completed a NexumPay subscription payment
        $paidSub = null;
        try {
            $paidSub = \Illuminate\Support\Facades\Cache::get('nexumpay_paid_sub_' . strtolower(trim($request->email)));
            if (!$paidSub) {
                $paidTx = \App\Models\NexumPayTransaction::where('customer_email', $request->email)
                    ->where('status', 'SUCCESSFUL')
                    ->latest()
                    ->first();
                if ($paidTx) {
                    $days = \App\Models\Tenant::durationDaysForCycle($paidTx->billing_cycle);
                    $paidSub = [
                        'subscription_plan'       => $paidTx->plan_id,
                        'subscription_status'     => 'active',
                        'subscription_expires_at' => now()->addDays($days),
                    ];
                }
            }
        } catch (\Exception $e) {
            // Ignore if table/columns not migrated yet
        }

        // Guard against an existing tenant row with the same email (e.g. orphaned tenant after manual user cleanup)
        $existingTenant = Tenant::whereRaw('LOWER(email) = ?', [$normalizedEmail])->first();
        if ($existingTenant) {
            $hasUsers = User::withoutGlobalScopes()->where('tenant_id', $existingTenant->id)->exists();
            if ($hasUsers) {
                return response()->json([
                    'success' => false,
                    'message' => 'This email address is already registered to another business. Please use a different email.',
                    'errors'  => ['email' => ['This email address is already registered to another business. Please use a different email.']],
                ], 422);
            }
            $existingTenant->delete();
        }

        $tenantAttributes = [
            'name'      => $request->business_name,
            'email'     => $request->email,
            'phone'     => $request->phone,
            'address'   => $request->address,
            'logo_path' => $logoPath,
        ];
        if (\Illuminate\Support\Facades\Schema::hasColumn('tenants', 'logo_data')) {
            $tenantAttributes['logo_data'] = $logoData;
        }

        if ($paidSub) {
            $planDef = \App\Services\SubscriptionService::getPlanDefinition($paidSub['subscription_plan']);
            $tenantAttributes['subscription_plan']       = $paidSub['subscription_plan'];
            $tenantAttributes['subscription_status']     = 'active';
            $tenantAttributes['subscription_expires_at'] = $paidSub['subscription_expires_at'];
            if ($planDef && !empty($planDef['modules'])) {
                $tenantAttributes['enabled_modules'] = $planDef['modules'];
            }
        } elseif ($request->filled('subscription_plan')) {
            $planSlug = \App\Services\SubscriptionService::slugForPlan($request->subscription_plan)
                ?: strtolower(trim((string) $request->subscription_plan));
            $planDef  = \App\Services\SubscriptionService::getPlanDefinition($planSlug);

            // Trial tier is unified with the 30-day Free tier
            if (in_array($planSlug, ['free', 'trial', 'free_trial'], true)) {
                $freeDef = \App\Services\SubscriptionService::PLANS['Free'];
                $tenantAttributes['subscription_plan']       = 'free';
                $tenantAttributes['subscription_status']     = 'trial';
                $tenantAttributes['subscription_expires_at'] = now()->addDays(Tenant::MONTHLY_DAYS);
                $tenantAttributes['enabled_modules']         = $freeDef['modules'];
            } else {
                $tenantAttributes['subscription_plan']       = $planSlug;
                $tenantAttributes['subscription_status']     = 'pending';
                $tenantAttributes['subscription_expires_at'] = null;
                if ($planDef && !empty($planDef['modules'])) {
                    $tenantAttributes['enabled_modules'] = $planDef['modules'];
                }
            }
        } else {
            // First-time registering users automatically start on the 30-day Free tier with all features enabled
            $freeDef = \App\Services\SubscriptionService::PLANS['Free'];
            $tenantAttributes['subscription_plan']       = 'free';
            $tenantAttributes['subscription_status']     = 'trial';
            $tenantAttributes['subscription_expires_at'] = now()->addDays(Tenant::MONTHLY_DAYS);
            $tenantAttributes['enabled_modules']         = $freeDef['modules'];
        }

        // Only include optional columns that exist on the current tenants table so subscription fields are never stripped
        foreach (['enabled_modules', 'subscription_plan', 'subscription_status', 'subscription_expires_at'] as $optionalCol) {
            if (array_key_exists($optionalCol, $tenantAttributes) && !\Illuminate\Support\Facades\Schema::hasColumn('tenants', $optionalCol)) {
                unset($tenantAttributes[$optionalCol]);
            }
        }

        $tenant = \App\Models\Tenant::create($tenantAttributes);

        try {
            if (!empty($tenant->subscription_plan) || in_array(strtolower((string) $tenant->subscription_status), ['active', 'trial', 'trialing'], true)) {
                app(\App\Services\SubscriptionService::class)->syncFromTenant(
                    $tenant,
                    $paidSub['billing_cycle'] ?? 'monthly',
                    'Subscribed during business registration'
                );
            }
        } catch (\Throwable $e) {
            // Do not fail registration if subscription tables are not migrated yet
        }

        $user = User::create([
            'tenant_id' => $tenant->id,
            'name'      => $request->name,
            'email'     => $request->email,
            'username'  => $request->username,
            'password'  => Hash::make($request->password),
        ]);

        // Assign the default 'owner' role
        $ownerRole = \App\Models\Role::where('name', 'owner')->whereNull('tenant_id')->first();
        if ($ownerRole) {
            $user->roles()->attach($ownerRole->id);
        }
        
        $user->load('roles', 'tenant');
        $token = $user->createToken('api-token')->plainTextToken;

        return response()->json([
            'success' => true,
            'user' => $user,
            'token' => $token,
            'message' => 'Registration successful.',
        ], 201);
    }

    public function logout(Request $request)
    {
        if ($request->wantsJson() || $request->isJson() || $request->expectsJson()) {
            $request->user('sanctum')?->currentAccessToken()->delete();
            return response()->json(['success' => true, 'message' => 'Logged out successfully.']);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect('/');
    }

    /**
     * Resolve a business owner account and its tenant by email address.
     *
     * @return array{0: ?User, 1: ?Tenant, 2: ?string, 3: int}
     */
    private function resolveOwnerByEmail(string $rawEmail): array
    {
        $email = strtolower(trim($rawEmail));

        $user = User::withoutGlobalScopes()
            ->where('email', $email)
            ->first();

        if (!$user) {
            $tenantByEmail = Tenant::where('email', $email)->first();
            if ($tenantByEmail) {
                $user = User::withoutGlobalScopes()
                    ->where('tenant_id', $tenantByEmail->id)
                    ->whereHas('roles', fn ($q) => $q->where('name', 'owner'))
                    ->first()
                    ?? User::withoutGlobalScopes()
                        ->where('tenant_id', $tenantByEmail->id)
                        ->whereNull('created_by')
                        ->orderBy('id')
                        ->first();
            }
        }

        if (!$user) {
            return [null, null, 'We could not find a business owner account with that email address.', 404];
        }

        $isOwner = $user->hasRole('owner') || (!$user->roles()->exists() && $user->created_by === null);
        if (!$isOwner) {
            return [
                null,
                null,
                'Password reset via email OTP is only available for business owner accounts. Please ask your business owner to reset your password.',
                403,
            ];
        }

        $tenant = Tenant::find($user->tenant_id);
        if (!$tenant) {
            return [null, null, 'Business account not found.', 404];
        }

        return [$user, $tenant, null, 200];
    }

    /**
     * Step 1: Send a 6-digit password reset OTP to the business owner's email.
     * POST /api/forgot-password/send-otp
     */
    public function sendForgotPasswordOtp(Request $request)
    {
        $request->validate([
            'email' => 'required|string|email|max:255',
        ]);

        $normalizedEmail = strtolower(trim($request->email));
        $rateKey = 'forgot-otp-send:' . $request->ip() . ':' . $normalizedEmail;

        if (RateLimiter::tooManyAttempts($rateKey, 5)) {
            $seconds = RateLimiter::availableIn($rateKey);
            return response()->json([
                'success' => false,
                'message' => "Too many OTP requests. Please try again in {$seconds} seconds.",
            ], 429);
        }

        [$user, $tenant, $errorMessage, $status] = $this->resolveOwnerByEmail($normalizedEmail);
        if (!$user || !$tenant) {
            RateLimiter::hit($rateKey, 60);
            return response()->json([
                'success' => false,
                'message' => $errorMessage,
            ], $status);
        }

        // Remove any previous unused OTPs for THIS tenant's owner only (strict tenant isolation)
        PasswordResetOtp::where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->whereNull('used_at')
            ->delete();

        // Generate a 6-digit OTP that does not collide with any active OTP on another tenant
        $activeOtherOtps = PasswordResetOtp::where('tenant_id', '!=', $tenant->id)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->get();

        $genAttempts = 0;
        do {
            $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $collision = false;
            foreach ($activeOtherOtps as $other) {
                if ($other->matchesOtpForTenant((int) $other->tenant_id, (int) $other->user_id, $otp)) {
                    $collision = true;
                    break;
                }
            }
            $genAttempts++;
        } while ($collision && $genAttempts < 10);

        $otpRecord = PasswordResetOtp::create([
            'tenant_id'  => $tenant->id,
            'user_id'    => $user->id,
            'email'      => $normalizedEmail,
            'otp_hash'   => PasswordResetOtp::hashForTenant((int) $tenant->id, (int) $user->id, $otp),
            'attempts'   => 0,
            'expires_at' => now()->addMinutes(10),
        ]);

        RateLimiter::hit($rateKey, 60);

        try {
            SendPasswordResetOtpJob::dispatch(
                (int) $tenant->id,
                (int) $user->id,
                $normalizedEmail,
                $otp,
                (string) $user->name,
                (string) $tenant->name,
                10,
                (int) $otpRecord->id
            );
        } catch (\Exception $e) {
            Log::error('Failed to queue/send password reset OTP email: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Could not send the OTP email. Please check your mail configuration and try again.',
            ], 500);
        }

        return response()->json([
            'success'   => true,
            'queued'    => true,
            'message'   => 'A 6-digit OTP has been sent to your email address.',
            'tenant_id' => $tenant->id,
        ]);
    }

    /**
     * Step 2: Verify the 6-digit OTP for the owner's tenant before unlocking the new password form.
     * POST /api/forgot-password/verify-otp
     */
    public function verifyForgotPasswordOtp(Request $request)
    {
        $request->validate([
            'email'     => 'required|string|email|max:255',
            'otp'       => 'required|string|size:6',
            'tenant_id' => 'nullable|integer',
        ]);

        $normalizedEmail = strtolower(trim($request->email));
        $otpInput = trim($request->otp);

        [$user, $tenant, $errorMessage, $status] = $this->resolveOwnerByEmail($normalizedEmail);
        if (!$user || !$tenant) {
            return response()->json([
                'success' => false,
                'message' => $errorMessage,
            ], $status);
        }

        // Enforce tenant data isolation if tenant_id is supplied
        if ($request->filled('tenant_id') && (int) $request->input('tenant_id') !== (int) $tenant->id) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid OTP code for this business account.',
            ], 403);
        }

        $otpRecord = PasswordResetOtp::where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->where('email', $normalizedEmail)
            ->whereNull('used_at')
            ->latest('id')
            ->first();

        if (!$otpRecord || $otpRecord->isExpired()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired OTP code. Please request a new OTP.',
            ], 422);
        }

        if ($otpRecord->attempts >= 5) {
            return response()->json([
                'success' => false,
                'message' => 'Too many incorrect OTP attempts. Please request a new OTP.',
            ], 429);
        }

        if (!$otpRecord->matchesOtpForTenant((int) $tenant->id, (int) $user->id, $otpInput)) {
            $otpRecord->increment('attempts');
            return response()->json([
                'success' => false,
                'message' => 'The OTP entered is incorrect. Please check your email and try again.',
            ], 422);
        }

        $resetToken = Str::random(64);
        $otpRecord->update([
            'verified_at'      => now(),
            'reset_token_hash' => PasswordResetOtp::hashForTenant((int) $tenant->id, (int) $user->id, $resetToken),
        ]);

        return response()->json([
            'success'     => true,
            'message'     => 'OTP verified successfully. Please enter your new password.',
            'reset_token' => $resetToken,
            'tenant_id'   => $tenant->id,
        ]);
    }

    /**
     * Step 3: Reset the business owner's password after a verified tenant-isolated OTP.
     * POST /api/forgot-password/reset-password
     */
    public function resetForgotPassword(Request $request)
    {
        $request->validate([
            'email'       => 'required|string|email|max:255',
            'otp'         => 'required|string|size:6',
            'reset_token' => 'nullable|string',
            'tenant_id'   => 'nullable|integer',
            'password'    => 'required|string|min:8|confirmed',
        ]);

        $normalizedEmail = strtolower(trim($request->email));
        $otpInput = trim($request->otp);

        [$user, $tenant, $errorMessage, $status] = $this->resolveOwnerByEmail($normalizedEmail);
        if (!$user || !$tenant) {
            return response()->json([
                'success' => false,
                'message' => $errorMessage,
            ], $status);
        }

        // Enforce tenant data isolation if tenant_id is supplied
        if ($request->filled('tenant_id') && (int) $request->input('tenant_id') !== (int) $tenant->id) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid OTP code for this business account.',
            ], 403);
        }

        $otpRecord = PasswordResetOtp::where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->where('email', $normalizedEmail)
            ->whereNull('used_at')
            ->latest('id')
            ->first();

        if (!$otpRecord || $otpRecord->isExpired()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired OTP code. Please request a new OTP.',
            ], 422);
        }

        if ($otpRecord->attempts >= 5) {
            return response()->json([
                'success' => false,
                'message' => 'Too many incorrect OTP attempts. Please request a new OTP.',
            ], 429);
        }

        if (!$otpRecord->isVerified()) {
            return response()->json([
                'success' => false,
                'message' => 'You must verify your OTP before setting a new password.',
            ], 403);
        }

        if (!$otpRecord->matchesOtpForTenant((int) $tenant->id, (int) $user->id, $otpInput)) {
            $otpRecord->increment('attempts');
            return response()->json([
                'success' => false,
                'message' => 'The OTP entered is incorrect.',
            ], 422);
        }

        if ($request->filled('reset_token') && !$otpRecord->matchesResetTokenForTenant((int) $tenant->id, (int) $user->id, (string) $request->input('reset_token'))) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid password reset token for this business account.',
            ], 403);
        }

        // Update password strictly scoped to both user_id and tenant_id
        User::withoutGlobalScopes()
            ->where('id', $user->id)
            ->where('tenant_id', $tenant->id)
            ->update([
                'password' => Hash::make($request->password),
            ]);

        $otpRecord->update([
            'used_at' => now(),
        ]);

        // Revoke any existing sessions/tokens for this user
        $user->tokens()->delete();

        return response()->json([
            'success' => true,
            'message' => 'Password reset successfully. You can now sign in with your new password.',
        ]);
    }
}
