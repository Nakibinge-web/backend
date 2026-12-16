<?php

namespace App\Http\Controllers\Developer;

use App\Http\Controllers\Controller;
use App\Models\MomoTransaction;
use App\Models\NexumPayTransaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

class DeveloperPaymentController extends Controller
{
    public const FAILED_STATUSES = ['FAILED', 'FAIL', 'REJECTED', 'TIMEOUT', 'CANCELLED', 'CANCELED'];
    public const SUCCESS_STATUSES = ['SUCCESSFUL', 'SUCCESS', 'COMPLETED', 'OK'];

    /**
     * List unified subscription payment transactions (NexumPay + MTN MoMo) for developers,
     * with first-class filtering for failed payment attempts.
     *
     * GET /api/developer/payments
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status'    => ['nullable', 'string', 'in:failed,successful,pending,all'],
            'gateway'   => ['nullable', 'string', 'in:nexumpay,momo,all'],
            'plan'      => ['nullable', 'string', 'max:50'],
            'search'    => ['nullable', 'string', 'max:255'],
            'date_from' => ['nullable', 'date'],
            'date_to'   => ['nullable', 'date'],
            'page'      => ['nullable', 'integer', 'min:1'],
            'per_page'  => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $all = self::fetchUnifiedTransactions();

        $twentyFourHoursAgo = now()->subHours(24)->getTimestamp();
        $summary = [
            'total'      => count($all),
            'failed'     => 0,
            'failed_24h' => 0,
            'successful' => 0,
            'pending'    => 0,
        ];

        foreach ($all as $item) {
            if ($item['status_category'] === 'failed') {
                $summary['failed']++;
                if ($item['_sort_ts'] >= $twentyFourHoursAgo) {
                    $summary['failed_24h']++;
                }
            } elseif ($item['status_category'] === 'successful') {
                $summary['successful']++;
            } else {
                $summary['pending']++;
            }
        }

        $statusFilter  = strtolower((string) ($validated['status'] ?? ''));
        $gatewayFilter = strtolower((string) ($validated['gateway'] ?? ''));
        $planFilter    = strtolower(trim((string) ($validated['plan'] ?? '')));
        $search        = strtolower(trim((string) ($validated['search'] ?? '')));
        $dateFromTs    = !empty($validated['date_from']) ? Carbon::parse($validated['date_from'])->startOfDay()->getTimestamp() : null;
        $dateToTs      = !empty($validated['date_to']) ? Carbon::parse($validated['date_to'])->endOfDay()->getTimestamp() : null;

        $filtered = array_values(array_filter($all, function (array $row) use (
            $statusFilter,
            $gatewayFilter,
            $planFilter,
            $search,
            $dateFromTs,
            $dateToTs
        ) {
            if ($statusFilter !== '' && $statusFilter !== 'all' && $row['status_category'] !== $statusFilter) {
                return false;
            }
            if ($gatewayFilter !== '' && $gatewayFilter !== 'all' && $row['gateway'] !== $gatewayFilter) {
                return false;
            }
            if ($planFilter !== '') {
                $planHaystack = strtolower(($row['plan_id'] ?? '') . ' ' . ($row['plan_name'] ?? ''));
                if (!str_contains($planHaystack, $planFilter)) {
                    return false;
                }
            }
            if ($dateFromTs !== null && $row['_sort_ts'] < $dateFromTs) {
                return false;
            }
            if ($dateToTs !== null && $row['_sort_ts'] > $dateToTs) {
                return false;
            }
            if ($search !== '') {
                $haystack = strtolower(implode(' ', array_filter([
                    $row['customer_name'] ?? '',
                    $row['customer_email'] ?? '',
                    $row['business_name'] ?? '',
                    $row['tenant_name'] ?? '',
                    $row['phone_number'] ?? '',
                    $row['reference_id'] ?? '',
                    $row['client_ref'] ?? '',
                    $row['plan_name'] ?? '',
                    $row['failure_reason'] ?? '',
                    $row['status'] ?? '',
                ])));
                if (!str_contains($haystack, $search)) {
                    return false;
                }
            }

            return true;
        }));

        $perPage = (int) ($validated['per_page'] ?? 25);
        $page    = (int) ($validated['page'] ?? 1);
        $total   = count($filtered);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $offset  = ($page - 1) * $perPage;
        $paged   = array_slice($filtered, $offset, $perPage);

        $data = array_map(function (array $row) {
            unset($row['_sort_ts']);
            return $row;
        }, $paged);

        return response()->json([
            'success'    => true,
            'data'       => $data,
            'summary'    => $summary,
            'pagination' => [
                'current_page' => $page,
                'per_page'     => $perPage,
                'total'        => $total,
                'last_page'    => $lastPage,
            ],
        ]);
    }

    /**
     * Summary + recent failed payment attempts for the Developer Dashboard overview.
     */
    public static function getDashboardPaymentStats(int $recentLimit = 6): array
    {
        $all = self::fetchUnifiedTransactions();
        $twentyFourHoursAgo = now()->subHours(24)->getTimestamp();

        $summary = [
            'total'      => count($all),
            'failed'     => 0,
            'failed_24h' => 0,
            'successful' => 0,
            'pending'    => 0,
        ];

        $recentFailed = [];

        foreach ($all as $item) {
            if ($item['status_category'] === 'failed') {
                $summary['failed']++;
                if ($item['_sort_ts'] >= $twentyFourHoursAgo) {
                    $summary['failed_24h']++;
                }
                if (count($recentFailed) < $recentLimit) {
                    $copy = $item;
                    unset($copy['_sort_ts']);
                    $recentFailed[] = $copy;
                }
            } elseif ($item['status_category'] === 'successful') {
                $summary['successful']++;
            } else {
                $summary['pending']++;
            }
        }

        return [
            'summary'               => $summary,
            'recent_failed_payments'=> $recentFailed,
        ];
    }

    /**
     * Collect and normalize payment transactions across NexumPay and MTN MoMo, sorted newest-first.
     */
    public static function fetchUnifiedTransactions(): array
    {
        $rows = [];

        try {
            if (Schema::hasTable('nexumpay_transactions')) {
                $nxpRows = NexumPayTransaction::with('tenant:id,name,email')
                    ->orderByDesc('id')
                    ->limit(500)
                    ->get();

                foreach ($nxpRows as $tx) {
                    $rawStatus = strtoupper((string) $tx->status);
                    $rows[] = [
                        'id'              => 'nexumpay-' . $tx->id,
                        'record_id'       => $tx->id,
                        'gateway'         => 'nexumpay',
                        'gateway_label'   => 'NexumPay',
                        'reference_id'    => $tx->reference_id,
                        'client_ref'      => $tx->client_ref,
                        'tenant_id'       => $tx->tenant_id,
                        'tenant_name'     => $tx->tenant?->name,
                        'business_name'   => $tx->business_name ?: ($tx->tenant?->name ?: $tx->customer_name),
                        'customer_name'   => $tx->customer_name,
                        'customer_email'  => $tx->customer_email,
                        'phone_number'    => $tx->phone_number ?: $tx->msisdn,
                        'network'         => $tx->network ?: 'Mobile Money',
                        'plan_id'         => $tx->plan_id,
                        'plan_name'       => $tx->plan_name ?: ucfirst((string) $tx->plan_id),
                        'billing_cycle'   => $tx->billing_cycle ?: 'monthly',
                        'amount'          => (float) $tx->amount,
                        'currency'        => $tx->currency ?: 'UGX',
                        'status'          => $rawStatus,
                        'status_category' => self::categorizeStatus($rawStatus),
                        'failure_reason'  => $tx->failure_reason,
                        'created_at'      => $tx->created_at?->toIso8601String(),
                        'updated_at'      => $tx->updated_at?->toIso8601String(),
                        '_sort_ts'        => $tx->created_at?->getTimestamp() ?? 0,
                    ];
                }
            }
        } catch (\Throwable $e) {
            // Optional table resilience
        }

        try {
            if (Schema::hasTable('momo_transactions')) {
                $momoRows = MomoTransaction::with('tenant:id,name,email')
                    ->orderByDesc('id')
                    ->limit(500)
                    ->get();

                foreach ($momoRows as $tx) {
                    $rawStatus = strtoupper((string) $tx->status);
                    $rows[] = [
                        'id'              => 'momo-' . $tx->id,
                        'record_id'       => $tx->id,
                        'gateway'         => 'momo',
                        'gateway_label'   => 'MTN MoMo',
                        'reference_id'    => $tx->reference_id,
                        'client_ref'      => $tx->external_id,
                        'tenant_id'       => $tx->tenant_id,
                        'tenant_name'     => $tx->tenant?->name,
                        'business_name'   => $tx->tenant?->name ?: $tx->customer_name,
                        'customer_name'   => $tx->customer_name,
                        'customer_email'  => $tx->customer_email,
                        'phone_number'    => $tx->customer_phone,
                        'network'         => 'MTN Mobile Money',
                        'plan_id'         => $tx->plan_id,
                        'plan_name'       => $tx->plan_name ?: ucfirst((string) $tx->plan_id),
                        'billing_cycle'   => $tx->billing_cycle ?: 'monthly',
                        'amount'          => (float) $tx->amount,
                        'currency'        => $tx->currency ?: 'UGX',
                        'status'          => $rawStatus,
                        'status_category' => self::categorizeStatus($rawStatus),
                        'failure_reason'  => $tx->failure_reason,
                        'created_at'      => $tx->created_at?->toIso8601String(),
                        'updated_at'      => $tx->updated_at?->toIso8601String(),
                        '_sort_ts'        => $tx->created_at?->getTimestamp() ?? 0,
                    ];
                }
            }
        } catch (\Throwable $e) {
            // Optional table resilience
        }

        usort($rows, function (array $a, array $b) {
            if ($b['_sort_ts'] !== $a['_sort_ts']) {
                return $b['_sort_ts'] <=> $a['_sort_ts'];
            }
            return ($b['record_id'] ?? 0) <=> ($a['record_id'] ?? 0);
        });

        return $rows;
    }

    public static function categorizeStatus(string $status): string
    {
        $upper = strtoupper(trim($status));
        if (in_array($upper, self::FAILED_STATUSES, true)) {
            return 'failed';
        }
        if (in_array($upper, self::SUCCESS_STATUSES, true)) {
            return 'successful';
        }
        return 'pending';
    }
}
