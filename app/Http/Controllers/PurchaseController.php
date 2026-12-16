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
     * Find the next available sequential SKU for the given prefix and tenant.
     */
    private function nextSku(string $prefix, int $tenantId): string
    {
        for ($n = 1; $n <= 9999; $n++) {
            $candidate = $prefix . '-' . str_pad($n, 3, '0', STR_PAD_LEFT);
            if (!Product::where('tenant_id', $tenantId)->where('sku', $candidate)->exists()) {
                return $candidate;
            }
        }

        return $prefix . '-' . uniqid();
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

            // Resolve product IDs — create new products where needed
            foreach ($items as $index => &$item) {
                if (empty($item['product_id']) && !empty($item['new_product'])) {
                    $np = $item['new_product'];

                    // Create or reuse a new category on the fly if requested
                    $categoryId = !empty($np['category_id']) ? $np['category_id'] : null;
                    $newCatName = isset($np['new_category']) ? trim((string) $np['new_category']) : '';
                    if (empty($categoryId) && $newCatName !== '') {
                        $category = Category::firstOrCreate(
                            ['name' => $newCatName, 'tenant_id' => $tenantId]
                        );
                        $categoryId = $category->id;
                        $newlyCreatedCategories[$category->id] = $category;
                    }

                    $imagePath = null;
                    if ($request->hasFile("images.$index")) {
                        $imagePath = $request->file("images.$index")->store('products', 'public');
                    }

                    $sku = !empty($np['sku']) && trim((string) $np['sku']) !== ''
                        ? trim((string) $np['sku'])
                        : $this->nextSku($this->skuPrefix((string) $np['name']), $tenantId);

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
                'purchase_date' => now(),
            ]);

            foreach ($items as $item) {
                PurchaseItem::create([
                    'purchase_id' => $purchase->id,
                    'product_id'  => $item['product_id'],
                    'quantity'    => $item['quantity'],
                    'cost_price'  => $item['cost_price'],
                ]);

                Product::findOrFail($item['product_id'])->increment('stock', $item['quantity']);

                StockMovement::create([
                    'tenant_id'      => $tenantId,
                    'product_id'     => $item['product_id'],
                    'type'           => 'IN',
                    'quantity'       => $item['quantity'],
                    'reference_id'   => $purchase->id,
                    'reference_type' => 'purchase',
                    'date'           => now(),
                ]);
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
                foreach ($purchase->purchaseItems as $oldItem) {
                    Product::findOrFail($oldItem->product_id)->decrement('stock', $oldItem->quantity);
                    StockMovement::where('reference_id', $purchase->id)
                        ->where('product_id', $oldItem->product_id)
                        ->delete();
                }

                $purchase->purchaseItems()->delete();

                $items = $request->input('items');
                $totalAmount = array_sum(array_map(fn($i) => $i['quantity'] * $i['cost_price'], $items));

                foreach ($items as $item) {
                    PurchaseItem::create([
                        'purchase_id' => $purchase->id,
                        'product_id'  => $item['product_id'],
                        'quantity'    => $item['quantity'],
                        'cost_price'  => $item['cost_price'],
                    ]);

                    Product::findOrFail($item['product_id'])->increment('stock', $item['quantity']);

                    StockMovement::create([
                        'tenant_id'      => auth()->user()->tenant_id,
                        'product_id'     => $item['product_id'],
                        'type'           => 'IN',
                        'quantity'       => $item['quantity'],
                        'reference_id'   => $purchase->id,
                        'reference_type' => 'purchase',
                        'date'           => $request->input('purchase_date', $purchase->purchase_date),
                    ]);
                }

                $purchase->update([
                    'supplier_id'   => $request->input('supplier_id', $purchase->supplier_id),
                    'total_amount'  => $totalAmount,
                    'purchase_date' => $request->input('purchase_date', $purchase->purchase_date),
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
            // Reverse stock for every item in this purchase
            foreach ($purchase->purchaseItems as $item) {
                Product::findOrFail($item->product_id)->decrement('stock', $item->quantity);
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
