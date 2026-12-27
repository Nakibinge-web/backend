<?php

namespace App\Http\Controllers;

use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Product;
use App\Models\Category;
use App\Models\StockMovement;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class PurchaseController extends Controller
{
    /**
     * Build the two-letter SKU prefix from the product name (matching ProductController).
     */
    private function skuPrefix(string $name): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', $name));
        if (strlen($clean) === 0) {
            return 'XX';
        }

        $words = explode(' ', $clean);
        if (count($words) >= 2) {
            return substr($words[0], 0, 1) . substr($words[1], 0, 1);
        }

        return mb_substr($clean, 0, 2);
    }

    /**
     * Prefetch all existing SKUs matching any of the given prefixes in a single query.
     *
     * @param  list<string>  $prefixes
     * @return array<string, true>
     */
    private function prefetchUsedSkus(array $prefixes, int $tenantId): array
    {
        $uniquePrefixes = array_values(array_unique(array_filter($prefixes, fn ($p) => $p !== '')));
        if (empty($uniquePrefixes)) {
            return [];
        }

        $used = [];
        $skus = Product::where('tenant_id', $tenantId)
            ->where(function ($q) use ($uniquePrefixes) {
                foreach ($uniquePrefixes as $prefix) {
                    $q->orWhere('sku', 'like', $prefix . '-%');
                }
            })
            ->pluck('sku');

        foreach ($skus as $existingSku) {
            if ($existingSku !== null && $existingSku !== '') {
                $used[strtolower((string) $existingSku)] = true;
            }
        }

        return $used;
    }

    /**
     * Allocate the next sequential SKU for $prefix from a preloaded SKU set (O(1) DB queries).
     *
     * @param  array<string, true>  $usedSkus
     */
    private function allocateNextSkuFromMap(string $prefix, array &$usedSkus): string
    {
        for ($n = 1; $n <= 9999; $n++) {
            $candidate = $prefix . '-' . str_pad((string) $n, 3, '0', STR_PAD_LEFT);
            $key = strtolower($candidate);
            if (!isset($usedSkus[$key])) {
                $usedSkus[$key] = true;
                return $candidate;
            }
        }

        $fallback = $prefix . '-' . uniqid();
        $usedSkus[strtolower($fallback)] = true;
        return $fallback;
    }

    /**
     * Find the next available sequential SKU for the given prefix and tenant in a single query.
     */
    private function nextSku(string $prefix, int $tenantId): string
    {
        $usedSkus = $this->prefetchUsedSkus([$prefix], $tenantId);

        return $this->allocateNextSkuFromMap($prefix, $usedSkus);
    }

    public function index(): JsonResponse
    {
        $this->authorize('viewAny', Purchase::class);

        $purchases = Purchase::with(['supplier', 'purchaseItems.product'])->orderBy('purchase_date', 'desc')->get();

        return response()->json(['success' => true, 'data' => $purchases]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Purchase::class);

        $request->validate([
            'supplier_id'                       => 'nullable|exists:suppliers,id',
            'items'                             => 'required|array|min:1',
            'items.*.product_id'                => 'nullable|exists:products,id',
            'items.*.quantity'                  => 'required|integer|min:1',
            'items.*.cost_price'                => 'required|numeric|min:0',
            // new product fields (required when product_id is absent)
            'items.*.new_product'               => 'nullable|array',
            'items.*.new_product.name'          => 'required_with:items.*.new_product|string|max:255',
            'items.*.new_product.price'         => 'required_with:items.*.new_product|numeric|min:0',
            'items.*.new_product.sku'           => 'nullable|string|max:100',
            'items.*.new_product.barcode'       => 'nullable|string|max:100',
            'items.*.new_product.qr_code'       => 'nullable|string|max:500',
            'items.*.new_product.code_type'     => 'nullable|in:barcode,qr_code',
            'items.*.new_product.unit'          => 'nullable|string|max:50',
            'items.*.new_product.category_id'   => 'nullable|exists:categories,id',
            'items.*.new_product.new_category'  => 'nullable|string|max:255',
            'items.*.new_product.supplier_id'   => 'nullable|exists:suppliers,id',
            'items.*.new_product.reorder_level' => 'nullable|numeric|min:0',
            'items.*.new_product.description'   => 'nullable|string|max:1000',
            'items.*.new_product.track_expiry'  => 'nullable|boolean',
            'items.*.new_product.manufacture_date' => 'nullable|date',
            'items.*.new_product.expiry_date'   => 'nullable|date|after_or_equal:items.*.new_product.manufacture_date',
            'images'                            => 'nullable|array',
            'images.*'                          => 'nullable|image|max:2048',
        ]);

        $items      = $request->input('items');
        $supplierId = $request->input('supplier_id') ?: null;
        $tenantId   = auth()->user()->tenant_id;

        // Validate: every item must have either product_id or new_product.name
        foreach ($items as $index => $item) {
            if (empty($item['product_id']) && empty($item['new_product']['name'])) {
                return response()->json([
                    'success' => false,
                    'message' => "Item #" . ($index + 1) . " must have either an existing product or a new product name.",
                ], 422);
            }
        }

        $newProductCount = collect($items)
            ->filter(fn ($item) => empty($item['product_id']) && !empty($item['new_product']))
            ->count();

        if ($newProductCount > 0) {
            $actor  = auth()->user();
            $tenant = $actor?->tenant;
            if ($tenant && ($quotaMsg = \App\Services\SubscriptionService::productQuotaViolation($tenant, $newProductCount, $actor))) {
                return response()->json([
                    'success' => false,
                    'code'    => 'PRODUCT_LIMIT_REACHED',
                    'message' => $quotaMsg,
                ], 403);
            }
        }

        return DB::transaction(function () use ($request, $items, $supplierId, $tenantId) {
            $createdProductIds      = [];
            $newlyCreatedCategories = [];
            $now                    = now();
            $nowDate                = $now->toDateString();

            // Batch-prefetch existing categories and SKUs needed by new products (at most 2 queries)
            $newCategoryNames = collect($items)
                ->filter(fn ($it) => empty($it['product_id']) && !empty($it['new_product']) && empty($it['new_product']['category_id']) && !empty($it['new_product']['new_category']))
                ->map(fn ($it) => trim((string) $it['new_product']['new_category']))
                ->filter(fn ($n) => $n !== '')
                ->unique()
                ->values()
                ->all();

            $categoriesByName = !empty($newCategoryNames)
                ? Category::where('tenant_id', $tenantId)
                    ->whereIn('name', $newCategoryNames)
                    ->get()
                    ->keyBy('name')
                : collect();

            $neededPrefixes = collect($items)
                ->filter(fn ($it) => empty($it['product_id']) && !empty($it['new_product']) && (empty($it['new_product']['sku']) || trim((string) $it['new_product']['sku']) === ''))
                ->map(fn ($it) => $this->skuPrefix((string) $it['new_product']['name']))
                ->unique()
                ->values()
                ->all();

            $usedSkus = $this->prefetchUsedSkus($neededPrefixes, $tenantId);

            // Resolve product IDs — create new products where needed
            foreach ($items as $index => &$item) {
                if (empty($item['product_id']) && !empty($item['new_product'])) {
                    $np = $item['new_product'];

                    // Create or reuse a new category on the fly if requested
                    $categoryId = !empty($np['category_id']) ? $np['category_id'] : null;
                    $newCatName = isset($np['new_category']) ? trim((string) $np['new_category']) : '';
                    if (empty($categoryId) && $newCatName !== '') {
                        $category = $categoriesByName->get($newCatName);
                        if (!$category) {
                            $category = Category::firstOrCreate(
                                ['name' => $newCatName, 'tenant_id' => $tenantId]
                            );
                            $categoriesByName->put($newCatName, $category);
                        }
                        $categoryId = $category->id;
                        $newlyCreatedCategories[$category->id] = $category;
                    }

                    $imagePath = null;
                    if ($request->hasFile("images.$index")) {
                        $imagePath = $request->file("images.$index")->store('products', 'public');
                    }

                    if (!empty($np['sku']) && trim((string) $np['sku']) !== '') {
                        $sku = trim((string) $np['sku']);
                        $usedSkus[strtolower($sku)] = true;
                    } else {
                        $sku = $this->allocateNextSkuFromMap($this->skuPrefix((string) $np['name']), $usedSkus);
                    }

                    $barcode     = isset($np['barcode']) && trim((string) $np['barcode']) !== '' ? trim((string) $np['barcode']) : null;
                    $qrCode      = isset($np['qr_code']) && trim((string) $np['qr_code']) !== '' ? trim((string) $np['qr_code']) : null;
                    $codeType    = $np['code_type'] ?? ($qrCode && !$barcode ? 'qr_code' : 'barcode');
                    $trackExpiry = filter_var($np['track_expiry'] ?? false, FILTER_VALIDATE_BOOLEAN);

                    $product = Product::create([
                        'tenant_id'        => $tenantId,
                        'name'             => trim((string) $np['name']),
                        'sku'              => $sku,
                        'barcode'          => $codeType === 'barcode' ? $barcode : null,
                        'qr_code'          => $codeType === 'qr_code' ? $qrCode : null,
                        'code_type'        => $codeType,
                        'unit'             => !empty($np['unit']) ? $np['unit'] : null,
                        'category_id'      => $categoryId,
                        'supplier_id'      => !empty($np['supplier_id']) ? $np['supplier_id'] : $supplierId,
                        'stock'            => 0, // will be incremented below
                        'cost_price'       => $item['cost_price'],
                        'price'            => $np['price'],
                        'reorder_level'    => isset($np['reorder_level']) && $np['reorder_level'] !== '' ? $np['reorder_level'] : 0,
                        'description'      => isset($np['description']) && trim((string) $np['description']) !== '' ? trim((string) $np['description']) : null,
                        'track_expiry'     => $trackExpiry,
                        'manufacture_date' => $trackExpiry && !empty($np['manufacture_date']) ? $np['manufacture_date'] : null,
                        'expiry_date'      => $trackExpiry && !empty($np['expiry_date']) ? $np['expiry_date'] : null,
                        'image_path'       => $imagePath,
                    ]);
                    $item['product_id']  = $product->id;
                    $createdProductIds[] = $product->id;
                }
            }
            unset($item);

            $totalAmount = array_sum(array_map(fn($i) => $i['quantity'] * $i['cost_price'], $items));

            $purchase = Purchase::create([
                'supplier_id'   => $supplierId,
                'total_amount'  => $totalAmount,
                'purchase_date' => $now,
            ]);

            // Prefetch and row-lock all referenced products in 1 query in ascending ID order
            $allProductIds = collect($items)
                ->pluck('product_id')
                ->unique()
                ->sort()
                ->values()
                ->all();

            $products = Product::whereIn('id', $allProductIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $purchaseItemRows = [];
            $stockMovementRows = [];

            foreach ($items as $item) {
                $product = $products->get($item['product_id']);
                if (!$product) {
                    throw new \Illuminate\Database\Eloquent\ModelNotFoundException("Product ID {$item['product_id']} not found.");
                }

                $purchaseItemRows[] = [
                    'tenant_id'   => $tenantId,
                    'purchase_id' => $purchase->id,
                    'product_id'  => $item['product_id'],
                    'quantity'    => $item['quantity'],
                    'cost_price'  => $item['cost_price'],
                    'created_at'  => $now,
                    'updated_at'  => $now,
                ];

                $product->increment('stock', $item['quantity']);

                $stockMovementRows[] = [
                    'tenant_id'      => $tenantId,
                    'product_id'     => $item['product_id'],
                    'type'           => 'IN',
                    'quantity'       => $item['quantity'],
                    'reference_id'   => $purchase->id,
                    'reference_type' => 'purchase',
                    'date'           => $nowDate,
                    'created_at'     => $now,
                    'updated_at'     => $now,
                ];
            }

            if (!empty($purchaseItemRows)) {
                PurchaseItem::insert($purchaseItemRows);
            }
            if (!empty($stockMovementRows)) {
                StockMovement::insert($stockMovementRows);
            }

            $purchase->load(['supplier', 'purchaseItems.product']);

            // Reload newly created products AFTER stock increment so client state receives exact stock & relations
            $newlyCreatedProducts = !empty($createdProductIds)
                ? Product::with(['category', 'supplier'])->whereIn('id', $createdProductIds)->get()->values()
                : [];

            return response()->json([
                'success'              => true,
                'message'              => 'Purchase recorded successfully',
                'data'                 => $purchase,
                'new_products'         => $newlyCreatedProducts,
                'new_categories'       => array_values($newlyCreatedCategories),
            ], 201);
        });
    }

    public function show(Purchase $purchase): JsonResponse
    {
        $this->authorize('view', $purchase);

        $purchase->load(['supplier', 'purchaseItems.product']);

        return response()->json(['success' => true, 'data' => $purchase]);
    }

    public function update(Request $request, Purchase $purchase): JsonResponse
    {
        $this->authorize('update', $purchase);

        $request->validate([
            'supplier_id'    => 'nullable|exists:suppliers,id',
            'purchase_date'  => 'sometimes|required|date',
            'items'          => 'sometimes|required|array|min:1',
            'items.*.product_id'  => 'required_with:items|exists:products,id',
            'items.*.quantity'    => 'required_with:items|integer|min:1',
            'items.*.cost_price'  => 'required_with:items|numeric|min:0',
        ]);

        return DB::transaction(function () use ($request, $purchase) {
            // If items are being updated, reverse old stock movements first
            if ($request->has('items')) {
                $purchase->load('purchaseItems');
                $items = $request->input('items');
                $tenantId = auth()->user()->tenant_id;
                $now = now();
                $movementDate = $request->input('purchase_date', $purchase->purchase_date);
                $movementDateStr = \Illuminate\Support\Carbon::parse($movementDate)->toDateString();

                $oldProductIds = $purchase->purchaseItems->pluck('product_id')->filter()->unique()->values()->all();
                $allProductIds = collect($oldProductIds)
                    ->merge(collect($items)->pluck('product_id'))
                    ->filter()
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();

                $products = !empty($allProductIds)
                    ? Product::whereIn('id', $allProductIds)->lockForUpdate()->get()->keyBy('id')
                    : collect();

                foreach ($purchase->purchaseItems as $oldItem) {
                    $oldProduct = $products->get($oldItem->product_id);
                    if (!$oldProduct) {
                        throw new \Illuminate\Database\Eloquent\ModelNotFoundException("Product ID {$oldItem->product_id} not found.");
                    }
                    $oldProduct->decrement('stock', $oldItem->quantity);
                }

                if (!empty($oldProductIds)) {
                    StockMovement::where('reference_id', $purchase->id)
                        ->whereIn('product_id', $oldProductIds)
                        ->delete();
                }

                $purchase->purchaseItems()->delete();

                $totalAmount = array_sum(array_map(fn($i) => $i['quantity'] * $i['cost_price'], $items));
                $purchaseItemRows = [];
                $stockMovementRows = [];

                foreach ($items as $item) {
                    $product = $products->get($item['product_id']);
                    if (!$product) {
                        throw new \Illuminate\Database\Eloquent\ModelNotFoundException("Product ID {$item['product_id']} not found.");
                    }

                    $purchaseItemRows[] = [
                        'tenant_id'   => $tenantId,
                        'purchase_id' => $purchase->id,
                        'product_id'  => $item['product_id'],
                        'quantity'    => $item['quantity'],
                        'cost_price'  => $item['cost_price'],
                        'created_at'  => $now,
                        'updated_at'  => $now,
                    ];

                    $product->increment('stock', $item['quantity']);

                    $stockMovementRows[] = [
                        'tenant_id'      => $tenantId,
                        'product_id'     => $item['product_id'],
                        'type'           => 'IN',
                        'quantity'       => $item['quantity'],
                        'reference_id'   => $purchase->id,
                        'reference_type' => 'purchase',
                        'date'           => $movementDateStr,
                        'created_at'     => $now,
                        'updated_at'     => $now,
                    ];
                }

                if (!empty($purchaseItemRows)) {
                    PurchaseItem::insert($purchaseItemRows);
                }
                if (!empty($stockMovementRows)) {
                    StockMovement::insert($stockMovementRows);
                }

                $purchase->update([
                    'supplier_id'   => $request->input('supplier_id', $purchase->supplier_id),
                    'total_amount'  => $totalAmount,
                    'purchase_date' => $movementDate,
                ]);
            } else {
                $purchase->update($request->only('supplier_id', 'purchase_date'));
            }

            $purchase->load(['supplier', 'purchaseItems.product']);

            return response()->json([
                'success' => true,
                'message' => 'Purchase updated successfully.',
                'data'    => $purchase,
            ]);
        });
    }

    public function destroy(Purchase $purchase): JsonResponse
    {
        $this->authorize('delete', $purchase);

        return DB::transaction(function () use ($purchase) {
            $purchase->load('purchaseItems');

            $productIds = $purchase->purchaseItems
                ->pluck('product_id')
                ->filter()
                ->unique()
                ->sort()
                ->values()
                ->all();

            $products = !empty($productIds)
                ? Product::whereIn('id', $productIds)->lockForUpdate()->get()->keyBy('id')
                : collect();

            // Reverse stock for every item in this purchase
            foreach ($purchase->purchaseItems as $item) {
                $product = $products->get($item->product_id);
                if (!$product) {
                    throw new \Illuminate\Database\Eloquent\ModelNotFoundException("Product ID {$item->product_id} not found.");
                }
                $product->decrement('stock', $item->quantity);
            }

            // Remove associated stock movements
            StockMovement::where('reference_id', $purchase->id)->delete();

            $purchase->purchaseItems()->delete();
            $purchase->delete();

            return response()->json([
                'success' => true,
                'message' => 'Purchase deleted and stock reversed successfully.',
            ]);
        });
    }

    public function getMonthlyReport(Request $request, \App\Services\ReportService $reportService): JsonResponse
    {
        $user = Auth::user();
        $isPrivileged = $user->roles()->pluck('name')
                            ->intersect(['owner', 'admin', 'manager'])
                            ->isNotEmpty();

        if (!$isPrivileged && !$user->hasPermission('purchases.report')) {
            return response()->json(['success' => false, 'message' => 'You do not have permission to view purchase reports.'], 403);
        }

        $validated = $request->validate(['month' => 'required|date_format:Y-m']);

        return response()->json(['success' => true, 'data' => $reportService->getMonthlyPurchasesReport($validated['month'])]);
    }

    public function getDailyReport(Request $request, \App\Services\ReportService $reportService): JsonResponse
    {
        $user = Auth::user();
        $isPrivileged = $user->roles()->pluck('name')
                            ->intersect(['owner', 'admin', 'manager'])
                            ->isNotEmpty();

        if (!$isPrivileged && !$user->hasPermission('purchases.report')) {
            return response()->json(['success' => false, 'message' => 'You do not have permission to view purchase reports.'], 403);
        }

        $validated = $request->validate(['date' => 'required|date_format:Y-m-d']);

        return response()->json(['success' => true, 'data' => $reportService->getDailyPurchasesReport($validated['date'])]);
    }
}
