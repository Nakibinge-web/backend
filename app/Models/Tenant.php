<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

class Tenant extends Model
{
    use HasFactory;

    public const MONTHLY_DAYS = 30;
    public const ANNUAL_DAYS = 365;

    protected $fillable = [
        'name',
        'email',
        'phone',
        'contacts',
        'address',
        'receipt_color',
        'logo_path',
        'logo_data',
        'signature_path',
        'signature_data',
        'tagline',
        'tin',
        'website',
        'bank_name',
        'account_name',
        'account_number',
        'mobile_money_number',
        'mobile_money_name',
        'payment_terms',
        'invoice_notes',
        'enabled_modules',
        'ai_provider',
        'subscription_plan',
        'subscription_status',
        'subscription_expires_at',
        'status',
    ];

    public const DEFAULT_MODULES = [
        'pos' => true,
        'products' => true,
        'categories' => true,
        'suppliers' => true,
        'customers' => true,
        'sales' => true,
        'invoices' => true,
        'quotations' => true,
        'purchases' => true,
        'stock-movements' => true,
        'reports' => true,
        'ai' => true,
    ];

    protected $casts = [
        'contacts'                => 'array',
        'enabled_modules'         => 'array',
        'subscription_expires_at' => 'datetime',
    ];

    protected $hidden = [
        'logo_data',
        'signature_data',
    ];

    protected $appends = [
        'logo_url',
        'signature_url',
        'is_subscription_expired',
        'remaining_subscription_days',
        'plan_limits',
    ];

    public function getRemainingSubscriptionDaysAttribute(): int
    {
        return $this->remainingSubscriptionDays();
    }

    public function getPlanLimitsAttribute(): array
    {
        return \App\Services\SubscriptionService::getPlanLimitsForTenant($this);
    }

    public function getIsSubscriptionExpiredAttribute(): bool
    {
        return $this->isSubscriptionExpired();
    }

    /**
     * Determine whether the tenant's subscription period has ended.
     */
    public function isSubscriptionExpired(): bool
    {
        $status = strtolower((string) $this->subscription_status);

        if (in_array($status, ['expired', 'cancelled', 'canceled', 'suspended', 'past_due'], true)) {
            return true;
        }

        if ($this->subscription_expires_at !== null) {
            return now()->greaterThanOrEqualTo($this->subscription_expires_at);
        }

        return false;
    }

    public static function durationDaysForCycle(?string $billingCycle): int
    {
        return strtolower(trim((string) $billingCycle)) === 'annual'
            ? self::ANNUAL_DAYS
            : self::MONTHLY_DAYS;
    }

    public function effectiveSubscriptionExpiresAt(): ?Carbon
    {
        if ($this->subscription_expires_at !== null) {
            return $this->subscription_expires_at;
        }

        $status = strtolower((string) $this->subscription_status);
        if (in_array($status, ['expired', 'cancelled', 'canceled', 'suspended', 'past_due'], true)) {
            return null;
        }

        $planSlug = \App\Services\SubscriptionService::slugForPlan($this->subscription_plan);
        if ($planSlug === null || $planSlug === 'free' || in_array($status, ['trial', 'trialing'], true)) {
            $base = $this->created_at ? Carbon::parse($this->created_at) : now();
            return $base->copy()->addDays(self::MONTHLY_DAYS);
        }

        return null;
    }

    public function remainingSubscriptionDays(): int
    {
        if ($this->isSubscriptionExpired()) {
            return 0;
        }

        $expiresAt = $this->effectiveSubscriptionExpiresAt();
        if ($expiresAt === null) {
            return 0;
        }

        $secondsRemaining = $expiresAt->getTimestamp() - now()->getTimestamp();
        if ($secondsRemaining <= 0) {
            return 0;
        }

        return (int) ceil($secondsRemaining / 86400);
    }

    /**
     * Compute the new expiry timestamp for a subscription purchase.
     *
     * - Renewing the exact same active package stacks the new cycle's days on top
     *   of the remaining expiration date.
     * - Changing/switching to a different package cancels all remaining days from
     *   the previous package and starts a fresh period with only the new plan's days.
     */
    public function calculateExtendedExpiry(string $planId, ?string $billingCycle = 'monthly'): Carbon
    {
        $durationDays = self::durationDaysForCycle($billingCycle);
        $currentPlan  = \App\Services\SubscriptionService::slugForPlan($this->subscription_plan)
            ?? strtolower(trim((string) $this->subscription_plan));
        $targetPlan   = \App\Services\SubscriptionService::slugForPlan($planId)
            ?? strtolower(trim($planId));
        $now          = Carbon::now();

        if (
            !$this->isSubscriptionExpired()
            && $currentPlan !== ''
            && $currentPlan === $targetPlan
            && $this->subscription_expires_at !== null
            && $this->subscription_expires_at->greaterThan($now)
        ) {
            return Carbon::parse($this->subscription_expires_at)->addDays($durationDays);
        }

        // Different package (or expired/new): cancel previous remaining days and start fresh
        return $now->copy()->addDays($durationDays);
    }

    public function applySubscriptionPurchase(string $planId, ?string $billingCycle = 'monthly'): Carbon
    {
        $previousPlanSlug = \App\Services\SubscriptionService::slugForPlan($this->subscription_plan)
            ?? strtolower(trim((string) $this->subscription_plan));
        $previousRemainingDays = $this->remainingSubscriptionDays();
        $targetPlan = \App\Services\SubscriptionService::slugForPlan($planId)
            ?? strtolower(trim($planId));
        $isPlanSwitch = $previousPlanSlug !== '' && $previousPlanSlug !== $targetPlan;
        $expiresAt  = $this->calculateExtendedExpiry($targetPlan, $billingCycle);
        $planDef    = \App\Services\SubscriptionService::getPlanDefinition($targetPlan);

        $updates = [
            'subscription_plan'       => $targetPlan,
            'subscription_status'     => 'active',
            'subscription_expires_at' => $expiresAt,
        ];

        if ($planDef && !empty($planDef['modules'])) {
            $updates['enabled_modules'] = $planDef['modules'];
        }

        $this->update($updates);

        $reason = $isPlanSwitch && $previousRemainingDays > 0
            ? "Switched plan from {$previousPlanSlug} to {$targetPlan} ({$billingCycle}); cancelled {$previousRemainingDays} remaining days from previous plan"
            : "Tenant subscribed to {$targetPlan} ({$billingCycle})";

        try {
            app(\App\Services\SubscriptionService::class)->syncFromTenant(
                $this,
                $billingCycle,
                $reason
            );
        } catch (\Throwable $e) {
            // Keep checkout resilient if developer subscription tables are absent
        }

        return $expiresAt;
    }

    public function effectiveSubscriptionStatus(): string
    {
        $status = strtolower((string) ($this->subscription_status ?: 'inactive'));

        if ($this->isSubscriptionExpired() && in_array($status, ['active', 'trial', 'inactive', ''], true)) {
            return 'expired';
        }

        return $status;
    }

    public function expiredSubscriptionMessage(bool $isOwner = true): string
    {
        if ($isOwner) {
            return 'Your subscription period has ended. Please subscribe to a plan to continue using Catalog Plus.';
        }

        return 'Your business subscription period has ended. Please subscribe to a plan or ask your business owner to subscribe to continue using the application.';
    }

    public function subscriptionBlockedPayload(bool $isOwner = true, bool $includeRenewalToken = false): array
    {
        $effectiveStatus = $this->effectiveSubscriptionStatus();

        $payload = [
            'success'              => false,
            'code'                 => 'SUBSCRIPTION_EXPIRED',
            'subscription_expired' => true,
            'is_owner'             => $isOwner,
            'message'              => $this->expiredSubscriptionMessage($isOwner),
            'subscription'         => [
                'plan'       => $this->subscription_plan,
                'status'     => $effectiveStatus,
                'expires_at' => $this->subscription_expires_at,
            ],
            'tenant'               => [
                'id'                      => $this->id,
                'name'                    => $this->name,
                'email'                   => $this->email,
                'phone'                   => $this->phone,
                'subscription_plan'       => $this->subscription_plan,
                'subscription_status'     => $effectiveStatus,
                'subscription_expires_at' => $this->subscription_expires_at,
                'is_subscription_expired' => true,
            ],
        ];

        if ($includeRenewalToken) {
            $payload['renewal_token'] = \Illuminate\Support\Facades\Crypt::encryptString((string) $this->id);
        }

        return $payload;
    }

    public function getEnabledModulesAttribute($value)
    {
        $merged = self::DEFAULT_MODULES;

        if (!empty($value)) {
            $decoded = is_string($value) ? json_decode($value, true) : $value;
            if (is_array($decoded)) {
                $merged = array_merge(self::DEFAULT_MODULES, $decoded);
            }
        }

        return \App\Services\SubscriptionService::clampModulesToPlan($this->subscription_plan, $merged);
    }

    public function getLogoUrlAttribute(): ?string
    {
        return $this->resolveBrandingAssetUrl('logo', $this->logo_path, $this->logo_data);
    }

    public function getSignatureUrlAttribute(): ?string
    {
        return $this->resolveBrandingAssetUrl('signature', $this->signature_path, $this->signature_data);
    }

    private function resolveBrandingAssetUrl(string $type, ?string $path, ?string $inlineData): ?string
    {
        if ($path && (filter_var($path, FILTER_VALIDATE_URL) || str_starts_with($path, 'data:image/'))) {
            return $path;
        }

        if (!$path && !$inlineData) {
            return null;
        }

        if ($this->id) {
            $fingerprint = substr(md5((string) ($path ?: '') . '|' . ($this->updated_at?->getTimestamp() ?? '')), 0, 10);
            $url = url("/api/media/tenants/{$this->id}/{$type}?v={$fingerprint}");

            $isHttps = false;
            try {
                $req = request();
                $isHttps = $req->isSecure()
                    || strtolower((string) $req->header('X-Forwarded-Proto')) === 'https'
                    || str_starts_with((string) config('app.url'), 'https://');
            } catch (\Throwable $e) {
                $isHttps = str_starts_with((string) config('app.url'), 'https://');
            }

            if ($isHttps && str_starts_with($url, 'http://')) {
                $url = 'https://' . substr($url, 7);
            }

            return $url;
        }

        if ($inlineData && str_starts_with($inlineData, 'data:image/')) {
            return $inlineData;
        }

        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk('public');

        return $disk->url($path);
    }

    // Relationships
    public function users()
    {
        return $this->hasMany(User::class);
    }

    public function categories()
    {
        return $this->hasMany(Category::class);
    }

    public function suppliers()
    {
        return $this->hasMany(Supplier::class);
    }

    public function purchases()
    {
        return $this->hasMany(Purchase::class);
    }

    public function products()
    {
        return $this->hasMany(Product::class);
    }

    public function sales()
    {
        return $this->hasMany(Sale::class);
    }

    public function saleItems()
    {
        return $this->hasMany(SaleItem::class);
    }

    public function purchaseItems()
    {
        return $this->hasMany(PurchaseItem::class);
    }

    public function stockMovements()
    {
        return $this->hasMany(StockMovement::class);
    }

    public function chats()
    {
        return $this->hasMany(Chat::class);
    }

    public function feedbacks()
    {
        return $this->hasMany(Feedback::class);
    }

    public function subscription()
    {
        return $this->hasOne(TenantSubscription::class);
    }

    public function subscriptionHistory()
    {
        return $this->hasMany(SubscriptionHistory::class)->orderByDesc('created_at');
    }

    public function isSuspended(): bool
    {
        return $this->status === 'suspended';
    }
}
