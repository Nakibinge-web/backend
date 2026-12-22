<?php

namespace App\Http\Middleware;

use App\Services\SubscriptionService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CheckModuleAccess
{
    /**
     * Usage: middleware('module:ai') or middleware('module:invoices,quotations')
     * Blocks access when the tenant's active subscription package does not include the module.
     * Users with the 'developer' role bypass all package module restrictions.
     */
    public function handle(Request $request, Closure $next, string ...$modules)
    {
        $user = Auth::user();

        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        if ($user->hasRole('developer')) {
            return $next($request);
        }

        $tenant = app()->has('current_tenant') ? app('current_tenant') : $user->tenant;
        if (!$tenant) {
            return $next($request);
        }

        foreach ($modules as $moduleKey) {
            if (SubscriptionService::isModuleAllowedForTenant($tenant, $moduleKey)) {
                return $next($request);
            }
        }

        return response()->json([
            'success' => false,
            'code'    => 'MODULE_NOT_IN_PLAN',
            'message' => 'This feature is not included in your current subscription package. Please upgrade to unlock it.',
            'module'  => $modules[0] ?? null,
        ], 403);
    }
}
