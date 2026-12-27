<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ProductController extends Controller
{
    private const IMAGE_OPTIMIZE_THRESHOLD_BYTES = 200 * 1024;
    private const IMAGE_MAX_DIMENSION = 800;
    // ── SKU helpers ──────────────────────────────────────────────────────────

    /**
     * Build the two-letter prefix from the product name.
     * "Apple Watch" → "Ap", "iPhone" → "iP", "TV" → "TV"
     */
    private function skuPrefix(string $name): string
    {
        // Strip leading/trailing whitespace, collapse inner spaces
        $clean = trim(preg_replace('/\s+/', ' ', $name));
        if (strlen($clean) === 0) return 'XX';

        $words = explode(' ', $clean);
        if (count($words) >= 2) {
            // First letter of first word + first letter of second word, preserve original case
            return substr($words[0], 0, 1) . substr($words[1], 0, 1);
        }
        // Single word: first two chars
        return mb_substr($clean, 0, 2);
    }

    /**
     * Prefetch all existing SKUs matching any of the given prefixes in a single query.
     *
     * @param  list<string>  $prefixes
     * @return array<string, true>  Lowercased SKU => true
     */
    private function prefetchUsedSkus(array $prefixes, int $tenantId, ?int $excludeProductId = null): array
    {
        $uniquePrefixes = array_values(array_unique(array_filter($prefixes, fn ($p) => $p !== '')));
        if (empty($uniquePrefixes)) {
            return [];
        }

        $query = Product::where('tenant_id', $tenantId)
            ->where(function ($q) use ($uniquePrefixes) {
                foreach ($uniquePrefixes as $prefix) {
                    $q->orWhere('sku', 'like', $prefix . '-%');
                }
            });

        if ($excludeProductId) {
            $query->where('id', '!=', $excludeProductId);
        }

        $used = [];
        foreach ($query->pluck('sku') as $existingSku) {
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
     * Returns e.g. "Ap-001", "Ap-002", …
     */
    private function nextSku(string $prefix, int $tenantId, ?int $excludeProductId = null): string
    {
        $usedSkus = $this->prefetchUsedSkus([$prefix], $tenantId, $excludeProductId);

        return $this->allocateNextSkuFromMap($prefix, $usedSkus);
    }

    // ── API: generate SKU preview ────────────────────────────────────────────

    public function generateSku(Request $request): JsonResponse
    {
        $name = trim($request->query('name', ''));
        if (!$name) {
            return response()->json(['success' => false, 'message' => 'name is required'], 422);
        }

        $prefix = $this->skuPrefix($name);
        $sku    = $this->nextSku($prefix, auth()->user()->tenant_id);

        return response()->json(['success' => true, 'sku' => $sku]);
    }

    public function index(): JsonResponse
    {
        $products = Product::with(['category', 'supplier'])->get();
        return response()->json(['success' => true, 'data' => $products]);
    }

    /**
     * Look up product(s) in the database matching a scanned barcode, QR code, or SKU.
     */
    public function lookupByCode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code'      => 'required|string|max:500',
            'code_type' => 'nullable|in:barcode,qr_code',
        ]);

        $rawCode = preg_replace('/[\x00-\x1F\x7F]/u', '', $validated['code']) ?? '';
        $code    = trim($rawCode);
        $codeType = $validated['code_type'] ?? null;

        if ($code === '') {
            return response()->json([
                'success'   => true,
                'code'      => '',
                'code_type' => $codeType,
                'count'     => 0,
                'data'      => [],
            ]);
        }

        $orderSql = $codeType === 'qr_code'
            ? 'CASE WHEN qr_code = ? THEN 0 WHEN barcode = ? THEN 1 ELSE 2 END, id ASC'
            : 'CASE WHEN barcode = ? THEN 0 WHEN qr_code = ? THEN 1 ELSE 2 END, id ASC';

        $matches = Product::with(['category', 'supplier'])
            ->where(function ($q) use ($code) {
                $q->where('barcode', $code)
                  ->orWhere('qr_code', $code)
                  ->orWhereRaw('LOWER(sku) = ?', [mb_strtolower($code)]);
            })
            ->orderByRaw($orderSql, [$code, $code])
            ->get();

        return response()->json([
            'success'   => true,
            'code'      => $code,
            'code_type' => $codeType,
            'count'     => $matches->count(),
            'data'      => $matches,
        ]);
    }

    public function bulkStore(Request $request): JsonResponse
    {
        $request->validate([
            'products'                    => 'required|array|min:1|max:50',
            'products.*.name'             => 'required|string|max:255',
            'products.*.sku'              => 'nullable|string|max:100',
            'products.*.barcode'          => 'nullable|string|max:100',
            'products.*.qr_code'          => 'nullable|string|max:500',
            'products.*.code_type'        => 'nullable|in:barcode,qr_code',
            'products.*.unit'             => 'nullable|string|max:50',
            'products.*.category_id'      => 'nullable|exists:categories,id',
            'products.*.new_category'     => 'nullable|string|max:255',
            'products.*.supplier_id'      => 'nullable|exists:suppliers,id',
            'products.*.stock'            => 'required|numeric|min:0',
            'products.*.cost_price'       => 'nullable|numeric|min:0',
            'products.*.price'            => 'required|numeric|min:0',
            'products.*.reorder_level'    => 'nullable|numeric|min:0',
            'products.*.description'      => 'nullable|string',
            'products.*.track_expiry'     => 'nullable|boolean',
            'products.*.manufacture_date' => 'nullable|date',
            'products.*.expiry_date'      => 'nullable|date',
            'images'                      => 'nullable|array',
            'images.*'                    => 'nullable|image|max:5120',
        ]);

        $actor    = auth()->user();
        $tenant   = $actor?->tenant;
        $tenantId = $actor->tenant_id;
        $incomingCount = count($request->input('products', []));

        if ($tenant && ($quotaMsg = \App\Services\SubscriptionService::productQuotaViolation($tenant, $incomingCount, $actor))) {
            return response()->json([
                'success' => false,
                'code'    => 'PRODUCT_LIMIT_REACHED',
                'message' => $quotaMsg,
            ], 403);
        }

        $created    = [];
        $createdIds = [];
        $errors     = [];

        \DB::transaction(function () use ($request, $tenantId, &$created, &$createdIds, &$errors) {
            $incomingProducts = $request->input('products', []);

            // Batch-prefetch existing categories referenced by new_category in 1 query
            $newCategoryNames = collect($incomingProducts)
                ->filter(fn ($d) => empty($d['category_id']) && !empty($d['new_category']))
                ->map(fn ($d) => trim((string) $d['new_category']))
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

            // Batch-prefetch all existing SKUs for prefixes needed in this request in 1 query
            $neededPrefixes = collect($incomingProducts)
                ->filter(fn ($d) => empty($d['sku']))
                ->map(fn ($d) => $this->skuPrefix((string) ($d['name'] ?? '')))
                ->unique()
                ->values()
                ->all();

            $usedSkus = $this->prefetchUsedSkus($neededPrefixes, $tenantId);

            foreach ($incomingProducts as $index => $data) {
                try {
                    // Resolve category from preloaded map (creating only if missing)
                    $categoryId = $data['category_id'] ?? null;
                    if (empty($categoryId) && !empty($data['new_category'])) {
                        $catName = trim((string) $data['new_category']);
                        $cat = $categoriesByName->get($catName);
                        if (!$cat) {
                            $cat = Category::firstOrCreate(
                                ['name' => $catName, 'tenant_id' => $tenantId]
                            );
                            $categoriesByName->put($catName, $cat);
                        }
                        $categoryId = $cat->id;
                    }

                    if (!empty($data['sku'])) {
                        $sku = $data['sku'];
                        $usedSkus[strtolower((string) $sku)] = true;
                    } else {
                        $sku = $this->allocateNextSkuFromMap($this->skuPrefix((string) $data['name']), $usedSkus);
                    }

                    // Handle per-product image upload (disk + durable DB storage)
                    $preparedImage = null;
                    $imagePath = null;
                    if ($request->hasFile("images.$index") && $request->file("images.$index")->isValid()) {
                        $preparedImage = $this->prepareUploadedProductImage($request->file("images.$index"));
                        if ($preparedImage !== null) {
                            $imagePath = $preparedImage['path'];
                            $this->safePutPublicFile($imagePath, $preparedImage['bytes']);
                        }
                    }

                    $barcode  = !empty($data['barcode']) ? $data['barcode'] : null;
                    $qrCode   = !empty($data['qr_code']) ? $data['qr_code'] : null;
                    $codeType = $data['code_type'] ?? ($qrCode && !$barcode ? 'qr_code' : 'barcode');

                    $product = Product::create([
                        'tenant_id'        => $tenantId,
                        'name'             => $data['name'],
                        'sku'              => $sku,
                        'barcode'          => $barcode,
                        'qr_code'          => $qrCode,
                        'code_type'        => $codeType,
                        'unit'             => $data['unit']             ?? null,
                        'category_id'      => $categoryId,
                        'supplier_id'      => !empty($data['supplier_id']) ? $data['supplier_id'] : null,
                        'stock'            => $data['stock'],
                        'cost_price'       => isset($data['cost_price']) && $data['cost_price'] !== '' ? $data['cost_price'] : null,
                        'price'            => $data['price'],
                        'reorder_level'    => isset($data['reorder_level']) && $data['reorder_level'] !== '' ? $data['reorder_level'] : 0,
                        'description'      => $data['description']      ?? null,
                        'track_expiry'     => $data['track_expiry']     ?? false,
                        'manufacture_date' => $data['manufacture_date'] ?? null,
                        'expiry_date'      => $data['expiry_date']      ?? null,
                        'image_path'       => $imagePath,
                    ]);

                    if ($preparedImage !== null) {
                        $this->persistProductImageBlob($product->id, $preparedImage);
                    }

                    $createdIds[] = $product->id;
                } catch (\Exception $e) {
                    $errors[] = ['index' => $index, 'name' => $data['name'] ?? "Product #$index", 'error' => $e->getMessage()];
                }
            }

            // Roll back everything if any product failed
            if (!empty($errors)) {
                throw new \Exception('One or more products failed to save.');
            }

            // Eager-load relations for all created products in a single batched query
            if (!empty($createdIds)) {
                $loadedById = Product::with(['category', 'supplier'])
                    ->whereIn('id', $createdIds)
                    ->get()
                    ->keyBy('id');

                foreach ($createdIds as $id) {
                    if ($loadedById->has($id)) {
                        $created[] = $loadedById->get($id);
                    }
                }
            }
        });

        if (!empty($errors)) {
            return response()->json([
                'success' => false,
                'message' => 'Some products could not be saved.',
                'errors'  => $errors,
            ], 422);
        }

        return response()->json([
            'success'  => true,
            'message'  => count($created) . ' product(s) created successfully.',
            'data'     => $created,
        ], 201);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name'             => 'required|string|max:255',
            'sku'              => 'nullable|string|max:100',
            'barcode'          => 'nullable|string|max:100',
            'qr_code'          => 'nullable|string|max:500',
            'code_type'        => 'nullable|in:barcode,qr_code',
            'unit'             => 'nullable|string|max:50',
            'category_id'      => 'nullable|exists:categories,id',
            'new_category'     => 'nullable|string|max:255',
            'supplier_id'      => 'nullable|exists:suppliers,id',
            'stock'            => 'required|numeric|min:0',
            'cost_price'       => 'nullable|numeric|min:0',
            'price'            => 'required|numeric|min:0',
            'reorder_level'    => 'nullable|numeric|min:0',
            'description'      => 'nullable|string',
            'track_expiry'     => 'nullable|boolean',
            'manufacture_date' => 'nullable|date',
            'expiry_date'      => 'nullable|date|after_or_equal:manufacture_date',
            'image'            => 'nullable|image|max:5120',
        ]);

        $actor  = auth()->user();
        $tenant = $actor?->tenant;
        if ($tenant && ($quotaMsg = \App\Services\SubscriptionService::productQuotaViolation($tenant, 1, $actor))) {
            return response()->json([
                'success' => false,
                'code'    => 'PRODUCT_LIMIT_REACHED',
                'message' => $quotaMsg,
            ], 403);
        }

        // Create a new category on the fly if requested
        if (empty($validated['category_id']) && !empty($validated['new_category'])) {
            $category = Category::create([
                'name'      => $validated['new_category'],
                'tenant_id' => auth()->user()->tenant_id,
            ]);
            $validated['category_id'] = $category->id;
        }

        // Handle image upload (disk + durable DB storage)
        $preparedImage = null;
        $imagePath = null;
        if ($request->hasFile('image') && $request->file('image')->isValid()) {
            $preparedImage = $this->prepareUploadedProductImage($request->file('image'));
            if ($preparedImage !== null) {
                $imagePath = $preparedImage['path'];
                $this->safePutPublicFile($imagePath, $preparedImage['bytes']);
            }
        }

        $barcode  = !empty($validated['barcode']) ? $validated['barcode'] : null;
        $qrCode   = !empty($validated['qr_code']) ? $validated['qr_code'] : null;
        $codeType = $validated['code_type'] ?? ($qrCode && !$barcode ? 'qr_code' : 'barcode');

        $product = Product::create([
            'tenant_id'        => auth()->user()->tenant_id,
            'name'             => $validated['name'],
            'sku'              => $validated['sku'] ?? $this->nextSku($this->skuPrefix($validated['name']), auth()->user()->tenant_id),
            'barcode'          => $barcode,
            'qr_code'          => $qrCode,
            'code_type'        => $codeType,
            'unit'             => $validated['unit'] ?? null,
            'category_id'      => !empty($validated['category_id']) ? $validated['category_id'] : null,
            'supplier_id'      => !empty($validated['supplier_id']) ? $validated['supplier_id'] : null,
            'stock'            => $validated['stock'],
            'cost_price'       => $validated['cost_price'] ?? null,
            'price'            => $validated['price'],
            'reorder_level'    => $validated['reorder_level'] ?? 0,
            'description'      => $validated['description'] ?? null,
            'track_expiry'     => $validated['track_expiry'] ?? false,
            'manufacture_date' => $validated['manufacture_date'] ?? null,
            'expiry_date'      => $validated['expiry_date'] ?? null,
            'image_path'       => $imagePath,
        ]);

        if ($preparedImage !== null) {
            $this->persistProductImageBlob($product->id, $preparedImage);
        }

        return response()->json([
            'success' => true,
            'message' => 'Product created successfully',
            'data'    => $product->load(['category', 'supplier']),
        ], 201);
    }

    public function show(Product $product): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $product->load(['category', 'supplier'])]);
    }

    public function update(Request $request, Product $product): JsonResponse
    {
        $validated = $request->validate([
            'name'             => 'sometimes|required|string|max:255',
            'sku'              => 'nullable|string|max:100',
            'barcode'          => 'nullable|string|max:100',
            'qr_code'          => 'nullable|string|max:500',
            'code_type'        => 'nullable|in:barcode,qr_code',
            'unit'             => 'nullable|string|max:50',
            'category_id'      => 'nullable|exists:categories,id',
            'supplier_id'      => 'nullable|exists:suppliers,id',
            'stock'            => 'sometimes|required|numeric|min:0',
            'cost_price'       => 'nullable|numeric|min:0',
            'price'            => 'sometimes|required|numeric|min:0',
            'reorder_level'    => 'nullable|numeric|min:0',
            'description'      => 'nullable|string',
            'track_expiry'     => 'nullable|boolean',
            'manufacture_date' => 'nullable|date',
            'expiry_date'      => 'nullable|date|after_or_equal:manufacture_date',
            'image'            => 'nullable|image|max:5120',
            'remove_image'     => 'nullable|boolean',
        ]);

        $preparedImage = null;
        if ($request->boolean('remove_image')) {
            $this->safeDeletePublicFile($product->image_path);
            $validated['image_path'] = null;
            $this->deleteProductImageBlob($product->id);
        } elseif ($request->hasFile('image') && $request->file('image')->isValid()) {
            $preparedImage = $this->prepareUploadedProductImage($request->file('image'));
            if ($preparedImage !== null) {
                $this->safeDeletePublicFile($product->image_path);
                $this->safePutPublicFile($preparedImage['path'], $preparedImage['bytes']);
                $validated['image_path'] = $preparedImage['path'];
            }
        }

        unset($validated['image'], $validated['remove_image']);
        if (array_key_exists('barcode', $validated)) {
            $validated['barcode'] = !empty($validated['barcode']) ? $validated['barcode'] : null;
        }
        if (array_key_exists('qr_code', $validated)) {
            $validated['qr_code'] = !empty($validated['qr_code']) ? $validated['qr_code'] : null;
        }
        if (array_key_exists('category_id', $validated)) {
            $validated['category_id'] = !empty($validated['category_id']) ? $validated['category_id'] : null;
        }
        if (array_key_exists('supplier_id', $validated)) {
            $validated['supplier_id'] = !empty($validated['supplier_id']) ? $validated['supplier_id'] : null;
        }
        $product->update($validated);
        if ($preparedImage !== null) {
            $this->persistProductImageBlob($product->id, $preparedImage);
        }
        $product->refresh();

        return response()->json([
            'success' => true,
            'message' => 'Product updated successfully',
            'data'    => $product->load(['category', 'supplier']),
        ]);
    }

    public function destroy(Product $product): JsonResponse
    {
        $this->safeDeletePublicFile($product->image_path);
        $this->deleteProductImageBlob($product->id);
        $product->delete();
        return response()->json(['success' => true, 'message' => 'Product deleted successfully']);
    }

    public function getLowStock(): JsonResponse
    {
        $products = Product::with(['category', 'supplier'])
            ->whereColumn('stock', '<=', 'reorder_level')
            ->get();

        return response()->json(['success' => true, 'data' => $products]);
    }

    /**
     * Serve a product's uploaded image directly via the API.
     * Uses local public disk when available and transparently falls back to durable DB storage
     * so images always load across Railway container restarts, deploys, and without storage symlinks.
     */
    public function serveProductMedia(int $productId)
    {
        $product = Product::withoutGlobalScopes()->find($productId);
        if (!$product) {
            abort(404);
        }

        $path = $product->image_path;

        if ($path && $this->isSafeRelativeStoragePath($path)) {
            try {
                if (Storage::disk('public')->exists($path)) {
                    $bytes = Storage::disk('public')->get($path);
                    if ($bytes !== null && $bytes !== '') {
                        return response($bytes, 200, [
                            'Content-Type'  => $this->guessMimeFromPath($path),
                            'Cache-Control' => 'public, max-age=86400',
                        ]);
                    }
                }
            } catch (\Throwable $e) {
                // Fall back to DB blob below
            }
        }

        if ($this->hasProductImagesTable()) {
            $blob = ProductImage::where('product_id', $product->id)->first();
            if ($blob && !empty($blob->image_data)) {
                $decoded = $this->decodeImageData($blob->image_data, $blob->mime_type);
                if ($decoded !== null) {
                    if ($path && $this->isSafeRelativeStoragePath($path)) {
                        $this->safePutPublicFile($path, $decoded['bytes']);
                    }

                    return response($decoded['bytes'], 200, [
                        'Content-Type'  => $decoded['mime'],
                        'Cache-Control' => 'public, max-age=86400',
                    ]);
                }
            }
        }

        abort(404);
    }

    private function prepareUploadedProductImage(UploadedFile $file): ?array
    {
        $rawBytes = @file_get_contents($file->getRealPath());
        if ($rawBytes === false || $rawBytes === '') {
            return null;
        }

        $mime = strtolower($file->getMimeType() ?: 'image/jpeg');
        $ext = strtolower($file->getClientOriginalExtension() ?: $this->extFromMime($mime));
        $optimized = $this->optimizeImageBytes($rawBytes, $mime, $ext);

        return [
            'path'  => 'products/' . Str::random(40) . '.' . $optimized['ext'],
            'bytes' => $optimized['bytes'],
            'mime'  => $optimized['mime'],
            'ext'   => $optimized['ext'],
        ];
    }

    private function persistProductImageBlob(int $productId, array $prepared): void
    {
        if (!$this->hasProductImagesTable()) {
            return;
        }

        try {
            ProductImage::updateOrCreate(
                ['product_id' => $productId],
                [
                    'mime_type'  => $prepared['mime'],
                    'image_data' => 'data:' . $prepared['mime'] . ';base64,' . base64_encode($prepared['bytes']),
                ]
            );
        } catch (\Throwable $e) {
            Log::warning('Failed to persist product image blob to DB', [
                'product_id' => $productId,
                'error'      => $e->getMessage(),
            ]);
        }
    }

    private function deleteProductImageBlob(int $productId): void
    {
        if (!$this->hasProductImagesTable()) {
            return;
        }

        try {
            ProductImage::where('product_id', $productId)->delete();
        } catch (\Throwable $e) {
            Log::warning('Failed to delete product image blob from DB', [
                'product_id' => $productId,
                'error'      => $e->getMessage(),
            ]);
        }
    }

    private function hasProductImagesTable(): bool
    {
        try {
            return Schema::hasTable('product_images');
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function isSafeRelativeStoragePath(?string $path): bool
    {
        if (!$path || !is_string($path)) {
            return false;
        }
        $trimmed = trim($path);
        if ($trimmed === '' || str_contains($trimmed, '..') || str_contains($trimmed, "\0")) {
            return false;
        }
        if (filter_var($trimmed, FILTER_VALIDATE_URL) || str_starts_with($trimmed, 'data:')) {
            return false;
        }
        return true;
    }

    private function safePutPublicFile(string $path, string $bytes): bool
    {
        try {
            return (bool) Storage::disk('public')->put($path, $bytes);
        } catch (\Throwable $e) {
            Log::warning('Failed to write product image to public disk', [
                'path'  => $path,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    private function safeDeletePublicFile(?string $path): void
    {
        if (!$this->isSafeRelativeStoragePath($path)) {
            return;
        }

        try {
            if (Storage::disk('public')->exists($path)) {
                Storage::disk('public')->delete($path);
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to delete old product image from public disk', [
                'path'  => $path,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function decodeImageData(string $stored, ?string $fallbackMime = null): ?array
    {
        $trimmed = trim($stored);
        $mime = $fallbackMime ?: 'image/jpeg';
        $payload = $trimmed;

        if (str_starts_with($trimmed, 'data:')) {
            $commaPos = strpos($trimmed, ',');
            if ($commaPos === false || $commaPos > 80) {
                return null;
            }
            $header = substr($trimmed, 0, $commaPos);
            if (preg_match('/^data:(image\/[a-z0-9.+-]+);base64$/i', $header, $matches)) {
                $mime = strtolower($matches[1]);
                if ($mime === 'image/jpg') {
                    $mime = 'image/jpeg';
                }
            }
            $payload = substr($trimmed, $commaPos + 1);
        }

        $clean = str_replace(["\r", "\n", "\t", ' '], '', $payload);
        if ($clean === '') {
            return null;
        }

        $bytes = base64_decode($clean, true);
        if ($bytes === false || $bytes === '') {
            return null;
        }

        return [
            'mime'  => $mime,
            'bytes' => $bytes,
        ];
    }

    private function optimizeImageBytes(string $bytes, string $mime, string $ext): array
    {
        $normalizedMime = $mime === 'image/jpg' ? 'image/jpeg' : $mime;
        $normalizedExt = $ext === 'jpeg' ? 'jpg' : $ext;

        if (
            $normalizedMime === 'image/svg+xml'
            || strlen($bytes) <= self::IMAGE_OPTIMIZE_THRESHOLD_BYTES
            || !function_exists('imagecreatefromstring')
        ) {
            return [
                'bytes' => $bytes,
                'mime'  => $normalizedMime,
                'ext'   => $normalizedExt,
            ];
        }

        try {
            $info = @getimagesizefromstring($bytes);
            if ($info === false || empty($info[0]) || empty($info[1])) {
                return ['bytes' => $bytes, 'mime' => $normalizedMime, 'ext' => $normalizedExt];
            }

            [$origWidth, $origHeight] = $info;
            if ($origWidth > 8000 || $origHeight > 8000) {
                return ['bytes' => $bytes, 'mime' => $normalizedMime, 'ext' => $normalizedExt];
            }

            $src = @imagecreatefromstring($bytes);
            if ($src === false) {
                return ['bytes' => $bytes, 'mime' => $normalizedMime, 'ext' => $normalizedExt];
            }

            $scale = min(1.0, self::IMAGE_MAX_DIMENSION / max($origWidth, $origHeight));
            $targetWidth = max(1, (int) round($origWidth * $scale));
            $targetHeight = max(1, (int) round($origHeight * $scale));

            $target = $src;
            if ($scale < 1.0) {
                $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
                if ($canvas !== false) {
                    imagealphablending($canvas, false);
                    imagesavealpha($canvas, true);
                    $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
                    imagefilledrectangle($canvas, 0, 0, $targetWidth, $targetHeight, $transparent);
                    imagecopyresampled($canvas, $src, 0, 0, 0, 0, $targetWidth, $targetHeight, $origWidth, $origHeight);
                    $target = $canvas;
                }
            } else {
                imagealphablending($target, false);
                imagesavealpha($target, true);
            }

            $encoded = null;
            $outMime = $normalizedMime;
            $outExt = $normalizedExt;

            ob_start();
            if ($normalizedMime === 'image/jpeg') {
                imagejpeg($target, null, 82);
                $encoded = ob_get_clean();
            } elseif ($normalizedMime === 'image/webp' && function_exists('imagewebp')) {
                imagewebp($target, null, 82);
                $encoded = ob_get_clean();
            } else {
                imagepng($target, null, 7);
                $encoded = ob_get_clean();
                $outMime = 'image/png';
                $outExt = 'png';
            }

            unset($target, $src);

            if (is_string($encoded) && $encoded !== '' && strlen($encoded) < strlen($bytes)) {
                return [
                    'bytes' => $encoded,
                    'mime'  => $outMime,
                    'ext'   => $outExt,
                ];
            }
        } catch (\Throwable $e) {
            if (ob_get_level() > 0) {
                @ob_end_clean();
            }
        }

        return [
            'bytes' => $bytes,
            'mime'  => $normalizedMime,
            'ext'   => $normalizedExt,
        ];
    }

    private function extFromMime(string $mime): string
    {
        return match (strtolower($mime)) {
            'image/jpeg', 'image/jpg' => 'jpg',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            'image/svg+xml' => 'svg',
            default => 'png',
        };
    }

    private function guessMimeFromPath(string $path): string
    {
        return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            'svg' => 'image/svg+xml',
            default => 'image/png',
        };
    }
}
