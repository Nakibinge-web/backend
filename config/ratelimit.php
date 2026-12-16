<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Login Brute-Force Protection
    |--------------------------------------------------------------------------
    |
    | After `login_max_attempts` consecutive failed login attempts, the user
    | is locked out for `login_lockout_seconds` (default: 5 failures -> 10 min).
    | `login_burst_per_minute` guards against malformed/validation request floods.
    |
    */
    'login_max_attempts'     => (int) env('RATE_LIMIT_LOGIN_MAX_ATTEMPTS', 5),
    'login_lockout_seconds'  => (int) env('RATE_LIMIT_LOGIN_LOCKOUT_SECONDS', 600),
    'login_burst_per_minute' => (int) env('RATE_LIMIT_LOGIN_BURST_PER_MINUTE', 20),

    /*
    |--------------------------------------------------------------------------
    | Global API Flood Ceiling (per IP, before auth/database queries)
    |--------------------------------------------------------------------------
    */
    'global_per_minute' => (int) env('RATE_LIMIT_GLOBAL_PER_MINUTE', 300),

    /*
    |--------------------------------------------------------------------------
    | Authenticated & General API Tiers
    |--------------------------------------------------------------------------
    */
    'api_per_minute'        => (int) env('RATE_LIMIT_API_PER_MINUTE', 120),
    'api_guest_per_minute'  => (int) env('RATE_LIMIT_API_GUEST_PER_MINUTE', 60),
    'api_writes_per_minute' => (int) env('RATE_LIMIT_API_WRITES_PER_MINUTE', 30),
    'exports_per_minute'    => (int) env('RATE_LIMIT_EXPORTS_PER_MINUTE', 15),
    'ai_per_minute'         => (int) env('RATE_LIMIT_AI_PER_MINUTE', 20),
    'developer_per_minute'  => (int) env('RATE_LIMIT_DEVELOPER_PER_MINUTE', 120),

    /*
    |--------------------------------------------------------------------------
    | Public Auth, Contact, Payments & Media Endpoints
    |--------------------------------------------------------------------------
    */
    'register_max_attempts'       => (int) env('RATE_LIMIT_REGISTER_MAX_ATTEMPTS', 10),
    'register_decay_minutes'      => (int) env('RATE_LIMIT_REGISTER_DECAY_MINUTES', 10),
    'otp_per_minute'              => (int) env('RATE_LIMIT_OTP_PER_MINUTE', 10),
    'contact_max_attempts'        => (int) env('RATE_LIMIT_CONTACT_MAX_ATTEMPTS', 10),
    'contact_decay_minutes'       => (int) env('RATE_LIMIT_CONTACT_DECAY_MINUTES', 10),
    'payments_init_per_minute'    => (int) env('RATE_LIMIT_PAYMENTS_INIT_PER_MINUTE', 10),
    'payments_status_per_minute'  => (int) env('RATE_LIMIT_PAYMENTS_STATUS_PER_MINUTE', 60),
    'payments_webhook_per_minute' => (int) env('RATE_LIMIT_PAYMENTS_WEBHOOK_PER_MINUTE', 120),
    'media_per_minute'            => (int) env('RATE_LIMIT_MEDIA_PER_MINUTE', 120),
];
