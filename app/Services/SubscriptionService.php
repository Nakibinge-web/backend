<?php

namespace App\Services;

use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\SubscriptionHistory;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class SubscriptionService
{
    public const PLANS = [
        'Free' => [
            'name'         => 'Free',
            'slug'         => 'free',
            'max_users'    => null,
            'max_products' => 500,
            'price'        => 0.00,
            'annual_price' => 0.00,
            'currency'     => 'UGX',
            'modules'      => [
                'pos' => true, 'products' => true, 'categories' => true, 'suppliers' => true,
                'customers' => true, 'sales' => true, 'invoices' => true, 'quotations' => true,
                'purchases' => true, 'stock-movements' => true, 'reports' => true, 'ai' => true,
            ],
        ],
        'Trial' => [
            'name'         => 'Free',
            'slug'         => 'free',
            'max_users'    => null,
            'max_products' => 500,
            'price'        => 0.00,
            'annual_price' => 0.00,
            'currency'     => 'UGX',
            'modules'      => [
                'pos' => true, 'products' => true, 'categories' => true, 'suppliers' => true,
                'customers' => true, 'sales' => true, 'invoices' => true, 'quotations' => true,
                'purchases' => true, 'stock-movements' => true, 'reports' => true, 'ai' => true,
            ],
        ],
        'Business' => [
            'name'         => 'Business',
            'slug'         => 'business',
            'max_users'    => 10,
            'max_products' => 500,
            'price'        => 30000.00,
            'annual_price' => 300000.00,
            'currency'     => 'UGX',
            'modules'      => [
                'pos' => true, 'products' => true, 'categories' => true, 'suppliers' => false,
                'customers' => false, 'sales' => true, 'invoices' => false, 'quotations' => false,
                'purchases' => true, 'stock-movements' => true, 'reports' => true, 'ai' => false,
            ],
        ],
        'Business Plus' => [
            'name'         => 'Business Plus',
            'slug'         => 'business_plus',
            'max_users'    => 20,
            'max_products' => 1000,
            'price'        => 50000.00,
            'annual_price' => 500000.00,
            'currency'     => 'UGX',
            'modules'      => [
                'pos' => true, 'products' => true, 'categories' => true, 'suppliers' => true,
                'customers' => true, 'sales' => true, 'invoices' => true, 'quotations' => true,
                'purchases' => true, 'stock-movements' => true, 'reports' => true, 'ai' => false,
            ],
        ],
        'Business Max' => [
            'name'         => 'Business Max',
            'slug'         => 'business_max',
            'max_users'    => null,
            'max_products' => null,
            'price'        => 100000.00,
            'annual_price' => 1000000.00,
            'currency'     => 'UGX',
            'modules'      => [
                'pos' => true, 'products' => true, 'categories' => true, 'suppliers' => true,
                'customers' => true, 'sales' => true, 'invoices' => true, 'quotations' => true,
                'purchases' => true, 'stock-movements' => true, 'reports' => true, 'ai' => true,
            ],
        ],
        'Professional' => [
            'name'         => 'Professional',
            'slug'         => 'professional',
            'max_users'    => 10,
            'max_products' => 2500,
            'price'        => 120000.00,
            'annual_price' => 1200000.00,
            'currency'     => 'UGX',
            'modules'      => [
                'pos' => true, 'products' => true, 'categories' => true, 'suppliers' => true,
                'customers' => true, 'sales' => true, 'invoices' => true, 'quotations' => true,
                'purchases' => true, 'stock-movements' => true, 'reports' => true, 'ai' => false,
            ],
        ],
        'Enterprise' => [
            'name'         => 'Enterprise',
            'slug'         => 'enterprise',
            'max_users'    => 100,
            'max_products' => 50000,
            'price'        => 300000.00,
            'annual_price' => 3000000.00,
            'currency'     => 'UGX',
            'modules'      => [
                'pos' => true, 'products' => true, 'categories' => true, 'suppliers' => true,
                'customers' => true, 'sales' => true, 'invoices' => true, 'quotations' => true,
                'purchases' => true, 'stock-movements' => true, 'reports' => true, 'ai' => true,
            ],
        ],
    ];

    public const CORE_PLANS = ['Free', 'Business', 'Business Plus', 'Business Max'];

    public const ALWAYS_ENABLED_MODULES = [
        'overview',
        'users',
        'modules',
        'settings',
    ];

    public static function resolvePlanKey(?string $rawPlan): ?string
    {
        $clean = strtolower(trim((string) $rawPlan));
        if ($clean === '') {
            return null;
        }

        $clean = preg_replace('/\s+plan$/', '', $clean);
        $normalized = str_replace(['_', '-'], ' ', $clean);
        $normalized = preg_replace('/\s+/', ' ', trim($normalized));

        if (in_array($normalized, ['free', 'trial', 'free trial', 'trialing'], true)) {
            return 'Free';
        }

        if (in_array($normalized, ['starter', 'business'], true)) {
            return 'Business';
        }

        if (in_array($normalized, ['b+', 'business+', 'business plus', 'business plus (b+)'], true)) {
            return 'Business Plus';
        }

        if (in_array($normalized, ['bmax', 'b max', 'business max', 'business max (bmax)'], true)) {
            return 'Business Max';
        }

        foreach (self::PLANS as $key => $def) {
            if (strtolower($key) === $normalized || strtolower($def['slug'] ?? '') === $clean) {
                return $key;
            }
        }

        return ucfirst($clean);
    }

    /**
     * Resolve any raw plan string (including null/empty/legacy names) into one of the
     * 4 canonical platform plans: Free, Business, Business Plus, or Business Max.
     */
    public static function normalizeToCorePlan(?string $rawPlan): string
    {
        $resolved = self::resolvePlanKey($rawPlan);
        if (!$resolved) {
            return 'Free';
        }

        return match ($resolved) {
            'Free', 'Trial'                   => 'Free',
            'Starter', 'Business'             => 'Business',
            'Business Plus', 'Professional'   => 'Business Plus',
            'Business Max', 'Enterprise'      => 'Business Max',
            default                           => 'Free',
        };
    }

    public static function slugForPlan(?string $planKey): ?string
    {
        $resolved = self::resolvePlanKey($planKey);
        if (!$resolved) {
            return null;
        }

        return self::PLANS[$resolved]['slug'] ?? strtolower(str_replace(' ', '_', $resolved));
    }

    public static function getPlanDefinition(?string $rawPlan): ?array
    {
        $key = self::resolvePlanKey($rawPlan);
        if (!$key || !isset(self::PLANS[$key])) {
            return null;
        }

        return self::PLANS[$key];
    }

    public static function clampModulesToPlan(?string $rawPlan, array $modules): array
    {
        $planDef = self::getPlanDefinition($rawPlan);
        if (!$planDef || empty($planDef['modules'])) {
            return $modules;
        }

        foreach ($planDef['modules'] as $modKey => $allowedByPlan) {
            if (!$allowedByPlan) {
                $modules[$modKey] = false;
            }
        }

        return $modules;
    }

    public static function getPlanLimitsForTenant(Tenant $tenant): array
    {
        $planKey = self::resolvePlanKey($tenant->subscription_plan);
        $planDef = $planKey && isset(self::PLANS[$planKey]) ? self::PLANS[$planKey] : null;

        return [
            'plan_key'              => $planDef ? $planDef['slug'] : ($tenant->subscription_plan ?: null),
            'plan_name'             => $planKey,
            'max_products'          => $planDef ? $planDef['max_products'] : null,
            'max_users'             => $planDef ? $planDef['max_users'] : null,
            'allowed_modules'       => $planDef['modules'] ?? Tenant::DEFAULT_MODULES,
            'product_limit_message' => $planKey ? self::productLimitMessage($planKey, $planDef['max_products'] ?? null) : null,
        ];
    }

    public static function productLimitMessage(?string $planKey, ?int $maxProducts): string
    {
        $resolved = self::resolvePlanKey($planKey);
        if ($resolved === 'Free') {
            return 'Free version only accepts 500 products, upgrade to add more products';
        }
        if ($resolved === 'Business') {
            return 'Business package only accepts 500 products, upgrade to add more products';
        }
        if ($resolved === 'Business Plus') {
            return 'Business Plus package only accepts 1000 products, upgrade to add more products';
        }

        $limit = $maxProducts ?? 0;
        return "{$resolved} package only accepts {$limit} products, upgrade to add more products";
    }

    public static function isModuleAllowedForTenant(Tenant $tenant, string $moduleKey): bool
    {
        if (in_array($moduleKey, self::ALWAYS_ENABLED_MODULES, true)) {
            return true;
        }

        $planDef = self::getPlanDefinition($tenant->subscription_plan);
        if ($planDef && array_key_exists($moduleKey, $planDef['modules']) && !$planDef['modules'][$moduleKey]) {
            return false;
        }

        $modules = $tenant->enabled_modules ?? Tenant::DEFAULT_MODULES;
        return $modules[$moduleKey] ?? true;
    }

    public static function productQuotaViolation(Tenant $tenant, int $incomingCount = 1, ?User $actor = null): ?string
    {
        if ($actor && $actor->hasRole('developer')) {
            return null;
        }

        $planKey = self::resolvePlanKey($tenant->subscription_plan);
        $planDef = $planKey && isset(self::PLANS[$planKey]) ? self::PLANS[$planKey] : null;
        if (!$planDef || $planDef['max_products'] === null) {
            return null;
        }

        $maxProducts = (int) $planDef['max_products'];
        if ($maxProducts <= 0) {
            return null;
        }

        $currentCount = \App\Models\Product::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->count();

        if ($currentCount + $incomingCount > $maxProducts) {
            return self::productLimitMessage($planKey, $maxProducts);
        }

        return null;
    }

    public static function userQuotaViolation(Tenant $tenant, int $incomingCount = 1, ?User $actor = null): ?string
    {
        if ($actor && $actor->hasRole('developer')) {
            return null;
        }

        $planKey = self::resolvePlanKey($tenant->subscription_plan);
        $planDef = $planKey && isset(self::PLANS[$planKey]) ? self::PLANS[$planKey] : null;
        if (!$planDef || $planDef['max_users'] === null) {
            return null;
        }

        $maxUsers = (int) $planDef['max_users'];
        if ($maxUsers <= 0) {
            return null;
        }

        $currentCount = \App\Models\User::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->count();

        if ($currentCount + $incomingCount > $maxUsers) {
            if ($planKey === 'Business') {
                return 'Business package only allows 10 users (1 owner and 9 other users), upgrade to add more users';
            }

            return "{$planKey} package only accepts {$maxUsers} users, upgrade to add more users";
        }

        return null;
    }

    public static function normalizeStatus(?string $rawStatus, $expiresAt = null): string
    {
        $status = strtolower(trim((string) $rawStatus));
        if ($status === 'trial') {
            $status = 'trialing';
        } elseif ($status === 'cancelled') {
            $status = 'canceled';
        }

        if ($status === '' || $status === 'inactive') {
            return 'inactive';
        }

        if ($expiresAt !== null) {
            $exp = $expiresAt instanceof Carbon ? $expiresAt : Carbon::parse($expiresAt);
            if ($exp->isPast() && in_array($status, ['active', 'trialing'], true)) {
                return 'expired';
            }
        }

        return $status;
    }

    /**
     * Get or initialize a default 30-day Free tier subscription for a tenant.
     * Note: Trial tier is unified with the Free tier.
     */
    public function getOrCreateSubscription(Tenant $tenant): TenantSubscription
    {
        $existing = TenantSubscription::where('tenant_id', $tenant->id)->first();
        if ($existing) {
            return $existing;
        }

        return DB::transaction(function () use ($tenant) {
            $plan = self::PLANS['Free'];
            $expiresAt = $tenant->subscription_expires_at ?? now()->addDays(Tenant::MONTHLY_DAYS);

            $sub = TenantSubscription::create([
                'tenant_id'        => $tenant->id,
                'plan_name'        => 'Free',
                'status'           => 'trialing',
                'starts_at'        => now(),
                'expires_at'       => $expiresAt,
                'max_users'        => $plan['max_users'],
                'max_products'     => $plan['max_products'],
                'price'            => $plan['price'],
                'currency'         => $plan['currency'],
                'billing_cycle'    => 'monthly',
                'is_complimentary' => false,
            ]);

            SubscriptionHistory::create([
                'tenant_id'   => $tenant->id,
                'actor_id'    => null,
                'event_type'  => 'created',
                'from_plan'   => null,
                'to_plan'     => 'Free',
                'from_status' => null,
                'to_status'   => 'trialing',
                'reason'      => 'Initial 30-day Free tier provisioning',
                'properties'  => ['expires_at' => $sub->expires_at->toIso8601String()],
                'created_at'  => now(),
            ]);

            AuditLogService::log('subscription.created', "Provisioned 30-day Free tier for tenant {$tenant->name}", [
                'tenant_id'   => $tenant->id,
                'target_type' => TenantSubscription::class,
                'target_id'   => $sub->id,
            ]);

            return $sub;
        });
    }

    /**
     * Extend a tenant's trial by N days within a database transaction.
     */
    public function extendTrial(Tenant $tenant, int $days, ?string $reason = null, ?User $actor = null): TenantSubscription
    {
        if ($days <= 0 || $days > 365) {
            throw new InvalidArgumentException('Extension days must be between 1 and 365.');
        }

        return DB::transaction(function () use ($tenant, $days, $reason, $actor) {
            $sub = $this->getOrCreateSubscription($tenant);

            $oldStatus = $sub->status;
            $oldExpires = $sub->expires_at;

            $baseDate = ($sub->expires_at && $sub->expires_at->isFuture()) ? $sub->expires_at : now();
            $newExpires = $baseDate->copy()->addDays($days);

            $sub->update([
                'status'     => 'trialing',
                'expires_at' => $newExpires,
                'notes'      => $reason ? trim($sub->notes . "\n" . now()->toDateString() . ": {$reason}") : $sub->notes,
            ]);

            $tenant->update([
                'subscription_plan'       => self::slugForPlan((string) $sub->plan_name) ?: strtolower((string) $sub->plan_name),
                'subscription_status'     => 'trial',
                'subscription_expires_at' => $newExpires,
            ]);

            SubscriptionHistory::create([
                'tenant_id'   => $tenant->id,
                'actor_id'    => $actor?->id,
                'event_type'  => 'trial_extended',
                'from_plan'   => $sub->plan_name,
                'to_plan'     => $sub->plan_name,
                'from_status' => $oldStatus,
                'to_status'   => 'trialing',
                'reason'      => $reason ?: "Trial extended by {$days} days",
                'properties'  => [
                    'days_added'     => $days,
                    'old_expires_at' => $oldExpires?->toIso8601String(),
                    'new_expires_at' => $newExpires->toIso8601String(),
                ],
                'created_at'  => now(),
            ]);

            AuditLogService::log('subscription.trial_extended', "Extended trial for tenant {$tenant->name} by {$days} days", [
                'actor_id'    => $actor?->id,
                'tenant_id'   => $tenant->id,
                'target_type' => TenantSubscription::class,
                'target_id'   => $sub->id,
                'properties'  => ['days' => $days, 'new_expires_at' => $newExpires->toIso8601String(), 'reason' => $reason],
            ]);

            return $sub->fresh();
        });
    }

    /**
     * Change a tenant's subscription plan transactionally and sync enabled modules.
     */
    public function changePlan(Tenant $tenant, string $newPlanName, array $options = [], ?string $reason = null, ?User $actor = null): TenantSubscription
    {
        if (strcasecmp($newPlanName, 'Trial') === 0) {
            $newPlanName = 'Free';
        } elseif (strcasecmp($newPlanName, 'Starter') === 0) {
            $newPlanName = 'Business';
        }

        if (!isset(self::PLANS[$newPlanName])) {
            throw new InvalidArgumentException("Invalid plan name: {$newPlanName}. Available: " . implode(', ', array_keys(self::PLANS)));
        }

        return DB::transaction(function () use ($tenant, $newPlanName, $options, $reason, $actor) {
            $sub = $this->getOrCreateSubscription($tenant);
            $planDef = self::PLANS[$newPlanName];

            $oldPlan = $sub->plan_name;
            $oldStatus = $sub->status;

            $status = $options['status'] ?? ($newPlanName === 'Free' ? 'trialing' : 'active');
            $billingCycle = $options['billing_cycle'] ?? $sub->billing_cycle;
            $isComplimentary = $options['is_complimentary'] ?? false;
            $expiresAt = $newPlanName === 'Free'
                ? now()->addDays(Tenant::MONTHLY_DAYS)
                : ($billingCycle === 'yearly' ? now()->addDays(Tenant::ANNUAL_DAYS) : now()->addDays(Tenant::MONTHLY_DAYS));
            $defaultPrice = ($billingCycle === 'yearly' || $billingCycle === 'annual')
                ? ($planDef['annual_price'] ?? $planDef['price'])
                : $planDef['price'];

            $sub->update([
                'plan_name'        => $newPlanName,
                'status'           => $status,
                'starts_at'        => now(),
                'expires_at'       => $expiresAt,
                'max_users'        => array_key_exists('max_users', $options) ? $options['max_users'] : $planDef['max_users'],
                'max_products'     => array_key_exists('max_products', $options) ? $options['max_products'] : $planDef['max_products'],
                'price'            => $isComplimentary ? 0.00 : ($options['price'] ?? $defaultPrice),
                'currency'         => $options['currency'] ?? $planDef['currency'],
                'billing_cycle'    => $billingCycle,
                'is_complimentary' => $isComplimentary,
            ]);

            $tenantUpdates = [
                'subscription_plan'       => self::slugForPlan($newPlanName) ?: strtolower($newPlanName),
                'subscription_status'     => $status === 'trialing' ? 'trial' : $status,
                'subscription_expires_at' => $expiresAt,
            ];

            // Sync tenant modules to match plan entitlements
            if (!empty($planDef['modules'])) {
                $tenantUpdates['enabled_modules'] = $planDef['modules'];
            }

            $tenant->update($tenantUpdates);

            SubscriptionHistory::create([
                'tenant_id'   => $tenant->id,
                'actor_id'    => $actor?->id,
                'event_type'  => 'plan_changed',
                'from_plan'   => $oldPlan,
                'to_plan'     => $newPlanName,
                'from_status' => $oldStatus,
                'to_status'   => $status,
                'reason'      => $reason ?: "Plan changed to {$newPlanName}",
                'properties'  => [
                    'billing_cycle'    => $billingCycle,
                    'is_complimentary' => $isComplimentary,
                    'max_users'        => $sub->max_users,
                    'max_products'     => $sub->max_products,
                ],
                'created_at'  => now(),
            ]);

            AuditLogService::log('subscription.plan_changed', "Changed plan for tenant {$tenant->name} from {$oldPlan} to {$newPlanName}", [
                'actor_id'    => $actor?->id,
                'tenant_id'   => $tenant->id,
                'target_type' => TenantSubscription::class,
                'target_id'   => $sub->id,
                'properties'  => ['from_plan' => $oldPlan, 'to_plan' => $newPlanName, 'reason' => $reason],
            ]);

            return $sub->fresh();
        });
    }

    /**
     * Synchronize a Tenant's package columns (from checkout/registration) into tenant_subscriptions.
     */
    public function syncFromTenant(Tenant $tenant, ?string $billingCycle = null, ?string $reason = null, ?User $actor = null): ?TenantSubscription
    {
        if (!Schema::hasTable('tenant_subscriptions')) {
            return null;
        }

        $existing = $tenant->relationLoaded('subscription')
            ? $tenant->subscription
            : TenantSubscription::where('tenant_id', $tenant->id)->first();

        return $this->syncFromTenantWithContext($tenant, $existing, null, $billingCycle, $reason, $actor);
    }

    /**
     * Internal sync helper that accepts preloaded subscription and payment metadata
     * to avoid N+1 queries during batch synchronization.
     *
     * @param  array{billing_cycle: ?string, amount: ?float}|null  $preloadedPayment
     */
    protected function syncFromTenantWithContext(
        Tenant $tenant,
        ?TenantSubscription $existing,
        ?array $preloadedPayment,
        ?string $billingCycle = null,
        ?string $reason = null,
        ?User $actor = null
    ): ?TenantSubscription {
        $resolvedPlan = self::normalizeToCorePlan($tenant->subscription_plan ?: $existing?->plan_name);
        $planDef = self::PLANS[$resolvedPlan] ?? self::PLANS['Free'];

        $targetExpiresAt = $tenant->subscription_expires_at
            ?? $existing?->expires_at
            ?? $tenant->effectiveSubscriptionExpiresAt()
            ?? now()->addDays(Tenant::MONTHLY_DAYS);

        $normalizedStatus = self::normalizeStatus($tenant->subscription_status, $targetExpiresAt);
        if ($normalizedStatus === 'inactive') {
            $normalizedStatus = $targetExpiresAt->isPast()
                ? 'expired'
                : ($resolvedPlan === 'Free' ? 'trialing' : 'active');
        }

        $inferredPayment = $preloadedPayment ?? $this->inferLatestSuccessfulPayment($tenant);
        $cycle = strtolower(trim((string) ($billingCycle ?: ($inferredPayment['billing_cycle'] ?? null) ?: ($existing?->billing_cycle ?? 'monthly'))));
        if ($cycle === 'annual') {
            $cycle = 'yearly';
        }

        $paidAmount = $inferredPayment['amount'] ?? null;
        $defaultPrice = $cycle === 'yearly'
            ? (float) ($planDef['annual_price'] ?? $planDef['price'] ?? 0)
            : (float) ($planDef['price'] ?? 0);
        $price = $paidAmount !== null ? $paidAmount : $defaultPrice;

        if ($existing) {
            $existingExpiresTs = $existing->expires_at?->getTimestamp();
            $targetExpiresTs = $targetExpiresAt?->getTimestamp();
            $noChange = $existing->plan_name === $resolvedPlan
                && $existing->status === $normalizedStatus
                && $existingExpiresTs === $targetExpiresTs
                && ($billingCycle === null || $existing->billing_cycle === $cycle);

            if ($noChange) {
                return $existing;
            }
        }

        return DB::transaction(function () use ($tenant, $existing, $resolvedPlan, $normalizedStatus, $targetExpiresAt, $planDef, $price, $cycle, $reason, $actor) {
            $oldPlan = $existing?->plan_name;
            $oldStatus = $existing?->status;

            if ($existing) {
                $isPlanChange = strcasecmp((string) $oldPlan, (string) $resolvedPlan) !== 0;
                $existing->update([
                    'plan_name'     => $resolvedPlan,
                    'status'        => $normalizedStatus,
                    'starts_at'     => $isPlanChange ? now() : ($existing->starts_at ?? now()),
                    'expires_at'    => $targetExpiresAt,
                    'max_users'     => $planDef['max_users'],
                    'max_products'  => $planDef['max_products'],
                    'price'         => $price,
                    'currency'      => $planDef['currency'],
                    'billing_cycle' => $cycle,
                ]);
                $sub = $existing->fresh();
                $eventType = $isPlanChange ? 'plan_changed' : 'renewed';
            } else {
                $sub = TenantSubscription::create([
                    'tenant_id'        => $tenant->id,
                    'plan_name'        => $resolvedPlan,
                    'status'           => $normalizedStatus,
                    'starts_at'        => $tenant->created_at ?? now(),
                    'expires_at'       => $targetExpiresAt,
                    'max_users'        => $planDef['max_users'],
                    'max_products'     => $planDef['max_products'],
                    'price'            => $price,
                    'currency'         => $planDef['currency'],
                    'billing_cycle'    => $cycle,
                    'is_complimentary' => false,
                ]);
                $eventType = 'created';
            }

            if (Schema::hasTable('subscription_history')) {
                SubscriptionHistory::create([
                    'tenant_id'   => $tenant->id,
                    'actor_id'    => $actor?->id,
                    'event_type'  => $eventType,
                    'from_plan'   => $oldPlan,
                    'to_plan'     => $resolvedPlan,
                    'from_status' => $oldStatus,
                    'to_status'   => $normalizedStatus,
                    'reason'      => $reason ?: "Synced tenant subscription ({$resolvedPlan})",
                    'properties'  => [
                        'billing_cycle' => $cycle,
                        'expires_at'    => $targetExpiresAt?->toIso8601String(),
                    ],
                    'created_at'  => now(),
                ]);
            }

            return $sub;
        });
    }

    /**
     * Backfill or synchronize only tenants that are missing or out-of-sync with their
     * tenant_subscriptions record (1 indexed query when already synchronized, and batched
     * payment lookups when backfill is needed).
     */
    public function syncMissingFromTenants(): void
    {
        if (!Schema::hasTable('tenant_subscriptions')) {
            return;
        }

        $now = now();

        $tenants = Tenant::query()
            ->with('subscription')
            ->where(function ($q) use ($now) {
                $q->whereDoesntHave('subscription')
                    ->orWhereNull('subscription_plan')
                    ->orWhere('subscription_plan', '')
                    ->orWhereRaw('LOWER(subscription_plan) IN (?, ?)', ['trial', 'starter'])
                    ->orWhereNull('subscription_status')
                    ->orWhere('subscription_status', '')
                    ->orWhereRaw('LOWER(subscription_status) = ?', ['inactive'])
                    ->orWhereNull('subscription_expires_at')
                    ->orWhereHas('subscription', function ($sq) use ($now) {
                        $sq->whereNull('expires_at')
                            ->orWhereRaw('LOWER(plan_name) NOT IN (?, ?, ?, ?)', ['free', 'business', 'business plus', 'business max'])
                            ->orWhereColumn('tenant_subscriptions.expires_at', '!=', 'tenants.subscription_expires_at')
                            ->orWhereRaw("LOWER(REPLACE(COALESCE(tenants.subscription_plan, ''), '_', ' ')) != LOWER(COALESCE(tenant_subscriptions.plan_name, ''))")
                            ->orWhere(function ($expQ) use ($now) {
                                $expQ->whereNotNull('tenant_subscriptions.expires_at')
                                    ->where('tenant_subscriptions.expires_at', '<=', $now)
                                    ->where('tenant_subscriptions.status', '!=', 'expired');
                            })
                            ->orWhereRaw("LOWER(COALESCE(tenants.subscription_status, '')) != LOWER(COALESCE(tenant_subscriptions.status, '')) AND NOT (LOWER(COALESCE(tenants.subscription_status, '')) = 'trial' AND LOWER(COALESCE(tenant_subscriptions.status, '')) = 'trialing')");
                    });
            })
            ->get();

        if ($tenants->isEmpty()) {
            return;
        }

        $tenantsToSync = [];

        foreach ($tenants as $tenant) {
            $sub = $tenant->subscription;
            $expectedPlan = self::normalizeToCorePlan($tenant->subscription_plan ?: $sub?->plan_name);
            $expectedSlug = self::slugForPlan($expectedPlan) ?? 'free';
            $effectiveExpiry = $tenant->subscription_expires_at
                ?? $sub?->expires_at
                ?? $tenant->effectiveSubscriptionExpiresAt()
                ?? now()->addDays(Tenant::MONTHLY_DAYS);

            $tenantUpdates = [];
            if (
                empty($tenant->subscription_plan)
                || strcasecmp((string) $tenant->subscription_plan, 'trial') === 0
                || strcasecmp((string) $tenant->subscription_plan, 'starter') === 0
            ) {
                $tenantUpdates['subscription_plan'] = $expectedSlug;
            }
            if (empty($tenant->subscription_status) || strtolower((string) $tenant->subscription_status) === 'inactive') {
                $tenantUpdates['subscription_status'] = $effectiveExpiry->isPast()
                    ? 'expired'
                    : ($expectedSlug === 'free' ? 'trial' : 'active');
            }
            if ($tenant->subscription_expires_at === null) {
                $tenantUpdates['subscription_expires_at'] = $effectiveExpiry;
            }
            if (!empty($tenantUpdates)) {
                $tenant->update($tenantUpdates);
            }

            $expectedStatus = self::normalizeStatus($tenant->subscription_status, $tenant->subscription_expires_at);
            $tenantExpTs = $tenant->subscription_expires_at?->getTimestamp();
            $subExpTs = $sub?->expires_at?->getTimestamp();

            if (
                !$sub
                || strcasecmp((string) $sub->plan_name, $expectedPlan) !== 0
                || $sub->status !== $expectedStatus
                || ($tenantExpTs !== null && $tenantExpTs !== $subExpTs)
            ) {
                $tenantsToSync[] = $tenant;
            }
        }

        if (empty($tenantsToSync)) {
            return;
        }

        // Batch-prefetch latest successful payments for all out-of-sync tenants in at most 2 queries
        $tenantIds = array_map(fn (Tenant $t) => $t->id, $tenantsToSync);
        $paymentsByTenant = $this->prefetchLatestSuccessfulPayments($tenantIds);

        foreach ($tenantsToSync as $tenant) {
            $preloadedPayment = $paymentsByTenant[$tenant->id] ?? ['billing_cycle' => null, 'amount' => null];
            $this->syncFromTenantWithContext($tenant, $tenant->subscription, $preloadedPayment);
        }
    }

    /**
     * Batch-prefetch latest successful payment metadata (billing_cycle, amount) per tenant.
     *
     * @param  list<int>  $tenantIds
     * @return array<int, array{billing_cycle: ?string, amount: ?float}>
     */
    protected function prefetchLatestSuccessfulPayments(array $tenantIds): array
    {
        $result = [];
        if (empty($tenantIds)) {
            return $result;
        }

        try {
            if (Schema::hasTable('nexumpay_transactions')) {
                $rows = DB::table('nexumpay_transactions')
                    ->whereIn('tenant_id', $tenantIds)
                    ->where('status', 'SUCCESSFUL')
                    ->orderByDesc('id')
                    ->get(['tenant_id', 'billing_cycle', 'amount']);

                foreach ($rows as $row) {
                    $tid = (int) $row->tenant_id;
                    if (!isset($result[$tid])) {
                        $result[$tid] = [
                            'billing_cycle' => $row->billing_cycle ? (string) $row->billing_cycle : null,
                            'amount'        => $row->amount !== null ? (float) $row->amount : null,
                        ];
                    }
                }
            }

            $missingIds = array_values(array_diff($tenantIds, array_keys($result)));
            if (!empty($missingIds) && Schema::hasTable('momo_transactions')) {
                $rows = DB::table('momo_transactions')
                    ->whereIn('tenant_id', $missingIds)
                    ->where('status', 'SUCCESSFUL')
                    ->orderByDesc('id')
                    ->get(['tenant_id', 'billing_cycle', 'amount']);

                foreach ($rows as $row) {
                    $tid = (int) $row->tenant_id;
                    if (!isset($result[$tid])) {
                        $result[$tid] = [
                            'billing_cycle' => $row->billing_cycle ? (string) $row->billing_cycle : null,
                            'amount'        => $row->amount !== null ? (float) $row->amount : null,
                        ];
                    }
                }
            }
        } catch (\Throwable $e) {
            // Optional payment tables
        }

        return $result;
    }

    /**
     * Fetch the latest successful payment's billing_cycle and amount in a single lookup.
     *
     * @return array{billing_cycle: ?string, amount: ?float}
     */
    protected function inferLatestSuccessfulPayment(Tenant $tenant): array
    {
        $prefetched = $this->prefetchLatestSuccessfulPayments([(int) $tenant->id]);

        return $prefetched[(int) $tenant->id] ?? ['billing_cycle' => null, 'amount' => null];
    }

    protected function inferBillingCycleFromPayments(Tenant $tenant): ?string
    {
        return $this->inferLatestSuccessfulPayment($tenant)['billing_cycle'];
    }

    protected function inferAmountFromPayments(Tenant $tenant): ?float
    {
        return $this->inferLatestSuccessfulPayment($tenant)['amount'];
    }
}
