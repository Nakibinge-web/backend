<?php

namespace App\Http\Controllers;

use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Product;
use App\Models\Customer;
use App\Models\StockMovement;
use App\Models\IdempotencyKey;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SaleController extends Controller
{
    public function index(): JsonResponse
    {
        $user = Auth::user();

        // Owners see all sales for the tenant; everyone else only sees their own
        // unless they have a privileged role (manager/admin).
        $isPrivileged = $user->roles()->pluck('name')
                            ->intersect(['owner', 'admin', 'manager'])
                            ->isNotEmpty();

        // A custom-role user with sales.view but without a privileged role
        // must have the permission to reach this endpoint.
        if (!$isPrivileged && !$user->hasPermission('sales.view') && !$user->hasRole('cashier')) {
            return response()->json(['success' => false, 'message' => 'You do not have permission to view sales.'], 403);
        }

        $query = Sale::with(['user', 'customer', 'saleItems.product.category', 'tenant'])
                     ->orderBy('sale_date', 'desc');

        // Non-privileged users (cashiers and custom-role users with sales.view)
        // can only see their own sales. Owners see everything.
        if (!$isPrivileged) {
            $query->where('user_id', $user->id);
        }

        return response()->json(['success' => true, 'data' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = Auth::user();

        $isPrivileged = $user->roles()->pluck('name')
                            ->intersect(['owner', 'admin', 'manager', 'cashier'])
                            ->isNotEmpty();

        if (!$isPrivileged && !$user->hasPermission('sales.create')) {
            return response()->json(['success' => false, 'message' => 'You do not have permission to create sales.'], 403);
        }

        $validated = $request->validate([
            'payment_method'         => 'required|in:cash,card,mobile_money,bank_transfer',
            'items'                  => 'required|array|min:1',
            'items.*.product_id'     => 'required|exists:products,id',
            'items.*.quantity'       => 'required|integer|min:1',
            'items.*.price'          => 'required|numeric|min:0',
            'customer_type'          => 'nullable|in:walk_in,existing,new',
            'customer_id'            => 'nullable|exists:customers,id',
            'new_customer.name'      => 'required_if:customer_type,new|nullable|string|max:255',
            'new_customer.phone'     => 'nullable|string|max:20',
            'new_customer.email'     => 'nullable|email|max:255',
            'discount_type'          => 'nullable|in:percent,fixed',
            'discount_amount'        => 'nullable|numeric|min:0',
            'tax_amount'             => 'nullable|numeric|min:0',
            'notes'                  => 'nullable|string|max:1000',
        ]);

        try {
            return DB::transaction(function () use ($validated, $request, $user) {
                $customerId = null;

                if (($validated['customer_type'] ?? null) === 'new' && !empty($validated['new_customer']['name'])) {
                    $customer = Customer::create([
                        'tenant_id' => $user->tenant_id,
                        'name'      => $validated['new_customer']['name'],
                        'phone'     => $validated['new_customer']['phone'] ?? null,
                        'email'     => $validated['new_customer']['email'] ?? null,
                        'status'    => 'active',
                    ]);
                    $customerId = $customer->id;
                } elseif (($validated['customer_type'] ?? null) === 'existing' && !empty($validated['customer_id'])) {
                    $customer = Customer::findOrFail($validated['customer_id']);
                    $customerId = $customer->id;
                }

                $totalAmount = array_sum(array_map(fn($i) => $i['quantity'] * $i['price'], $validated['items']));

                $discountAmount = $validated['discount_amount'] ?? 0;
                $taxAmount      = $validated['tax_amount'] ?? 0;
                $finalTotal     = max(0, $totalAmount - $discountAmount + $taxAmount);

                $now = now();
                $nowDate = $now->toDateString();

                $sale = Sale::create([
                    'user_id'         => $user->id,
                    'customer_id'     => $customerId,
                    'discount_type'   => $validated['discount_type'] ?? null,
                    'discount_amount' => $discountAmount ?: null,
                    'tax_amount'      => $taxAmount ?: null,
                    'total_amount'    => $finalTotal,
                    'payment_method'  => $validated['payment_method'],
                    'notes'           => $validated['notes'] ?? null,
                    'sale_date'       => $now,
                ]);

                // Prefetch and row-lock all distinct products in ascending ID order (1 query, prevents deadlocks)
                $productIds = collect($validated['items'])
                    ->pluck('product_id')
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();

                $products = Product::whereIn('id', $productIds)
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $saleItemRows = [];
                $stockMovementRows = [];

                foreach ($validated['items'] as $item) {
                    $product = $products->get($item['product_id']);
                    if (!$product) {
                        throw new \Exception("Product ID {$item['product_id']} was not found or does not belong to this tenant.");
                    }

                    if ($product->stock < $item['quantity']) {
                        throw new \Exception("Insufficient stock for \"{$product->name}\". Available: {$product->stock}, requested: {$item['quantity']}.");
                    }

                    $saleItemRows[] = [
                        'tenant_id'  => $user->tenant_id,
                        'sale_id'    => $sale->id,
                        'product_id' => $item['product_id'],
                        'quantity'   => $item['quantity'],
                        'price'      => $item['price'],
                        'cost_price' => $product->cost_price,
                        'subtotal'   => $item['quantity'] * $item['price'],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];

                    $product->decrement('stock', $item['quantity']);

                    $stockMovementRows[] = [
                        'tenant_id'      => $user->tenant_id,
                        'product_id'     => $item['product_id'],
                        'type'           => 'OUT',
                        'quantity'       => $item['quantity'],
                        'reference_id'   => $sale->id,
                        'reference_type' => 'sale',
                        'date'           => $nowDate,
                        'created_at'     => $now,
                        'updated_at'     => $now,
                    ];
                }

                if (!empty($saleItemRows)) {
                    SaleItem::insert($saleItemRows);
                }
                if (!empty($stockMovementRows)) {
                    StockMovement::insert($stockMovementRows);
                }

                $sale->load(['user:id,name,email', 'customer:id,name,phone,email', 'saleItems.product:id,name,price,cost_price', 'tenant']);

                return response()->json(['success' => true, 'message' => 'Sale completed successfully.', 'data' => $sale], 201);
            });
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function bulkStore(Request $request): JsonResponse
    {
        $user = Auth::user();

        $isPrivileged = $user->roles()->pluck('name')
                            ->intersect(['owner', 'admin', 'manager', 'cashier'])
                            ->isNotEmpty();

        if (!$isPrivileged && !$user->hasPermission('sales.create')) {
            return response()->json(['success' => false, 'message' => 'You do not have permission to create sales.'], 403);
        }

        $idempotencyKey = $request->header('X-Idempotency-Key') ?? $request->input('idempotency_key');
        if ($idempotencyKey && strlen($idempotencyKey) > 128) {
            return response()->json(['success' => false, 'message' => 'The idempotency key must not be greater than 128 characters.'], 422);
        }

        $validated = $request->validate([
            'sales'                      => 'required|array|min:1|max:200',
            'sales.*.payment_method'     => 'required|in:cash,card,mobile_money,bank_transfer',
            'sales.*.items'              => 'required|array|min:1',
            'sales.*.items.*.product_id' => 'required|integer',
            'sales.*.items.*.quantity'   => 'required|integer|min:1',
            'sales.*.items.*.price'      => 'required|numeric|min:0',
            'sales.*.customer_type'      => 'nullable|in:walk_in,existing,new',
            'sales.*.customer_id'        => 'nullable|integer',
            'sales.*.new_customer.name'  => 'required_if:sales.*.customer_type,new|nullable|string|max:255',
            'sales.*.new_customer.phone' => 'nullable|string|max:20',
            'sales.*.new_customer.email' => 'nullable|email|max:255',
            'sales.*.discount_type'      => 'nullable|in:percent,fixed',
            'sales.*.discount_amount'    => 'nullable|numeric|min:0',
            'sales.*.tax_amount'         => 'nullable|numeric|min:0',
            'sales.*.notes'              => 'nullable|string|max:1000',
            'idempotency_key'            => 'nullable|string|max:128',
        ]);

        $tenantId = $user->tenant_id;
        $claimToken = null;
        $idempotencyRecord = null;

        if ($idempotencyKey) {
            $claimToken = Str::uuid()->toString();
            $requestHash = hash('sha256', json_encode($validated['sales']));

            $existing = IdempotencyKey::where('tenant_id', $tenantId)
                ->where('key', $idempotencyKey)
                ->first();

            if ($existing) {
                if ($existing->request_hash !== $requestHash) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Idempotency key has already been used with a different request payload.',
                    ], 422);
                }

                if ($existing->status === 'completed' && $existing->response_body) {
                    return response()->json(
                        json_decode($existing->response_body, true),
                        $existing->response_code ?: 201
                    );
                }

                // Check if previous processing reservation is stale (> 2 minutes without progress)
                $isStale = $existing->status === 'processing' && $existing->updated_at && $existing->updated_at->lt(now()->subMinutes(2));

                if ($isStale) {
                    // Atomic compare-and-swap on claim_token and status
                    $claimed = IdempotencyKey::where('id', $existing->id)
                        ->where('status', 'processing')
                        ->where('claim_token', $existing->claim_token)
                        ->update([
                            'claim_token' => $claimToken,
                            'user_id'     => $user->id,
                            'updated_at'  => now(),
                        ]);

                    if (!$claimed) {
                        // Lost the race to another concurrent claimant
                        return response()->json([
                            'success' => false,
                            'message' => 'A request with this idempotency key is currently processing. Please wait.',
                        ], 409);
                    }

                    $idempotencyRecord = $existing->fresh();
                } else {
                    return response()->json([
                        'success' => false,
                        'message' => 'A request with this idempotency key is currently processing. Please wait.',
                    ], 409);
                }
            } else {
                try {
                    $idempotencyRecord = IdempotencyKey::create([
                        'tenant_id'     => $tenantId,
                        'user_id'       => $user->id,
                        'key'           => $idempotencyKey,
                        'claim_token'   => $claimToken,
                        'request_hash'  => $requestHash,
                        'status'        => 'processing',
                        'response_code' => 201,
                    ]);
                } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
                    $existing = IdempotencyKey::where('tenant_id', $tenantId)->where('key', $idempotencyKey)->first();
                    if ($existing) {
                        if ($existing->request_hash !== $requestHash) {
                            return response()->json([
                                'success' => false,
                                'message' => 'Idempotency key has already been used with a different request payload.',
                            ], 422);
                        }
                        if ($existing->status === 'completed' && $existing->response_body) {
                            return response()->json(
                                json_decode($existing->response_body, true),
                                $existing->response_code ?: 201
                            );
                        }
                    }
                    return response()->json([
                        'success' => false,
                        'message' => 'A request with this idempotency key is currently processing. Please wait.',
                    ], 409);
                }
            }
        }

        try {
            $responsePayload = DB::transaction(function () use ($validated, $user, $tenantId, $idempotencyRecord, $claimToken) {
                // Collect and sort all distinct product IDs across all sales to eliminate deadlocks
                $allProductIds = collect($validated['sales'])
                    ->flatMap(fn($s) => collect($s['items'])->pluck('product_id'))
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();

                // Acquire row locks in product ID order under tenant scope
                $products = Product::whereIn('id', $allProductIds)->lockForUpdate()->get()->keyBy('id');

                foreach ($allProductIds as $pid) {
                    if (!$products->has($pid)) {
                        throw new \Exception("Product ID {$pid} was not found or does not belong to this tenant.");
                    }
                }

                // Verify all existing customer references belong to current tenant
                $existingCustomerIds = collect($validated['sales'])
                    ->filter(fn($s) => ($s['customer_type'] ?? null) === 'existing' && !empty($s['customer_id']))
                    ->pluck('customer_id')
                    ->unique()
                    ->values()
                    ->all();

                if (!empty($existingCustomerIds)) {
                    $customers = Customer::whereIn('id', $existingCustomerIds)->get()->keyBy('id');
                    foreach ($existingCustomerIds as $cid) {
                        if (!$customers->has($cid)) {
                            throw new \Exception("Customer ID {$cid} was not found or does not belong to this tenant.");
                        }
                    }
                }

                $createdSales = [];
                $saleItemRows = [];
                $stockMovementRows = [];
                $now = now();
                $nowDate = $now->toDateString();

                foreach ($validated['sales'] as $saleIndex => $saleData) {
                    $saleNum = $saleIndex + 1;
                    $customerId = null;

                    if (($saleData['customer_type'] ?? null) === 'new' && !empty($saleData['new_customer']['name'])) {
                        $customer = Customer::create([
                            'tenant_id' => $tenantId,
                            'name'      => $saleData['new_customer']['name'],
                            'phone'     => $saleData['new_customer']['phone'] ?? null,
                            'email'     => $saleData['new_customer']['email'] ?? null,
                            'status'    => 'active',
                        ]);
                        $customerId = $customer->id;
                    } elseif (($saleData['customer_type'] ?? null) === 'existing') {
                        $customerId = $saleData['customer_id'] ?? null;
                    }

                    $totalAmount = array_sum(array_map(fn($i) => $i['quantity'] * $i['price'], $saleData['items']));
                    $discountAmount = $saleData['discount_amount'] ?? 0;
                    $taxAmount      = $saleData['tax_amount'] ?? 0;
                    $finalTotal     = max(0, $totalAmount - $discountAmount + $taxAmount);

                    $sale = Sale::create([
                        'user_id'         => $user->id,
                        'customer_id'     => $customerId,
                        'discount_type'   => $saleData['discount_type'] ?? null,
                        'discount_amount' => $discountAmount ?: null,
                        'tax_amount'      => $taxAmount ?: null,
                        'total_amount'    => $finalTotal,
                        'payment_method'  => $saleData['payment_method'],
                        'notes'           => $saleData['notes'] ?? null,
                        'sale_date'       => $now,
                    ]);

                    foreach ($saleData['items'] as $item) {
                        $product = $products[$item['product_id']];

                        if ($product->stock < $item['quantity']) {
                            throw new \Exception("Sale #{$saleNum}: Insufficient stock for \"{$product->name}\". Available: {$product->stock}, requested: {$item['quantity']}.");
                        }

                        $saleItemRows[] = [
                            'tenant_id'  => $tenantId,
                            'sale_id'    => $sale->id,
                            'product_id' => $item['product_id'],
                            'quantity'   => $item['quantity'],
                            'price'      => $item['price'],
                            'cost_price' => $product->cost_price,
                            'subtotal'   => $item['quantity'] * $item['price'],
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];

                        // Decrement stock in database and in-memory model (decrement() updates both)
                        $product->decrement('stock', $item['quantity']);

                        $stockMovementRows[] = [
                            'tenant_id'      => $tenantId,
                            'product_id'     => $item['product_id'],
                            'type'           => 'OUT',
                            'quantity'       => $item['quantity'],
                            'reference_id'   => $sale->id,
                            'reference_type' => 'sale',
                            'date'           => $nowDate,
                            'created_at'     => $now,
                            'updated_at'     => $now,
                        ];
                    }

                    $createdSales[] = $sale;
                }

                if (!empty($saleItemRows)) {
                    SaleItem::insert($saleItemRows);
                }
                if (!empty($stockMovementRows)) {
                    StockMovement::insert($stockMovementRows);
                }

                // Eager-load relations for all created sales in one batch
                $createdSaleIds = collect($createdSales)->pluck('id')->all();
                $salesWithRelations = Sale::with(['user:id,name,email', 'customer:id,name,phone,email', 'saleItems.product:id,name,price,cost_price', 'tenant'])
                    ->whereIn('id', $createdSaleIds)
                    ->orderBy('id', 'asc')
                    ->get();

                $payload = [
                    'success' => true,
                    'message' => count($salesWithRelations) . ' sales completed successfully.',
                    'data'    => $salesWithRelations,
                ];

                // F-01: Atomically persist idempotency completion inside the transaction
                if ($idempotencyRecord && $claimToken) {
                    $completed = IdempotencyKey::where('id', $idempotencyRecord->id)
                        ->where('status', 'processing')
                        ->where('claim_token', $claimToken)
                        ->update([
                            'status'        => 'completed',
                            'response_code' => 201,
                            'response_body' => json_encode($payload),
                        ]);

                    if (!$completed) {
                        // Claim was stolen or altered while processing; abort to prevent duplicate sales
                        throw new \Exception('Idempotency claim was lost or expired during processing.');
                    }
                }

                return $payload;
            });

            return response()->json($responsePayload, 201);
        } catch (\Exception $e) {
            // F-03: Ownership-safe failure cleanup
            if ($idempotencyRecord && $claimToken) {
                try {
                    // Check if transaction actually committed despite exception (e.g. uncertain commit / disconnect during commit)
                    $fresh = IdempotencyKey::where('id', $idempotencyRecord->id)->first();
                    if ($fresh && $fresh->status === 'completed' && $fresh->response_body) {
                        return response()->json(
                            json_decode($fresh->response_body, true),
                            $fresh->response_code ?: 201
                        );
                    }

                    // Only delete reservation if we still own it and it remains in 'processing' status
                    IdempotencyKey::where('id', $idempotencyRecord->id)
                        ->where('status', 'processing')
                        ->where('claim_token', $claimToken)
                        ->delete();
                } catch (\Throwable $ignored) {
                    // Ignore cleanup deletion failure
                }
            }

            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function show(Sale $sale): JsonResponse
    {
        $user = Auth::user();

        $isPrivileged = $user->roles()->pluck('name')
                            ->intersect(['owner', 'admin', 'manager'])
                            ->isNotEmpty();

        $hasViewPermission = $user->hasRole('cashier') || $user->hasPermission('sales.view');

        if (!$isPrivileged && !$hasViewPermission) {
            return response()->json(['success' => false, 'message' => 'You do not have permission to view this sale.'], 403);
        }

        // Non-privileged users can only view their own sales
        if (!$isPrivileged && $sale->user_id !== $user->id) {
            return response()->json(['success' => false, 'message' => 'You do not have permission to view this sale.'], 403);
        }

        $sale->load(['user', 'customer', 'saleItems.product', 'tenant']);

        return response()->json(['success' => true, 'data' => $sale]);
    }

    public function update(Request $request, Sale $sale): JsonResponse
    {
        $user = Auth::user();

        $isPrivileged = $user->roles()->pluck('name')
                            ->intersect(['owner', 'admin', 'manager'])
                            ->isNotEmpty();

        // Privileged roles can edit any sale in their tenant.
        // Users with sales.edit permission can only edit their own sales.
        $canEdit = $isPrivileged
            || ($user->hasPermission('sales.edit') && $sale->user_id === $user->id);

        if (!$canEdit) {
            return response()->json(['success' => false, 'message' => 'You do not have permission to edit this sale.'], 403);
        }

        $validated = $request->validate([
            'payment_method'         => 'sometimes|required|in:cash,card,mobile_money,bank_transfer',
            'discount_type'          => 'nullable|in:percent,fixed',
            'discount_amount'        => 'nullable|numeric|min:0',
            'tax_amount'             => 'nullable|numeric|min:0',
            'notes'                  => 'nullable|string|max:1000',
            // Optional full item replacement
            'items'                  => 'sometimes|array|min:1',
            'items.*.product_id'     => 'required_with:items|exists:products,id',
            'items.*.quantity'       => 'required_with:items|integer|min:1',
            'items.*.price'          => 'required_with:items|numeric|min:0',
            // Optional customer update
            'customer_type'          => 'nullable|in:walk_in,existing,new',
            'customer_id'            => 'nullable|exists:customers,id',
            'new_customer.name'      => 'required_if:customer_type,new|nullable|string|max:255',
            'new_customer.phone'     => 'nullable|string|max:20',
            'new_customer.email'     => 'nullable|email|max:255',
        ]);

        try {
            return DB::transaction(function () use ($validated, $request, $sale) {
                // ── Customer update ──────────────────────────────────────
                if (array_key_exists('customer_type', $validated)) {
                    $customerType = $validated['customer_type'];
                    if ($customerType === 'walk_in') {
                        $sale->customer_id = null;
                    } elseif ($customerType === 'existing') {
                        $sale->customer_id = $validated['customer_id'] ?? null;
                    } elseif ($customerType === 'new' && !empty($validated['new_customer']['name'])) {
                        $customer = Customer::create([
                            'tenant_id' => Auth::user()->tenant_id,
                            'name'      => $validated['new_customer']['name'],
                            'phone'     => $validated['new_customer']['phone'] ?? null,
                            'email'     => $validated['new_customer']['email'] ?? null,
                            'status'    => 'active',
                        ]);
                        $sale->customer_id = $customer->id;
                    }
                }

                // ── Item replacement ─────────────────────────────────────
                if (!empty($validated['items'])) {
                    $sale->load('saleItems');
                    $now = now();
                    $nowDate = $now->toDateString();
                    $tenantId = Auth::user()->tenant_id;

                    // Prefetch and row-lock all old + new products in 1 query in ascending ID order
                    $allProductIds = $sale->saleItems->pluck('product_id')
                        ->merge(collect($validated['items'])->pluck('product_id'))
                        ->filter()
                        ->unique()
                        ->sort()
                        ->values()
                        ->all();

                    $products = !empty($allProductIds)
                        ? Product::whereIn('id', $allProductIds)->lockForUpdate()->get()->keyBy('id')
                        : collect();

                    $stockMovementRows = [];
                    $saleItemRows = [];

                    // Restore stock for old items
                    foreach ($sale->saleItems as $oldItem) {
                        $product = $products->get($oldItem->product_id);
                        if ($product) {
                            $product->increment('stock', $oldItem->quantity);
                            $stockMovementRows[] = [
                                'tenant_id'      => $tenantId,
                                'product_id'     => $oldItem->product_id,
                                'type'           => 'IN',
                                'quantity'       => $oldItem->quantity,
                                'reference_id'   => $sale->id,
                                'reference_type' => 'sale',
                                'date'           => $nowDate,
                                'created_at'     => $now,
                                'updated_at'     => $now,
                            ];
                        }
                    }
                    $sale->saleItems()->delete();

                    // Create new items and deduct stock
                    foreach ($validated['items'] as $item) {
                        $product = $products->get($item['product_id']);
                        if (!$product) {
                            throw new \Exception("Product ID {$item['product_id']} was not found or does not belong to this tenant.");
                        }
                        if ($product->stock < $item['quantity']) {
                            throw new \Exception("Insufficient stock for \"{$product->name}\". Available: {$product->stock}, requested: {$item['quantity']}.");
                        }
                        $saleItemRows[] = [
                            'tenant_id'  => $tenantId,
                            'sale_id'    => $sale->id,
                            'product_id' => $item['product_id'],
                            'quantity'   => $item['quantity'],
                            'price'      => $item['price'],
                            'cost_price' => $product->cost_price,
                            'subtotal'   => $item['quantity'] * $item['price'],
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                        $product->decrement('stock', $item['quantity']);
                        $stockMovementRows[] = [
                            'tenant_id'      => $tenantId,
                            'product_id'     => $item['product_id'],
                            'type'           => 'OUT',
                            'quantity'       => $item['quantity'],
                            'reference_id'   => $sale->id,
                            'reference_type' => 'sale',
                            'date'           => $nowDate,
                            'created_at'     => $now,
                            'updated_at'     => $now,
                        ];
                    }

                    if (!empty($saleItemRows)) {
                        SaleItem::insert($saleItemRows);
                    }
                    if (!empty($stockMovementRows)) {
                        StockMovement::insert($stockMovementRows);
                    }
                }

                // ── Financial fields ─────────────────────────────────────
                $scalarFields = array_intersect_key($validated, array_flip([
                    'payment_method', 'discount_type', 'discount_amount', 'tax_amount', 'notes',
                ]));

                // Recalculate total based on current items after possible replacement
                $sale->refresh();
                $itemsSubtotal  = $sale->saleItems->sum('subtotal');
                $discountAmount = array_key_exists('discount_amount', $scalarFields)
                    ? ($scalarFields['discount_amount'] ?? 0)
                    : ($sale->discount_amount ?? 0);
                $taxAmount = array_key_exists('tax_amount', $scalarFields)
                    ? ($scalarFields['tax_amount'] ?? 0)
                    : ($sale->tax_amount ?? 0);
                $scalarFields['total_amount'] = max(0, $itemsSubtotal - $discountAmount + $taxAmount);

                $sale->fill($scalarFields)->save();

                return response()->json([
                    'success' => true,
                    'message' => 'Sale updated successfully.',
                    'data'    => $sale->load(['user', 'customer', 'saleItems.product']),
                ]);
            });
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function destroy(Sale $sale): JsonResponse
    {
        $user = Auth::user();

        $isPrivileged = $user->roles()->pluck('name')
                            ->intersect(['owner', 'admin', 'manager'])
                            ->isNotEmpty();

        // Privileged roles can delete any sale in their tenant.
        // Users with sales.delete permission can only delete their own sales.
        $canDelete = $isPrivileged
            || ($user->hasPermission('sales.delete') && $sale->user_id === $user->id);

        if (!$canDelete) {
            return response()->json(['success' => false, 'message' => 'You do not have permission to delete this sale.'], 403);
        }

        try {
            DB::transaction(function () use ($sale) {
                $sale->load('saleItems');
                $now = now();
                $nowDate = $now->toDateString();

                $productIds = $sale->saleItems
                    ->pluck('product_id')
                    ->filter()
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();

                $products = !empty($productIds)
                    ? Product::whereIn('id', $productIds)->lockForUpdate()->get()->keyBy('id')
                    : collect();

                $stockMovementRows = [];

                // Restore stock for each sold item before deleting
                foreach ($sale->saleItems as $item) {
                    $product = $products->get($item->product_id);
                    if ($product) {
                        $product->increment('stock', $item->quantity);

                        $stockMovementRows[] = [
                            'tenant_id'      => $sale->tenant_id,
                            'product_id'     => $item->product_id,
                            'type'           => 'IN',
                            'quantity'       => $item->quantity,
                            'reference_id'   => $sale->id,
                            'reference_type' => 'sale',
                            'date'           => $nowDate,
                            'created_at'     => $now,
                            'updated_at'     => $now,
                        ];
                    }
                }

                if (!empty($stockMovementRows)) {
                    StockMovement::insert($stockMovementRows);
                }

                $sale->saleItems()->delete();
                $sale->delete();
            });
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true, 'message' => 'Sale deleted and stock restored successfully.']);
    }

    /**
     * Calculate the total cost and profit for a collection of sales.
     * Cost  = sum of (item.quantity × cost_price) across all sale items.
     * Profit = total_sales_amount − total_cost.
     * Never silently treats unavailable product costs as zero.
     *
     * Returns ['total_cost' => ?float, 'known_cost' => float, 'total_profit' => ?float, 'cost_status' => string, 'sales' => collection].
     */
    private function calcProfitForSales($sales): array
    {
        $knownCost        = 0.0;
        $estimatedSales   = 0;
        $unavailableSales = 0;

        $salesWithProfit = $sales->map(function ($sale) use (&$knownCost, &$estimatedSales, &$unavailableSales) {
            $saleKnownCost        = 0.0;
            $saleEstimatedItems   = 0;
            $saleUnavailableItems = 0;
            $saleItemCount        = 0;

            foreach ($sale->saleItems as $item) {
                $qty = (int) $item->quantity;
                $saleItemCount++;

                if ($item->cost_price !== null) {
                    $saleKnownCost += $qty * floatval($item->cost_price);
                } elseif ($item->product !== null && $item->product->cost_price !== null) {
                    $saleKnownCost += $qty * floatval($item->product->cost_price);
                    $saleEstimatedItems++;
                } else {
                    $saleUnavailableItems++;
                }
            }

            $knownCost += $saleKnownCost;

            if ($saleUnavailableItems > 0 || $saleItemCount === 0) {
                $saleCostStatus = 'unavailable';
                $saleCost       = null;
                $saleProfit     = null;
                $unavailableSales++;
            } elseif ($saleEstimatedItems > 0) {
                $saleCostStatus = 'estimated';
                $saleCost       = round($saleKnownCost, 2);
                $saleProfit     = round(floatval($sale->total_amount) - $saleKnownCost, 2);
                $estimatedSales++;
            } else {
                $saleCostStatus = 'recorded';
                $saleCost       = round($saleKnownCost, 2);
                $saleProfit     = round(floatval($sale->total_amount) - $saleKnownCost, 2);
            }

            // Append computed fields without persisting
            $sale->setAttribute('cost',        $saleCost);
            $sale->setAttribute('known_cost',  round($saleKnownCost, 2));
            $sale->setAttribute('profit',      $saleProfit);
            $sale->setAttribute('cost_status', $saleCostStatus);
            return $sale;
        });

        $totalSales = floatval($sales->sum('total_amount'));

        if ($sales->isEmpty()) {
            $costStatus  = 'no_sales';
            $totalCost   = 0.0;
            $totalProfit = 0.0;
        } elseif ($unavailableSales > 0) {
            $costStatus  = 'unavailable';
            $totalCost   = null;
            $totalProfit = null;
        } elseif ($estimatedSales > 0) {
            $costStatus  = 'estimated';
            $totalCost   = round($knownCost, 2);
            $totalProfit = round($totalSales - $knownCost, 2);
        } else {
            $costStatus  = 'recorded';
            $totalCost   = round($knownCost, 2);
            $totalProfit = round($totalSales - $knownCost, 2);
        }

        return [
            'total_cost'   => $totalCost,
            'known_cost'   => round($knownCost, 2),
            'total_profit' => $totalProfit,
            'cost_status'  => $costStatus,
            'sales'        => $salesWithProfit,
        ];
    }

    public function getDailyReport(Request $request, \App\Services\ReportService $reportService): JsonResponse
    {
        $user = Auth::user();
        $isPrivileged = $user->roles()->pluck('name')
                            ->intersect(['owner', 'admin', 'manager'])
                            ->isNotEmpty();

        if (!$isPrivileged && !$user->hasPermission('sales.report')) {
            return response()->json(['success' => false, 'message' => 'You do not have permission to view sales reports.'], 403);
        }

        $validated = $request->validate(['date' => 'required|date']);

        $sales = Sale::whereDate('sale_date', $validated['date'])
                     ->with(['user', 'customer', 'saleItems.product.category'])
                     ->get();

        ['total_cost' => $totalCost, 'total_profit' => $totalProfit, 'sales' => $sales] =
            $this->calcProfitForSales($sales);

        return response()->json(['success' => true, 'data' => [
            'date'               => $validated['date'],
            'total_sales'        => $sales->sum('total_amount'),
            'total_cost'         => $totalCost,
            'total_profit'       => $totalProfit,
            'total_transactions' => $sales->count(),
            'sales'              => $sales,
        ]]);
    }

    public function getWeeklyReport(Request $request, \App\Services\ReportService $reportService): JsonResponse
    {
        $user = Auth::user();
        $isPrivileged = $user->roles()->pluck('name')
                            ->intersect(['owner', 'admin', 'manager'])
                            ->isNotEmpty();

        if (!$isPrivileged && !$user->hasPermission('sales.report')) {
            return response()->json(['success' => false, 'message' => 'You do not have permission to view sales reports.'], 403);
        }

        $validated = $request->validate(['date' => 'required|date']);

        $date      = \Carbon\Carbon::parse($validated['date']);
        $weekStart = $date->copy()->startOfWeek(\Carbon\Carbon::MONDAY);
        $weekEnd   = $date->copy()->endOfWeek(\Carbon\Carbon::SUNDAY);

        $sales = Sale::whereBetween('sale_date', [$weekStart->toDateString(), $weekEnd->toDateString()])
                     ->with(['user', 'customer', 'saleItems.product.category'])
                     ->orderBy('sale_date')
                     ->get();

        ['total_cost' => $totalCost, 'total_profit' => $totalProfit, 'sales' => $sales] =
            $this->calcProfitForSales($sales);

        // Daily breakdown within the week
        $byDay = [];
        for ($d = $weekStart->copy(); $d->lte($weekEnd); $d->addDay()) {
            $dayStr   = $d->toDateString();
            $daySales = $sales->filter(fn($s) => \Carbon\Carbon::parse($s->sale_date)->toDateString() === $dayStr);
            $dayCost  = $daySales->sum('cost');
            $byDay[]  = [
                'date'         => $dayStr,
                'day'          => $d->format('D'),
                'total'        => $daySales->sum('total_amount'),
                'cost'         => round($dayCost, 2),
                'profit'       => round($daySales->sum('total_amount') - $dayCost, 2),
                'transactions' => $daySales->count(),
            ];
        }

        return response()->json(['success' => true, 'data' => [
            'week_start'         => $weekStart->toDateString(),
            'week_end'           => $weekEnd->toDateString(),
            'total_sales'        => $sales->sum('total_amount'),
            'total_cost'         => $totalCost,
            'total_profit'       => $totalProfit,
            'total_transactions' => $sales->count(),
            'by_day'             => $byDay,
            'sales'              => $sales,
        ]]);
    }

    public function getMonthlySalesReport(Request $request, \App\Services\ReportService $reportService): JsonResponse
    {
        $user = Auth::user();
        $isPrivileged = $user->roles()->pluck('name')
                            ->intersect(['owner', 'admin', 'manager'])
                            ->isNotEmpty();

        if (!$isPrivileged && !$user->hasPermission('sales.report')) {
            return response()->json(['success' => false, 'message' => 'You do not have permission to view sales reports.'], 403);
        }

        $validated = $request->validate(['month' => 'required|date_format:Y-m']);

        [$year, $month] = explode('-', $validated['month']);

        $sales = Sale::whereYear('sale_date', $year)
                     ->whereMonth('sale_date', $month)
                     ->with(['user', 'customer', 'saleItems.product.category'])
                     ->orderBy('sale_date')
                     ->get();

        ['total_cost' => $totalCost, 'total_profit' => $totalProfit, 'sales' => $sales] =
            $this->calcProfitForSales($sales);

        // Day-by-day breakdown
        $daysInMonth = \Carbon\Carbon::createFromDate($year, $month, 1)->daysInMonth;
        $byDay = [];
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $dayStr   = sprintf('%04d-%02d-%02d', $year, $month, $d);
            $daySales = $sales->filter(fn($s) => \Carbon\Carbon::parse($s->sale_date)->toDateString() === $dayStr);
            if ($daySales->count() > 0) {
                $dayCost = $daySales->sum('cost');
                $byDay[] = [
                    'date'         => $dayStr,
                    'total'        => $daySales->sum('total_amount'),
                    'cost'         => round($dayCost, 2),
                    'profit'       => round($daySales->sum('total_amount') - $dayCost, 2),
                    'transactions' => $daySales->count(),
                ];
            }
        }

        // Payment method breakdown
        $byPayment = $sales->groupBy('payment_method')->map(fn($g) => [
            'method' => $g->first()->payment_method,
            'total'  => $g->sum('total_amount'),
            'profit' => round($g->sum('profit'), 2),
            'count'  => $g->count(),
        ])->values();

        return response()->json(['success' => true, 'data' => [
            'month'              => $validated['month'],
            'total_sales'        => $sales->sum('total_amount'),
            'total_cost'         => $totalCost,
            'total_profit'       => $totalProfit,
            'total_transactions' => $sales->count(),
            'by_day'             => $byDay,
            'by_payment'         => $byPayment,
            'sales'              => $sales,
        ]]);
    }

    public function getYearlyReport(Request $request, \App\Services\ReportService $reportService): JsonResponse
    {
        $user = Auth::user();
        $isPrivileged = $user->roles()->pluck('name')
                            ->intersect(['owner', 'admin', 'manager'])
                            ->isNotEmpty();

        if (!$isPrivileged && !$user->hasPermission('sales.report')) {
            return response()->json(['success' => false, 'message' => 'You do not have permission to view sales reports.'], 403);
        }

        $validated = $request->validate(['year' => 'required|digits:4|integer|min:2000|max:2100']);

        return response()->json(['success' => true, 'data' => $reportService->getYearlySalesReport((int)$validated['year'])]);
    }

    public function getRevenueProfitAnalytics(Request $request, \App\Services\ReportService $reportService): JsonResponse
    {
        $user = Auth::user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        if (isset($user->is_active) && !$user->is_active) {
            return response()->json(['success' => false, 'message' => 'Your account has been disabled.'], 403);
        }

        $isPrivileged = $user->roles()->pluck('name')
                            ->intersect(['owner', 'admin', 'manager'])
                            ->isNotEmpty();

        if (!$isPrivileged && !$user->hasPermission('sales.report') && !$user->hasPermission('reports.view')) {
            return response()->json(['success' => false, 'message' => 'You do not have permission to view sales reports.'], 403);
        }

        $validated = $request->validate([
            'group_by'   => 'nullable|string|in:daily,weekly,monthly',
            'start_date' => 'nullable|date',
            'end_date'   => 'nullable|date|after_or_equal:start_date',
            'year'       => 'nullable|digits:4|integer|min:2000|max:2100',
        ]);

        return response()->json([
            'success' => true,
            'data'    => $reportService->getRevenueProfitAnalytics($validated),
        ]);
    }
}
