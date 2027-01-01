<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Models\MomoTransaction;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\MomoService;
use Exception;

class MomoPaymentController extends Controller
{
    protected MomoService $momoService;

    public function __construct(MomoService $momoService)
    {
        $this->momoService = $momoService;
    }

    /**
     * Plan specifications and pricing
     */
    protected array $planCatalog = [
        'business' => [
            'id'           => 'business',
            'name'         => 'Business',
            'tagline'      => 'Essential retail tools for getting organized with core operations.',
            'monthlyPrice' => 30000,
            'annualPrice'  => 300000,
            'currency'     => 'UGX',
            'features'     => [
                'Up to 500 products',
                '10 users (1 owner and 9 other users)',
                'Point of sale (POS) terminal',
                'Products and Stock',
                'Categories',
                'Sales History',
                'Purchases & Stock Movements',
                'Reports',
            ],
        ],
        'business_plus' => [
            'id'           => 'business_plus',
            'name'         => 'Business Plus',
            'tagline'      => 'For growing stores managing customers, suppliers, and official documents.',
            'monthlyPrice' => 50000,
            'annualPrice'  => 500000,
            'currency'     => 'UGX',
            'features'     => [
                'Up to 1,000 products',
                '20 user accounts for one business',
                'All features in Business',
                'Customers management',
                'Suppliers management',
                'Documents (Invoices and Quotations)',
            ],
        ],
        'business_max' => [
            'id'           => 'business_max',
            'name'         => 'Business Max',
            'tagline'      => 'Unrestricted products, users, and AI-powered business intelligence.',
            'monthlyPrice' => 100000,
            'annualPrice'  => 1000000,
            'currency'     => 'UGX',
            'features'     => [
                'Unlimited products',
                'Unlimited users',
                'All features in Business Plus',
                'AI Assistant',
            ],
        ],
    ];

    /**
     * Return available plans and pricing.
     */
    public function plans()
    {
        return response()->json([
            'success' => true,
            'plans'   => array_values($this->planCatalog),
        ]);
    }

    /**
     * Diagnostic endpoint to check configuration status.
     */
    public function configCheck()
    {
        $summary = $this->momoService->getConfigSummary();

        return response()->json([
            'success'       => true,
            'configuration' => $summary,
            'message'       => $summary['is_configured']
                ? 'MTN MoMo Sandbox credentials are configured and ready.'
                : 'MTN MoMo credentials missing in .env (MOMO_API_USER_ID, MOMO_API_KEY, MOMO_COLLECTION_SUBSCRIPTION_KEY).',
        ]);
    }

    /**
     * Initiate a Request to Pay (Collection) transaction.
     */
    public function initiate(Request $request)
    {
        $request->validate([
            'phone'          => 'required|string|min:9|max:20',
            'plan_id'        => 'required|string|in:starter,business,business_plus,business_max',
            'billing_cycle'  => 'required|string|in:monthly,annual',
            'customer_name'  => 'required|string|max:255',
            'customer_email' => 'required|email|max:255',
            'business_name'  => 'nullable|string|max:255',
        ]);

        $planKey = strtolower($request->plan_id);
        if ($planKey === 'starter') {
            $planKey = 'business';
        }
        $plan = $this->planCatalog[$planKey] ?? null;

        if (!$plan) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid subscription plan selected.',
            ], 422);
        }

        $cycle = $request->billing_cycle;
        $amountUgx = ($cycle === 'annual') ? $plan['annualPrice'] : $plan['monthlyPrice'];

        // Determine currency and amount to pass to MTN API
        // In MTN MoMo Sandbox, the API ONLY accepts EUR as currency.
        $momoEnv = config('momo.environment', 'sandbox');
        $momoCurrency = config('momo.currency', ($momoEnv === 'sandbox' ? 'EUR' : 'UGX'));

        // In sandbox with EUR, normalize amount to a standard sandbox test amount (e.g., 10.00 EUR)
        $momoAmount = ($momoCurrency === 'EUR') ? 10.00 : $amountUgx;

        $user = $request->user();
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Authentication is required to initiate a payment.',
            ], 401);
        }

        $tenantId = $user->tenant_id;
        if (!$tenantId) {
            return response()->json([
                'success' => false,
                'message' => 'No active business workspace associated with your account.',
            ], 403);
        }

        // Generate cryptographically unique UUID v4 for MTN X-Reference-Id & external ID
        $referenceId = (string) Str::uuid();
        $externalId = 'ORD-' . now()->format('ymdHis') . strtoupper(bin2hex(random_bytes(4)));

        // Store transaction record as PENDING
        $transaction = MomoTransaction::create([
            'reference_id'   => $referenceId,
            'external_id'    => $externalId,
            'tenant_id'      => $tenantId,
            'user_id'        => $user?->id,
            'customer_name'  => $request->customer_name,
            'customer_email' => $request->customer_email,
            'customer_phone' => $this->momoService->formatMsisdn($request->phone),
            'plan_id'        => $plan['id'],
            'plan_name'      => $plan['name'],
            'billing_cycle'  => $cycle,
            'amount'         => $amountUgx,
            'currency'       => 'UGX',
            'momo_amount'    => $momoAmount,
            'momo_currency'  => $momoCurrency,
            'status'         => 'PENDING',
            'payer_message'  => "Catalog Plus {$plan['name']} Plan",
            'payee_note'     => "Subscription for {$request->customer_name}",
        ]);

        try {
            $this->momoService->requestToPay(
                $referenceId,
                $momoAmount,
                $momoCurrency,
                $request->phone,
                $externalId,
                "Catalog Plus {$plan['name']} Plan",
                "Subscription {$externalId}"
            );


            return response()->json([
                'success'        => true,
                'message'        => 'Payment authorization prompt sent to your MTN phone. Please check your screen and enter your PIN.',
                'reference_id'   => $referenceId,
                'external_id'    => $externalId,
                'status'         => 'PENDING',
                'amount'         => $amountUgx,
                'currency'       => 'UGX',
                'customer_phone' => $transaction->customer_phone,
                'plan_name'      => $plan['name'],
                'poll_interval'  => 3000, // milliseconds
            ], 200);

        } catch (Exception $e) {
            Log::error('MTN MoMo Initiate Error: ' . $e->getMessage(), [
                'reference_id' => $referenceId,
            ]);

            $reason = rtrim(trim($e->getMessage()), '. ') . '. Please try again later.';

            $transaction->update([
                'status'         => 'FAILED',
                'failure_reason' => $reason,
            ]);

            try {
                AuditLogService::log(
                    'payment.failed',
                    "Failed MTN MoMo payment of UGX " . number_format((float) $transaction->amount) . " for {$transaction->plan_name} by {$transaction->customer_name}",
                    [
                        'actor_id'    => $transaction->user_id,
                        'tenant_id'   => $transaction->tenant_id,
                        'target_type' => MomoTransaction::class,
                        'target_id'   => $transaction->id,
                        'properties'  => [
                            'gateway'        => 'momo',
                            'reference_id'   => $referenceId,
                            'customer_name'  => $transaction->customer_name,
                            'customer_email' => $transaction->customer_email,
                            'phone'          => $transaction->customer_phone,
                            'plan_id'        => $transaction->plan_id,
                            'amount'         => (float) $transaction->amount,
                            'failure_reason' => $reason,
                        ],
                    ]
                );
            } catch (Exception $ignore) {}

            return response()->json([
                'success'      => false,
                'message'      => 'Payment failed: ' . $reason,
                'reference_id' => $referenceId,
                'status'       => 'FAILED',
            ], 400);
        }
    }

    /**
     * Check transaction status by Reference ID.
     */
    public function status(Request $request, string $referenceId)
    {
        $transaction = MomoTransaction::where('reference_id', $referenceId)->first();

        if (!$transaction) {
            return response()->json([
                'success' => false,
                'message' => 'Transaction reference not found.',
            ], 404);
        }

        $user = $request->user();
        $isDev = $user && method_exists($user, 'hasRole') && $user->hasRole('developer');
        if (!$user || (!$isDev && (int) $transaction->tenant_id !== (int) $user->tenant_id)) {
            return response()->json([
                'success' => false,
                'message' => 'You are not authorized to access this payment transaction.',
            ], 403);
        }

        // If already resolved, return stored result
        if (!$transaction->isPending()) {
            return response()->json([
                'success'     => true,
                'status'      => $transaction->status,
                'transaction' => $transaction,
            ]);
        }

        // Query status from MTN MoMo Gateway API
        try {
            $momoData = $this->momoService->getTransactionStatus($referenceId);
            $newStatus = strtoupper($momoData['status'] ?? 'PENDING');

            if ($newStatus === 'SUCCESSFUL') {
                $updated = MomoTransaction::where('id', $transaction->id)
                    ->where('status', 'PENDING')
                    ->update([
                        'status'                   => 'SUCCESSFUL',
                        'financial_transaction_id' => $momoData['financialTransactionId'] ?? null,
                        'raw_response'             => $momoData,
                    ]);

                $transaction = $transaction->fresh();

                if ($updated > 0) {
                    // Update or provision Tenant Subscription
                    $this->handleSuccessfulSubscription($transaction);
                }

            } elseif (in_array($newStatus, ['FAILED', 'REJECTED', 'TIMEOUT'])) {
                $reason = $momoData['reason'] ?? 'Payment was cancelled or rejected by user. Please try again later.';
                $transaction->update([
                    'status'         => $newStatus,
                    'failure_reason' => $reason,
                    'raw_response'   => $momoData,
                ]);
                try {
                    AuditLogService::log(
                        'payment.failed',
                        "Failed MTN MoMo payment ({$newStatus}) of UGX " . number_format((float) $transaction->amount) . " for {$transaction->plan_name} by {$transaction->customer_name}",
                        [
                            'actor_id'    => $transaction->user_id,
                            'tenant_id'   => $transaction->tenant_id,
                            'target_type' => MomoTransaction::class,
                            'target_id'   => $transaction->id,
                            'properties'  => [
                                'gateway'        => 'momo',
                                'reference_id'   => $referenceId,
                                'failure_reason' => $reason,
                            ],
                        ]
                    );
                } catch (Exception $ignore) {}
            }

            return response()->json([
                'success'     => true,
                'status'      => $transaction->status,
                'transaction' => $transaction->fresh(),
            ]);

        } catch (Exception $e) {
            Log::warning('Error querying MTN MoMo status: ' . $e->getMessage());

            return response()->json([
                'success'     => true,
                'status'      => $transaction->status,
                'transaction' => $transaction,
                'poll_error'  => $e->getMessage(),
            ]);
        }
    }

    /**
     * Webhook endpoint called asynchronously by MTN MoMo.
     */
    public function webhook(Request $request)
    {
        Log::info('MTN MoMo Webhook Received', [
            'headers' => $request->headers->all(),
            'payload' => $request->all(),
        ]);

        $payload = $request->all();
        $referenceId = $request->header('X-Reference-Id') 
            ?? $payload['referenceId'] 
            ?? $payload['externalId'] 
            ?? null;

        if (!$referenceId) {
            return response()->json(['message' => 'Missing reference identifier'], 400);
        }

        $transaction = MomoTransaction::where('reference_id', $referenceId)
            ->orWhere('external_id', $referenceId)
            ->first();

        if (!$transaction) {
            Log::warning("MTN MoMo Webhook: Transaction not found for {$referenceId}");
            return response()->json(['message' => 'Transaction not found'], 404);
        }

        $incomingStatus = strtoupper($payload['status'] ?? '');

        if ($incomingStatus === 'SUCCESSFUL') {
            $updated = MomoTransaction::where('id', $transaction->id)
                ->where('status', 'PENDING')
                ->update([
                    'status'                   => 'SUCCESSFUL',
                    'financial_transaction_id' => $payload['financialTransactionId'] ?? null,
                    'webhook_payload'          => $payload,
                ]);

            $transaction = $transaction->fresh();

            if ($updated > 0) {
                $this->handleSuccessfulSubscription($transaction);
            }

        } elseif (in_array($incomingStatus, ['FAILED', 'REJECTED', 'TIMEOUT'])) {
            $reason = $payload['reason'] ?? 'Payment failed on network. Please try again later.';
            $transaction->update([
                'status'          => $incomingStatus,
                'failure_reason'  => $reason,
                'webhook_payload' => $payload,
            ]);
            try {
                AuditLogService::log(
                    'payment.failed',
                    "Failed MTN MoMo webhook payment ({$incomingStatus}) of UGX " . number_format((float) $transaction->amount) . " for {$transaction->plan_name} by {$transaction->customer_name}",
                    [
                        'actor_id'    => $transaction->user_id,
                        'tenant_id'   => $transaction->tenant_id,
                        'target_type' => MomoTransaction::class,
                        'target_id'   => $transaction->id,
                        'properties'  => [
                            'gateway'        => 'momo',
                            'reference_id'   => $transaction->reference_id,
                            'failure_reason' => $reason,
                        ],
                    ]
                );
            } catch (Exception $ignore) {}
        }

        return response()->json(['success' => true, 'message' => 'Webhook processed successfully.']);
    }

    /**
     * Update tenant subscription details upon successful payment.
     */
    protected function handleSuccessfulSubscription(MomoTransaction $transaction): void
    {
        DB::transaction(function () use ($transaction) {
            $tenant = null;

            if ($transaction->tenant_id) {
                $tenant = Tenant::where('id', $transaction->tenant_id)->lockForUpdate()->first();
            } elseif (!empty($transaction->customer_email)) {
                $tenant = Tenant::whereRaw('LOWER(email) = ?', [strtolower(trim($transaction->customer_email))])
                    ->lockForUpdate()
                    ->first();
            }

            if ($tenant) {
                $expiresAt = $tenant->applySubscriptionPurchase(
                    (string) $transaction->plan_id,
                    (string) $transaction->billing_cycle
                );

                Log::info("Activated {$transaction->plan_id} subscription for Tenant #{$tenant->id} until {$expiresAt}");
            }
        });
    }
}
