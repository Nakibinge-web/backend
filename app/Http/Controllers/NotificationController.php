<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    /**
     * Ultra-lightweight summary for the dashboard notification bell (< 1 KB).
     * Replaces downloading the full products/sales/purchases collections every 30s,
     * saving 95%+ mobile data over a full workday.
     *
     * GET /api/notifications/summary
     */
    public function summary(Request $request): JsonResponse
    {
        $lowStockExpr = 'stock <= CASE WHEN reorder_level IS NULL OR reorder_level = 0 THEN 10 ELSE reorder_level END';

        $lowStockCount = Product::query()
            ->whereRaw($lowStockExpr)
            ->count();

        $lowStock = Product::query()
            ->select(['id', 'name', 'stock', 'unit', 'reorder_level'])
            ->whereRaw($lowStockExpr)
            ->orderBy('stock')
            ->orderBy('id')
            ->limit(5)
            ->get();

        $recentSales = Sale::query()
            ->select(['id', 'customer_id', 'total_amount', 'sale_date', 'created_at'])
            ->with(['customer:id,name'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(3)
            ->get();

        $recentPurchases = Purchase::query()
            ->select(['id', 'supplier_id', 'total_amount', 'purchase_date', 'created_at'])
            ->with(['supplier:id,name'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(3)
            ->get();

        return response()->json([
            'success' => true,
            'data'    => [
                'low_stock_count'  => (int) $lowStockCount,
                'low_stock'        => $lowStock,
                'recent_sales'     => $recentSales,
                'recent_purchases' => $recentPurchases,
            ],
        ]);
    }
}
