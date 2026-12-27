<?php

namespace App\Services\Ai;

use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sale;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class BusinessContextBuilder
{
    public function __construct(private PromptSecurityService $security)
    {
    }

    /**
     * Build a sanitized text snapshot from the tenant's live business data
     * using SQL aggregates and indexed lookups instead of full-table hydration.
     */
    public function buildForTenant(int|string $tenantId): string
    {
        $now = Carbon::now();

        $salesSummary     = $this->buildSalesSummary($tenantId, $now);
        $purchasesSummary = $this->buildPurchasesSummary($tenantId, $now);
        $inventorySummary = $this->buildInventorySummary($tenantId);
        $topProductsStr   = $this->buildTopProductsSummary($tenantId);
        $monthlyTrendStr  = implode(', ', $this->buildMonthlyTrend($tenantId, $now));

        $grossProfit = $salesSummary['this_month_total'] - $purchasesSummary['this_month_total'];

        return <<<CONTEXT
DATE: {$now->toDateString()}

SALES SUMMARY:
- Today: UGX {$this->fmt($salesSummary['today_total'])} ({$salesSummary['today_count']} transactions)
- This week: UGX {$this->fmt($salesSummary['this_week_total'])} ({$salesSummary['this_week_count']} transactions)
- This month: UGX {$this->fmt($salesSummary['this_month_total'])} ({$salesSummary['this_month_count']} transactions)
- Last month: UGX {$this->fmt($salesSummary['last_month_total'])} ({$salesSummary['last_month_count']} transactions)
- All-time total sales: UGX {$this->fmt($salesSummary['all_time_total'])} ({$salesSummary['all_time_count']} transactions)

MONTHLY REVENUE TREND (last 6 months):
{$monthlyTrendStr}

PURCHASES (this month): UGX {$this->fmt($purchasesSummary['this_month_total'])} ({$purchasesSummary['this_month_count']} purchase orders)
ESTIMATED GROSS PROFIT (this month): UGX {$this->fmt($grossProfit)}

INVENTORY:
- Total products: {$inventorySummary['total_count']}
- Low stock items ({$inventorySummary['low_stock_count']}):
{$inventorySummary['low_stock_str']}
- Out of stock ({$inventorySummary['out_of_stock_count']}):
{$inventorySummary['out_of_stock_str']}

TOP 5 PRODUCTS BY ALL-TIME REVENUE:
{$topProductsStr}
CONTEXT;
    }

    /**
     * Compute all sales time-window totals & counts in a single SQL aggregate query.
     *
     * @return array<string, float|int>
     */
    private function buildSalesSummary(int|string $tenantId, Carbon $now): array
    {
        $todayStart     = $now->toDateString();
        $tomorrowStart  = $now->copy()->addDay()->toDateString();
        $weekStart      = $now->copy()->startOfWeek()->toDateString();
        $nextWeekStart  = $now->copy()->endOfWeek()->addDay()->toDateString();
        $monthStart     = $now->copy()->startOfMonth()->toDateString();
        $nextMonthStart = $now->copy()->startOfMonth()->addMonth()->toDateString();
        $lastMonthStart = $now->copy()->startOfMonth()->subMonth()->toDateString();

        $agg = Sale::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN sale_date >= ? AND sale_date < ? THEN total_amount ELSE 0 END), 0) as today_total, '
                . 'SUM(CASE WHEN sale_date >= ? AND sale_date < ? THEN 1 ELSE 0 END) as today_count, '
                . 'COALESCE(SUM(CASE WHEN sale_date >= ? AND sale_date < ? THEN total_amount ELSE 0 END), 0) as this_week_total, '
                . 'SUM(CASE WHEN sale_date >= ? AND sale_date < ? THEN 1 ELSE 0 END) as this_week_count, '
                . 'COALESCE(SUM(CASE WHEN sale_date >= ? AND sale_date < ? THEN total_amount ELSE 0 END), 0) as this_month_total, '
                . 'SUM(CASE WHEN sale_date >= ? AND sale_date < ? THEN 1 ELSE 0 END) as this_month_count, '
                . 'COALESCE(SUM(CASE WHEN sale_date >= ? AND sale_date < ? THEN total_amount ELSE 0 END), 0) as last_month_total, '
                . 'SUM(CASE WHEN sale_date >= ? AND sale_date < ? THEN 1 ELSE 0 END) as last_month_count, '
                . 'COALESCE(SUM(total_amount), 0) as all_time_total, '
                . 'COUNT(*) as all_time_count',
                [
                    $todayStart, $tomorrowStart,
                    $todayStart, $tomorrowStart,
                    $weekStart, $nextWeekStart,
                    $weekStart, $nextWeekStart,
                    $monthStart, $nextMonthStart,
                    $monthStart, $nextMonthStart,
                    $lastMonthStart, $monthStart,
                    $lastMonthStart, $monthStart,
                ]
            )
            ->first();

        return [
            'today_total'      => (float) ($agg->today_total ?? 0),
            'today_count'      => (int) ($agg->today_count ?? 0),
            'this_week_total'  => (float) ($agg->this_week_total ?? 0),
            'this_week_count'  => (int) ($agg->this_week_count ?? 0),
            'this_month_total' => (float) ($agg->this_month_total ?? 0),
            'this_month_count' => (int) ($agg->this_month_count ?? 0),
            'last_month_total' => (float) ($agg->last_month_total ?? 0),
            'last_month_count' => (int) ($agg->last_month_count ?? 0),
            'all_time_total'   => (float) ($agg->all_time_total ?? 0),
            'all_time_count'   => (int) ($agg->all_time_count ?? 0),
        ];
    }

    /**
     * Aggregate monthly revenue for the last 6 months in SQL using the (tenant_id, sale_date) index.
     *
     * @return array<int, string>
     */
    private function buildMonthlyTrend(int|string $tenantId, Carbon $now): array
    {
        $windowStart    = $now->copy()->startOfMonth()->subMonths(5)->toDateString();
        $nextMonthStart = $now->copy()->startOfMonth()->addMonth()->toDateString();

        $totalsByMonth = Sale::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('sale_date', '>=', $windowStart)
            ->where('sale_date', '<', $nextMonthStart)
            ->selectRaw('SUBSTR(sale_date, 1, 7) as ym, COALESCE(SUM(total_amount), 0) as total')
            ->groupByRaw('SUBSTR(sale_date, 1, 7)')
            ->pluck('total', 'ym');

        $monthlyTrend = [];
        for ($i = 5; $i >= 0; $i--) {
            $month = $now->copy()->startOfMonth()->subMonths($i);
            $ym    = $month->format('Y-m');
            $label = $month->format('M Y');
            $total = (float) ($totalsByMonth[$ym] ?? 0);
            $monthlyTrend[] = "{$label}: UGX " . number_format($total, 0);
        }

        return $monthlyTrend;
    }

    /**
     * Compute current-month purchases total & count in a single indexed SQL query.
     *
     * @return array<string, float|int>
     */
    private function buildPurchasesSummary(int|string $tenantId, Carbon $now): array
    {
        $monthStart     = $now->copy()->startOfMonth()->toDateString();
        $nextMonthStart = $now->copy()->startOfMonth()->addMonth()->toDateString();

        $agg = Purchase::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('purchase_date', '>=', $monthStart)
            ->where('purchase_date', '<', $nextMonthStart)
            ->selectRaw('COALESCE(SUM(total_amount), 0) as total, COUNT(*) as cnt')
            ->first();

        return [
            'this_month_total' => (float) ($agg->total ?? 0),
            'this_month_count' => (int) ($agg->cnt ?? 0),
        ];
    }

    /**
     * Count total products and fetch only low-stock / out-of-stock rows instead of hydrating every product.
     *
     * @return array<string, mixed>
     */
    private function buildInventorySummary(int|string $tenantId): array
    {
        $totalCount = Product::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->count();

        $alertProducts = Product::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where(function ($q) {
                $q->where('stock', '<=', 0)
                    ->orWhereColumn('stock', '<=', 'reorder_level');
            })
            ->get(['name', 'stock', 'reorder_level']);

        $lowStock   = $alertProducts->filter(fn($p) => $p->stock <= $p->reorder_level && $p->stock > 0);
        $outOfStock = $alertProducts->filter(fn($p) => $p->stock <= 0);

        return [
            'total_count'        => $totalCount,
            'low_stock_count'    => $lowStock->count(),
            'low_stock_str'      => $lowStock->map(
                fn($p) => '  - ' . $this->security->sanitizeUntrustedData((string) $p->name) . ": {$p->stock} left (reorder at {$p->reorder_level})"
            )->implode("\n") ?: '  None',
            'out_of_stock_count' => $outOfStock->count(),
            'out_of_stock_str'   => $outOfStock->map(
                fn($p) => '  - ' . $this->security->sanitizeUntrustedData((string) $p->name)
            )->implode("\n") ?: '  None',
        ];
    }

    /**
     * Compute top 5 products by all-time revenue directly in SQL instead of loading all sale_items.
     */
    private function buildTopProductsSummary(int|string $tenantId): string
    {
        $topRows = DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->leftJoin('products', 'products.id', '=', 'sale_items.product_id')
            ->where('sales.tenant_id', $tenantId)
            ->groupBy('sale_items.product_id', 'products.name')
            ->selectRaw('sale_items.product_id, products.name as product_name, COALESCE(SUM(sale_items.subtotal), 0) as revenue, COALESCE(SUM(sale_items.quantity), 0) as qty')
            ->orderByDesc('revenue')
            ->limit(5)
            ->get();

        return $topRows->map(function ($row) {
            $rawName = $row->product_name ?? "Product #{$row->product_id}";
            $safeName = $this->security->sanitizeUntrustedData((string) $rawName);
            return "  - {$safeName}: UGX " . number_format((float) $row->revenue, 0) . ' (' . (int) $row->qty . ' units)';
        })->implode("\n") ?: '  None';
    }

    private function fmt(float $amount): string
    {
        return number_format($amount, 0);
    }
}
