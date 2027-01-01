<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use App\Jobs\ProcessNexumPayPaymentJob;
use App\Models\NexumPayTransaction;
use App\Models\Tenant;
use App\Services\AuditLogService;
use App\Services\NexumPayService;
use App\Services\SubscriptionService;
use Exception;

class NexumPayController extends Controller
{
    protected NexumPayService $nexumPay;

    public function __construct(NexumPayService $nexumPay)
    {
        $this->nexumPay = $nexumPay;
    }

    /**
     * Subscription Plans Catalog (UGX)
     */
    protected array $planCatalog = [
        'business' => [
            'id'                => 'business',
            'name'              => 'Business Plan',
            'badge'             => 'Essential Suite',
            'tagline'           => 'Essential retail tools for getting organized with core operations.',
            'monthlyPrice'      => 30000,
            'annualMonthlyRate' => 25000,
            'annualPrice'       => 300000,
            'currency'          => 'UGX',
            'features'          => [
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
            'id'                => 'business_plus',
            'name'              => 'Business Plus',
            'badge'             => 'Growing Teams',
            'tagline'           => 'For growing stores managing customers, suppliers, and official documents.',
            'monthlyPrice'      => 50000,
            'annualMonthlyRate' => 41667,
            'annualPrice'       => 500000,
            'currency'          => 'UGX',
            'features'          => [
                'Up to 1,000 products',
                '20 user accounts for one business',
                'All features in Business',
                'Customers management',
                'Suppliers management',
                'Documents (Invoices and Quotations)',
            ],
        ],
        'business_max' => [
            'id'                => 'business_max',
            'name'              => 'Business Max',
            'badge'             => 'Most Popular',
            'tagline'           => 'Unrestricted products, users, and AI-powered business intelligence.',
            'monthlyPrice'      => 100000,
            'annualMonthlyRate' => 83333,
            'annualPrice'       => 1000000,
            'currency'          => 'UGX',
            'features'          => [
                'Unlimited products',
                'Unlimited users',
                'All features in Business Plus',
                'AI Assistant & insights',
            ],
        ],
    ];

    /**
     * GET /api/nexumpay/plans
     */
    public function plans()
    {
        return response()->json([
            'success' => true,
            'plans'   => array_values($this->planCatalog),
        ]);
    }

    /**
     * GET /api/nexumpay/config-check
     */
    public function configCheck()
    {
        $summary = $this->nexumPay->getConfigSummary();

        return response()->json([
            'success'       => true,
            'configuration' => $summary,
            'message'       => $summary['is_configured']
                ? 'NexumPay Live API credentials are configured and active.'
                : 'Running in NexumPay Simulation Mode (Add NEXUMPAY_WALLET_ADDRESS and NEXUMPAY_AUTH_TOKEN in backend/.env for live collections).',
        ]);
    }

    /**
     * POST /api/nexumpay/initiate
     * Initiates a NexumPay Mobile Money Collection request.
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

        $planKey = strtolower($request->plan_id);
        if ($planKey === 'starter') {
            $planKey = 'business';
        }
        $plan    = $this->planCatalog[$planKey] ?? null;

        if (!$plan) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid subscription plan selected.',
            ], 422);
        }

        $cycle     = strtolower($request->billing_cycle);
        $amountUgx = ($cycle === 'annual') ? $plan['annualPrice'] : $plan['monthlyPrice'];

        // Cryptographically strong unique identifiers (collision-free under concurrent bursts)
        $referenceId = (string) Str::uuid();
        $clientRef   = 'NXP' . now()->format('ymdHis') . strtoupper(bin2hex(random_bytes(4)));

        $localPhone  = $this->nexumPay->formatLocalPhone($request->phone);
        $msisdn      = $this->nexumPay->formatMsisdn($request->phone);
        $network     = $this->nexumPay->detectNetwork($request->phone);

        $narration = "Catalog Plus {$plan['name']} (" . ucfirst($cycle) . ")";

        // Persist transaction record in nexumpay_transactions table
        $transaction = null;
        try {
            $transaction = NexumPayTransaction::create([
                'reference_id'   => $referenceId,
                'client_ref'     => $clientRef,
                'tenant_id'      => $tenantId,
                'user_id'        => $user?->id,
                'customer_name'  => $request->customer_name,
                'customer_email' => $request->customer_email,
                'business_name'  => $request->business_name ?: $request->customer_name,
                'phone_number'   => $localPhone,
                'msisdn'         => $msisdn,
                'network'        => $network,
                'plan_id'        => $plan['id'],
                'plan_name'      => $plan['name'],
                'billing_cycle'  => $cycle,
                'amount'         => $amountUgx,
                'charge'         => 0.00,
                'currency'       => 'UGX',
                'status'         => 'PENDING',
                'narration'      => $narration,
            ]);
        } catch (Exception $dbEx) {
            Log::warning('NexumPay: Could not insert into nexumpay_transactions table, using cache fallback: ' . $dbEx->getMessage());
        }

        $cachedRecord = [
            'reference_id'             => $referenceId,
            'external_id'              => $clientRef,
            'client_ref'               => $clientRef,
            'tenant_id'                => $tenantId,
            'user_id'                  => $user?->id,
            'customer_name'            => $request->customer_name,
            'customer_email'           => $request->customer_email,
            'business_name'            => $request->business_name ?: $request->customer_name,
            'customer_phone'           => $localPhone,
            'msisdn'                   => $msisdn,
            'network'                  => $network,
            'plan_id'                  => $plan['id'],
            'plan_name'                => $plan['name'],
            'billing_cycle'            => $cycle,
            'amount'                   => $amountUgx,
            'currency'                 => 'UGX',
            'status'                   => 'PENDING',
            'financial_transaction_id' => null,
            'charge'                   => '0.00',
            'created_at'               => now()->toDateTimeString(),
        ];

        $this->saveCachedTransaction($referenceId, $clientRef, $cachedRecord);

        $isSimulation = !$this->nexumPay->isConfigured();

        try {
            // Execute initiation synchronously so USSD prompts push immediately and gateway errors fail fast
            ProcessNexumPayPaymentJob::dispatchSync(array_merge($cachedRecord, [
                'phone_number' => $localPhone,
                'narration'    => $narration,
            ]), 'initiate');

            $latestTx = $transaction?->fresh();
            $latestCache = $this->getCachedTransaction($referenceId);
            $latestStatus = strtoupper((string) ($latestTx?->status ?? $latestCache['status'] ?? 'PENDING'));

            if (in_array($latestStatus, ['FAILED', 'FAIL', 'REJECTED', 'TIMEOUT', 'CANCELLED'], true)) {
                $rawReason = $latestTx?->failure_reason ?? $latestCache['failure_reason'] ?? 'Unable to initiate your Mobile Money payment.';
                $userMessage = $this->formatUserFailureMessage($rawReason);

                return response()->json([
                    'success'      => false,
                    'message'      => $userMessage,
                    'reference_id' => $referenceId,
                    'client_ref'   => $clientRef,
                    'status'       => 'FAILED',
                    'transaction'  => $this->formatTransactionPayload($latestTx, $latestCache),
                ], 400);
            }

            return response()->json([
                'success'        => true,
                'queued'         => false,
                'gateway'        => 'NexumPay',
                'mode'           => $isSimulation ? 'simulation' : 'live',
                'message'        => $isSimulation
                    ? "Simulation mode: Payment request sent for {$localPhone}. Use the simulator controls or wait for confirmation."
                    : "Payment prompt sent to {$localPhone}. Enter your Mobile Money PIN to complete payment.",
                'reference_id'   => $referenceId,
                'client_ref'     => $clientRef,
                'status'         => 'PENDING',
                'amount'         => $amountUgx,
                'currency'       => 'UGX',
                'customer_phone' => $localPhone,
                'msisdn'         => $msisdn,
                'network'        => $network,
                'plan_id'        => $plan['id'],
                'plan_name'      => $plan['name'],
                'billing_cycle'  => $cycle,
                'poll_interval'  => 2500,
            ], 200);

        } catch (Exception $e) {
            Log::error('NexumPay Initiate Error: ' . $e->getMessage(), [
                'reference_id' => $referenceId,
                'client_ref'   => $clientRef,
            ]);

            if ($transaction) {
                try {
                    $transaction->update([
                        'status'         => 'FAILED',
                        'failure_reason' => $e->getMessage(),
                    ]);
                } catch (Exception $ignore) {}
            }

            $cachedRecord['status'] = 'FAILED';
            $cachedRecord['failure_reason'] = $e->getMessage();
            $this->saveCachedTransaction($referenceId, $clientRef, $cachedRecord);

            $this->logFailedPaymentAudit($transaction?->fresh(), $cachedRecord, $e->getMessage());

            return response()->json([
                'success'      => false,
                'message'      => $this->formatUserFailureMessage($e->getMessage()),
                'reference_id' => $referenceId,
                'client_ref'   => $clientRef,
                'status'       => 'FAILED',
            ], 400);
        }
    }

    /**
     * GET /api/nexumpay/status/{reference}
     * Polls NexumPay /platform/api/transaction_status by reference_id or client_ref.
     */
    public function status(Request $request, string $reference)
    {
        $transaction = null;
        try {
            $transaction = NexumPayTransaction::where('reference_id', $reference)
                ->orWhere('client_ref', $reference)
                ->first();
        } catch (Exception $e) {
            // Fallback to cache
        }

        $cached = $this->getCachedTransaction($reference);

        if (!$transaction && !$cached) {
            return response()->json([
                'success' => false,
                'message' => 'Transaction reference not found.',
            ], 404);
        }

        if (!$this->userCanAccessTransaction($request, $transaction, $cached)) {
            return response()->json([
                'success' => false,
                'message' => 'You are not authorized to access this payment transaction.',
            ], 403);
        }

        $currentStatus = strtoupper($transaction?->status ?? $cached['status'] ?? 'PENDING');
        $clientRef     = $transaction?->client_ref ?? $cached['client_ref'] ?? $reference;

        // If already finalized (SUCCESSFUL or FAILED), return stored state
        if (in_array($currentStatus, ['SUCCESSFUL', 'SUCCESS', 'FAILED', 'REJECTED', 'TIMEOUT'], true)) {
            $normalizedStatus = ($currentStatus === 'SUCCESS') ? 'SUCCESSFUL' : $currentStatus;
            $tenant = in_array($normalizedStatus, ['SUCCESSFUL', 'SUCCESS'], true)
                ? $this->resolveTenant($transaction, $cached)
                : null;
            return response()->json([
                'success'     => true,
                'status'      => $normalizedStatus,
                'transaction' => $this->formatTransactionPayload($transaction, $cached, [], $tenant),
            ]);
        }

        // Poll live status from NexumPay API
        try {
            $statusResult = $this->nexumPay->checkTransactionStatus($clientRef);
            $txState      = $statusResult['tx_state'] ?? 'PENDING';
            $details      = $statusResult['details'] ?? [];

            if ($txState === 'SUCCESSFUL') {
                $internalRef = $details['internal_ref'] ?? ('NXP-INT-' . strtoupper(Str::random(8)));

                $tenant = $this->finalizeSuccessfulTransaction(
                    $transaction,
                    $cached,
                    [
                        'status'           => 'SUCCESSFUL',
                        'internal_ref'     => $internalRef,
                        'charge'           => (float) ($details['charge'] ?? 0.00),
                        'transaction_date' => $details['transaction_date'] ?? now(),
                        'raw_response'     => $statusResult['raw'] ?? $statusResult,
                    ],
                    [
                        'status'                   => 'SUCCESSFUL',
                        'financial_transaction_id' => $internalRef,
                        'internal_ref'             => $internalRef,
                        'charge'                   => $details['charge'] ?? '0.00',
                        'transaction_date'         => $details['transaction_date'] ?? now()->toDateTimeString(),
                    ]
                );

                return response()->json([
                    'success'     => true,
                    'status'      => 'SUCCESSFUL',
                    'transaction' => $this->formatTransactionPayload($transaction, $cached, $details, $tenant),
                ]);

            } elseif ($txState === 'FAILED') {
                $detailsReason = $details['reason']
                    ?? $details['message']
                    ?? $details['failure_reason']
                    ?? null;

                $rawMsg = !empty($statusResult['message']) ? $statusResult['message'] : null;

                if (!empty($detailsReason)) {
                    $reason = $detailsReason;
                } elseif (!empty($rawMsg) && !str_contains(strtolower($rawMsg), 'status is: failed')) {
                    $reason = $rawMsg;
                } else {
                    $chargeAmount = !empty($details['amount']) ? number_format((float) $details['amount']) : null;
                    $phone = $transaction?->phone_number ?? $cached['customer_phone'] ?? 'your phone';
                    $reason = "Payment failed or was declined on {$phone}" . ($chargeAmount ? " (UGX {$chargeAmount})" : "") . ". Please check your Mobile Money balance and try again later.";
                }

                $reason = $this->formatUserFailureMessage($reason);

                if ($transaction) {
                    $transaction->update([
                        'status'         => 'FAILED',
                        'failure_reason' => $reason,
                        'raw_response'   => $statusResult['raw'] ?? $statusResult,
                    ]);
                }

                if ($cached) {
                    $cached['status']         = 'FAILED';
                    $cached['failure_reason'] = $reason;
                    $this->saveCachedTransaction($cached['reference_id'], $clientRef, $cached);
                }

                $this->logFailedPaymentAudit($transaction?->fresh(), $cached, $reason);

                return response()->json([
                    'success'     => true,
                    'status'      => 'FAILED',
                    'message'     => $reason,
                    'transaction' => $this->formatTransactionPayload($transaction?->fresh(), $cached, $details),
                ]);
            }

            return response()->json([
                'success'     => true,
                'status'      => 'PENDING',
                'transaction' => $this->formatTransactionPayload($transaction, $cached, $details),
            ]);

        } catch (Exception $e) {
            Log::warning('NexumPay status poll warning: ' . $e->getMessage());

            return response()->json([
                'success'     => true,
                'status'      => $currentStatus,
                'transaction' => $this->formatTransactionPayload($transaction, $cached),
                'poll_error'  => $e->getMessage(),
            ]);
        }
    }

    /**
     * POST /api/nexumpay/simulate/{reference}
     * Allows simulating USSD PIN approval or decline when running in Simulation Mode.
     */
    public function simulate(Request $request, string $reference)
    {
        $action = strtoupper($request->input('action', 'SUCCESS')); // 'SUCCESS' | 'FAILED'

        $transaction = null;
        try {
            $transaction = NexumPayTransaction::where('reference_id', $reference)
                ->orWhere('client_ref', $reference)
                ->first();
        } catch (Exception $e) {}

        $cached = $this->getCachedTransaction($reference);

        if (!$transaction && !$cached) {
            return response()->json([
                'success' => false,
                'message' => 'Transaction not found for simulation.',
            ], 404);
        }

        if (!$this->userCanAccessTransaction($request, $transaction, $cached)) {
            return response()->json([
                'success' => false,
                'message' => 'You are not authorized to simulate this payment transaction.',
            ], 403);
        }

        $clientRef   = $transaction?->client_ref ?? $cached['client_ref'] ?? $reference;
        $referenceId = $transaction?->reference_id ?? $cached['reference_id'] ?? $reference;
        $internalRef = (string) Str::uuid();

        if ($action === 'FAILED') {
            $currentStatus = strtoupper((string) ($transaction?->status ?? $cached['status'] ?? 'PENDING'));
            if (in_array($currentStatus, ['SUCCESSFUL', 'SUCCESS'], true)) {
                $tenant = $this->resolveTenant($transaction, $cached);
                return response()->json([
                    'success'     => true,
                    'status'      => 'SUCCESSFUL',
                    'transaction' => $this->formatTransactionPayload($transaction, $cached, [], $tenant),
                ]);
            }

            $reason = $this->formatUserFailureMessage('Payment was declined or cancelled on your phone.');
            if ($transaction) {
                try {
                    $transaction->update([
                        'status'         => 'FAILED',
                        'failure_reason' => $reason,
                    ]);
                } catch (Exception $e) {}
            }
            if ($cached) {
                $cached['status']         = 'FAILED';
                $cached['failure_reason'] = $reason;
                $this->saveCachedTransaction($referenceId, $clientRef, $cached);
            }

            $this->logFailedPaymentAudit($transaction?->fresh(), $cached, $reason);

            return response()->json([
                'success'     => true,
                'status'      => 'FAILED',
                'message'     => $reason,
                'transaction' => $this->formatTransactionPayload($transaction?->fresh(), $cached),
            ]);
        }

        // Default: Approve (SUCCESSFUL)
        $simulatedDetails = [
            'business_name'    => 'Catalog Plus Business Wallet',
            'source_mobile'    => $transaction?->msisdn ?? ($cached['msisdn'] ?? ''),
            'status'           => 'SUCCESS',
            'amount'           => number_format((float) ($transaction?->amount ?? $cached['amount'] ?? 0), 2, '.', ''),
            'narration'        => $transaction?->narration ?? 'Catalog Plus Subscription',
            'transaction_date' => now()->format('Y-m-d H:i:s'),
            'internal_ref'     => $internalRef,
            'client_ref'       => $clientRef,
            'charge'           => '0.00',
            'trans_type'       => 'COLLECTION',
        ];

        $tenant = $this->finalizeSuccessfulTransaction(
            $transaction,
            $cached,
            [
                'status'           => 'SUCCESSFUL',
                'internal_ref'     => $internalRef,
                'transaction_date' => now(),
                'raw_response'     => [
                    'status'  => 'OK',
                    'message' => 'Your transaction status is: SUCCESS',
                    'details' => $simulatedDetails,
                ],
            ],
            [
                'status'                   => 'SUCCESSFUL',
                'financial_transaction_id' => $internalRef,
                'internal_ref'             => $internalRef,
                'transaction_date'         => $simulatedDetails['transaction_date'],
            ]
        );

        return response()->json([
            'success'     => true,
            'status'      => 'SUCCESSFUL',
            'transaction' => $this->formatTransactionPayload($transaction, $cached, $simulatedDetails, $tenant),
        ]);
    }

    /**
     * POST /api/nexumpay/fail/{reference}
     * Marks an unresolved PENDING transaction as FAILED/TIMEOUT (e.g. USSD prompt timed out)
     * so the failure is permanently visible to developers. Never overwrites SUCCESSFUL transactions.
     */
    public function markFailed(Request $request, string $reference)
    {
        $transaction = null;
        try {
            $transaction = NexumPayTransaction::where('reference_id', $reference)
                ->orWhere('client_ref', $reference)
                ->first();
        } catch (Exception $e) {}

        $cached = $this->getCachedTransaction($reference);

        if (!$transaction && !$cached) {
            return response()->json([
                'success' => false,
                'message' => 'Transaction reference not found.',
            ], 404);
        }

        if (!$this->userCanAccessTransaction($request, $transaction, $cached)) {
            return response()->json([
                'success' => false,
                'message' => 'You are not authorized to update this payment transaction.',
            ], 403);
        }

        $currentStatus = strtoupper((string) ($transaction?->status ?? $cached['status'] ?? 'PENDING'));
        if (in_array($currentStatus, ['SUCCESSFUL', 'SUCCESS'], true)) {
            $tenant = $this->resolveTenant($transaction, $cached);
            return response()->json([
                'success'     => true,
                'status'      => 'SUCCESSFUL',
                'transaction' => $this->formatTransactionPayload($transaction, $cached, [], $tenant),
            ]);
        }

        $requestedStatus = strtoupper((string) $request->input('status', 'FAILED'));
        $finalStatus = in_array($requestedStatus, ['FAILED', 'TIMEOUT', 'CANCELLED', 'REJECTED'], true)
            ? $requestedStatus
            : 'FAILED';

        $reasonInput = trim((string) $request->input('reason', ''));
        $reason = $this->formatUserFailureMessage(
            $reasonInput !== '' ? $reasonInput : 'The Mobile Money payment timed out before confirmation.'
        );

        $clientRef   = $transaction?->client_ref ?? ($cached['client_ref'] ?? $reference);
        $referenceId = $transaction?->reference_id ?? ($cached['reference_id'] ?? $reference);

        if ($transaction && $transaction->isPending()) {
            try {
                $transaction->update([
                    'status'         => $finalStatus,
                    'failure_reason' => $reason,
                ]);
            } catch (Exception $e) {}
        }

        if ($cached && strtoupper((string) ($cached['status'] ?? 'PENDING')) === 'PENDING') {
            $cached['status']         = $finalStatus;
            $cached['failure_reason'] = $reason;
            $this->saveCachedTransaction($referenceId, $clientRef, $cached);
        }

        $this->logFailedPaymentAudit($transaction?->fresh(), $cached, $reason);

        return response()->json([
            'success'     => true,
            'status'      => $finalStatus,
            'message'     => $reason,
            'transaction' => $this->formatTransactionPayload($transaction?->fresh(), $cached),
        ]);
    }

    /**
     * POST /api/nexumpay/webhook
     * Receives asynchronous callback notifications from NexumPay (`call_back_url`).
     */
    public function webhook(Request $request)
    {
        Log::info('NexumPay Webhook Received', [
            'payload' => $request->all(),
            'headers' => $request->headers->all(),
        ]);

        $payload = $request->all();
        $details = $payload['details'] ?? $payload;

        $clientRef = $details['client_ref']
            ?? $details['reference']
            ?? $payload['client_ref']
            ?? $payload['reference']
            ?? null;

        if (!$clientRef) {
            return response()->json(['status' => 'Fail', 'message' => 'Missing client_ref or reference'], 400);
        }

        $transaction = null;
        try {
            $transaction = NexumPayTransaction::where('client_ref', $clientRef)
                ->orWhere('reference_id', $clientRef)
                ->first();
        } catch (Exception $e) {}

        $cached = $this->getCachedTransaction($clientRef);

        if (!$transaction && !$cached) {
            Log::warning("NexumPay Webhook: Transaction not found for reference {$clientRef}");
            return response()->json(['status' => 'Fail', 'message' => 'Transaction not found'], 404);
        }

        $jobPayload = [
            'reference_id'   => $transaction?->reference_id ?? ($cached['reference_id'] ?? $clientRef),
            'client_ref'     => $transaction?->client_ref ?? ($cached['client_ref'] ?? $clientRef),
            'tenant_id'      => $transaction?->tenant_id ?? ($cached['tenant_id'] ?? null),
            'user_id'        => $transaction?->user_id ?? ($cached['user_id'] ?? null),
            'customer_name'  => $transaction?->customer_name ?? ($cached['customer_name'] ?? ''),
            'customer_email' => $transaction?->customer_email ?? ($cached['customer_email'] ?? ''),
            'business_name'  => $transaction?->business_name ?? ($cached['business_name'] ?? ''),
            'phone_number'   => $transaction?->phone_number ?? ($cached['customer_phone'] ?? ''),
            'msisdn'         => $transaction?->msisdn ?? ($cached['msisdn'] ?? ''),
            'network'        => $transaction?->network ?? ($cached['network'] ?? 'MTN'),
            'plan_id'        => $transaction?->plan_id ?? ($cached['plan_id'] ?? 'business'),
            'plan_name'      => $transaction?->plan_name ?? ($cached['plan_name'] ?? 'Business Plan'),
            'billing_cycle'  => $transaction?->billing_cycle ?? ($cached['billing_cycle'] ?? 'monthly'),
            'amount'         => (float) ($transaction?->amount ?? ($cached['amount'] ?? 0)),
            'narration'      => $transaction?->narration ?? 'Catalog Plus Subscription',
        ];

        ProcessNexumPayPaymentJob::dispatch($jobPayload, 'webhook', $payload);

        return response()->json(['status' => 'OK', 'queued' => true, 'message' => 'Webhook queued for processing']);
    }

    /**
     * Ensure the authenticated user belongs to the tenant that owns this transaction.
     */
    protected function userCanAccessTransaction(
        Request $request,
        ?NexumPayTransaction $transaction,
        ?array $cached
    ): bool {
        $user = $request->user();
        if (!$user) {
            return false;
        }
        if (method_exists($user, 'hasRole') && $user->hasRole('developer')) {
            return true;
        }

        $txTenantId = $transaction?->tenant_id ?? ($cached['tenant_id'] ?? null);
        if ($txTenantId !== null) {
            return (int) $txTenantId === (int) $user->tenant_id;
        }

        $txUserId = $transaction?->user_id ?? ($cached['user_id'] ?? null);
        return $txUserId !== null && (int) $txUserId === (int) $user->id;
    }

    /**
     * Atomically transition a pending transaction to SUCCESSFUL and extend/activate subscription once.
     */
    protected function finalizeSuccessfulTransaction(
        ?NexumPayTransaction &$transaction,
        ?array &$cached,
        array $txUpdates,
        array $cacheUpdates
    ): ?Tenant {
        $shouldActivate = false;

        if ($transaction) {
            try {
                if (array_key_exists('raw_response', $txUpdates) && is_array($txUpdates['raw_response'])) {
                    $txUpdates['raw_response'] = json_encode($txUpdates['raw_response']);
                }
                if (array_key_exists('webhook_payload', $txUpdates) && is_array($txUpdates['webhook_payload'])) {
                    $txUpdates['webhook_payload'] = json_encode($txUpdates['webhook_payload']);
                }

                $affected = NexumPayTransaction::where('id', $transaction->id)
                    ->whereNotIn('status', ['SUCCESSFUL', 'SUCCESS'])
                    ->update($txUpdates);

                $transaction    = $transaction->fresh();
                $shouldActivate = ($affected > 0);
            } catch (Exception $e) {
                Log::warning('NexumPay: Atomic transaction update failed: ' . $e->getMessage());
            }
        }

        if ($cached) {
            $cacheStatus = strtoupper((string) ($cached['status'] ?? 'PENDING'));
            if (!$transaction && !in_array($cacheStatus, ['SUCCESSFUL', 'SUCCESS'], true) && empty($cached['subscription_activated'])) {
                $shouldActivate = true;
            }
            if (!in_array($cacheStatus, ['SUCCESSFUL', 'SUCCESS'], true)) {
                $cached = array_merge($cached, $cacheUpdates);
                $cached['status']                 = 'SUCCESSFUL';
                $cached['subscription_activated'] = true;
                $this->saveCachedTransaction(
                    $cached['reference_id'] ?? ($transaction?->reference_id ?? ''),
                    $cached['client_ref'] ?? ($transaction?->client_ref ?? ''),
                    $cached
                );
            }
        }

        if ($shouldActivate) {
            return $this->activateSubscription($transaction, $cached);
        }

        return $this->resolveTenant($transaction, $cached);
    }

    /**
     * Locate the Tenant linked to a NexumPay transaction by tenant_id or customer_email.
     */
    protected function resolveTenant(
        ?NexumPayTransaction $transaction,
        ?array $cached,
        bool $lockForUpdate = false
    ): ?Tenant {
        $tenantId      = $transaction?->tenant_id ?? ($cached['tenant_id'] ?? null);
        $customerEmail = $transaction?->customer_email ?? ($cached['customer_email'] ?? null);

        try {
            if ($tenantId) {
                $query = Tenant::where('id', $tenantId);
                if ($lockForUpdate) {
                    $query->lockForUpdate();
                }
                $tenant = $query->first();
                if ($tenant) {
                    return $tenant;
                }
            }

            if (!empty($customerEmail)) {
                $query = Tenant::whereRaw('LOWER(email) = ?', [strtolower(trim($customerEmail))]);
                if ($lockForUpdate) {
                    $query->lockForUpdate();
                }
                return $query->first();
            }
        } catch (Exception $e) {
            Log::warning('NexumPay: Could not resolve tenant: ' . $e->getMessage());
        }

        return null;
    }

    /**
     * Activate or extend the Tenant's subscription upon successful payment.
     */
    protected function activateSubscription(?NexumPayTransaction $transaction, ?array $cached): ?Tenant
    {
        $customerEmail = $transaction?->customer_email ?? ($cached['customer_email'] ?? null);
        $planId        = strtolower(trim((string) ($transaction?->plan_id ?? ($cached['plan_id'] ?? 'business'))));
        $billingCycle  = $transaction?->billing_cycle ?? ($cached['billing_cycle'] ?? 'monthly');
        $txKey         = $transaction?->reference_id ?? ($cached['reference_id'] ?? $transaction?->client_ref ?? ($cached['client_ref'] ?? null));

        if ($txKey) {
            try {
                if (!Cache::add('nexumpay_sub_applied_' . $txKey, true, now()->addDays(30))) {
                    return $this->resolveTenant($transaction, $cached);
                }
            } catch (Exception $e) {}
        }

        $durationDays = Tenant::durationDaysForCycle($billingCycle);
        $updatedTenant = null;
        $resolvedExpiry = now()->addDays($durationDays);

        try {
            $updatedTenant = DB::transaction(function () use ($transaction, $cached, $planId, $billingCycle) {
                $tenant = $this->resolveTenant($transaction, $cached, true);
                if (!$tenant) {
                    return null;
                }

                $tenant->applySubscriptionPurchase($planId, $billingCycle);
                return $tenant->fresh();
            });
        } catch (Exception $e) {
            Log::warning('NexumPay: Could not update tenant subscription columns: ' . $e->getMessage());
        }

        if ($updatedTenant) {
            $resolvedExpiry = $updatedTenant->subscription_expires_at ?? $resolvedExpiry;
            Log::info("NexumPay: Activated/extended {$planId} ({$billingCycle}) subscription for Tenant #{$updatedTenant->id} until {$resolvedExpiry}");
        } elseif ($customerEmail) {
            try {
                $cacheKey = 'nexumpay_paid_sub_' . strtolower(trim($customerEmail));
                $existingPaid = Cache::get($cacheKey);
                $existingPlanSlug = SubscriptionService::slugForPlan((string) ($existingPaid['subscription_plan'] ?? ''));
                $targetPlanSlug   = SubscriptionService::slugForPlan($planId) ?: $planId;
                if (
                    is_array($existingPaid)
                    && $existingPlanSlug !== null
                    && $existingPlanSlug === $targetPlanSlug
                    && !empty($existingPaid['subscription_expires_at'])
                ) {
                    $cachedExpiry = Carbon::parse($existingPaid['subscription_expires_at']);
                    if ($cachedExpiry->greaterThan(now())) {
                        $resolvedExpiry = $cachedExpiry->copy()->addDays($durationDays);
                    }
                }
            } catch (Exception $e) {}
        }

        if ($customerEmail) {
            try {
                Cache::put('nexumpay_paid_sub_' . strtolower(trim($customerEmail)), [
                    'subscription_plan'       => $planId,
                    'subscription_status'     => 'active',
                    'subscription_expires_at' => $resolvedExpiry->toDateTimeString(),
                    'billing_cycle'           => $billingCycle,
                ], now()->addDays(7));
            } catch (Exception $e) {}
        }

        return $updatedTenant;
    }

    /**
     * Format unified transaction payload for the frontend Checkout UI.
     */
    protected function formatTransactionPayload(
        ?NexumPayTransaction $transaction,
        ?array $cached,
        array $gatewayDetails = [],
        ?Tenant $tenant = null
    ): array {
        $referenceId = $transaction?->reference_id ?? ($cached['reference_id'] ?? '');
        $clientRef   = $transaction?->client_ref ?? ($cached['client_ref'] ?? '');
        $internalRef = $transaction?->internal_ref
            ?? ($gatewayDetails['internal_ref'] ?? ($cached['internal_ref'] ?? null));

        $phone = $gatewayDetails['source_mobile']
            ?? $transaction?->phone_number
            ?? ($cached['customer_phone'] ?? '');

        return [
            'reference_id'             => $referenceId,
            'client_ref'               => $clientRef,
            'external_id'              => $clientRef,
            'internal_ref'             => $internalRef,
            'financial_transaction_id' => $internalRef,
            'status'                   => $transaction?->status ?? ($cached['status'] ?? 'PENDING'),
            'plan_id'                  => $transaction?->plan_id ?? ($cached['plan_id'] ?? 'business'),
            'plan_name'                => $transaction?->plan_name ?? ($cached['plan_name'] ?? 'Business Plan'),
            'billing_cycle'            => $transaction?->billing_cycle ?? ($cached['billing_cycle'] ?? 'monthly'),
            'amount'                   => (float) ($transaction?->amount ?? ($cached['amount'] ?? 0)),
            'currency'                 => 'UGX',
            'charge'                   => $gatewayDetails['charge'] ?? ($transaction?->charge ?? ($cached['charge'] ?? '0.00')),
            'customer_name'            => $transaction?->customer_name ?? ($cached['customer_name'] ?? ''),
            'customer_email'           => $transaction?->customer_email ?? ($cached['customer_email'] ?? ''),
            'customer_phone'           => $phone,
            'network'                  => $transaction?->network ?? ($cached['network'] ?? $this->nexumPay->detectNetwork((string) $phone)),
            'failure_reason'           => $transaction?->failure_reason ?? ($cached['failure_reason'] ?? null),
            'transaction_date'         => $gatewayDetails['transaction_date']
                ?? ($transaction?->transaction_date?->format('Y-m-d H:i:s') ?? ($cached['transaction_date'] ?? now()->format('Y-m-d H:i:s'))),
            'tenant_subscription'      => $tenant ? [
                'subscription_plan'       => $tenant->subscription_plan,
                'subscription_status'     => $tenant->subscription_status,
                'subscription_expires_at' => $tenant->subscription_expires_at,
                'is_subscription_expired' => $tenant->isSubscriptionExpired(),
                'remaining_days'          => $tenant->remainingSubscriptionDays(),
                'enabled_modules'         => $tenant->enabled_modules,
                'plan_limits'             => $tenant->plan_limits,
            ] : null,
        ];
    }

    protected function formatUserFailureMessage(?string $reason): string
    {
        $clean = trim((string) $reason);
        if ($clean === '') {
            return 'Payment failed. Please try again later.';
        }

        if (!preg_match('/try again later/i', $clean)) {
            $clean = rtrim($clean, '. ') . '. Please try again later.';
        }

        return $clean;
    }

    protected function logFailedPaymentAudit(?NexumPayTransaction $transaction, ?array $cached, string $reason): void
    {
        try {
            $customerName = $transaction?->customer_name ?? ($cached['customer_name'] ?? 'Customer');
            $businessName = $transaction?->business_name ?? ($cached['business_name'] ?? '');
            $planName     = $transaction?->plan_name ?? ($cached['plan_name'] ?? 'Subscription');
            $amount       = (float) ($transaction?->amount ?? ($cached['amount'] ?? 0));
            $phone        = $transaction?->phone_number ?? ($cached['customer_phone'] ?? '');

            AuditLogService::log(
                'payment.failed',
                "Failed NexumPay payment of UGX " . number_format($amount) . " for {$planName} by {$customerName}" . ($businessName ? " ({$businessName})" : ''),
                [
                    'actor_id'    => $transaction?->user_id ?? ($cached['user_id'] ?? null),
                    'tenant_id'   => $transaction?->tenant_id ?? ($cached['tenant_id'] ?? null),
                    'target_type' => NexumPayTransaction::class,
                    'target_id'   => $transaction?->id,
                    'properties'  => [
                        'gateway'        => 'nexumpay',
                        'reference_id'   => $transaction?->reference_id ?? ($cached['reference_id'] ?? null),
                        'client_ref'     => $transaction?->client_ref ?? ($cached['client_ref'] ?? null),
                        'customer_name'  => $customerName,
                        'customer_email' => $transaction?->customer_email ?? ($cached['customer_email'] ?? null),
                        'phone'          => $phone,
                        'plan_id'        => $transaction?->plan_id ?? ($cached['plan_id'] ?? null),
                        'plan_name'      => $planName,
                        'amount'         => $amount,
                        'failure_reason' => $reason,
                    ],
                ]
            );
        } catch (Exception $e) {
            // Never block payment flow on audit logging
        }
    }

    protected function saveCachedTransaction(string $referenceId, string $clientRef, array $data): void
    {
        try {
            Cache::put('nexumpay_tx_' . $referenceId, $data, 3600);
            Cache::put('nexumpay_tx_' . $clientRef, $data, 3600);
        } catch (Exception $e) {}
    }

    protected function getCachedTransaction(string $reference): ?array
    {
        try {
            return Cache::get('nexumpay_tx_' . $reference);
        } catch (Exception $e) {
            return null;
        }
    }
}
