<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class SettingsController extends Controller
{
    private const MAX_LOGO_BYTES = 2 * 1024 * 1024; // 2MB hard limit for logo images
    private const MAX_SIGNATURE_BYTES = 2 * 1024 * 1024; // 2MB hard limit for signature images
    private const IMAGE_OPTIMIZE_THRESHOLD_BYTES = 200 * 1024; // Optimize raster assets > 200KB for fast DB persistence
    private const IMAGE_MAX_DIMENSION = 800; // Crisp on Retina screens & printed documents

    /**
     * Get the current tenant's business information
     */
    public function getBusinessInfo(Request $request)
    {
        $tenant = $this->resolveCurrentTenant($request);

        if (!$tenant) {
            return response()->json([
                'success' => false,
                'message' => 'Tenant not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $this->formatTenantPayload($tenant),
        ]);
    }

    /**
     * Update the current tenant's business information
     */
    public function updateBusinessInfo(Request $request)
    {
        $tenant = $this->resolveCurrentTenant($request);

        if (!$tenant) {
            return response()->json([
                'success' => false,
                'message' => 'Tenant not found',
            ], 404);
        }

        // Normalize contacts before validation so blank UI rows never trigger spurious failures
        $input = $request->all();
        if (array_key_exists('contacts', $input) && is_array($input['contacts'])) {
            $input['contacts'] = array_values(array_filter(
                $input['contacts'],
                static fn ($c) => is_array($c) && trim((string) ($c['number'] ?? '')) !== ''
            ));
        }

        $logoRule = 'nullable';
        if ($request->hasFile('logo')) {
            $logoRule = 'file|mimes:jpeg,png,jpg,gif,svg,webp|max:2048';
        } elseif ($request->filled('logo') && is_string($request->logo)) {
            $logoRule = [
                'string',
                static function (string $attribute, mixed $value, \Closure $fail): void {
                    $prefix = substr(ltrim((string) $value), 0, 64);
                    if (!preg_match('/^data:image\/(jpeg|png|jpg|gif|svg\+xml|webp);base64,/i', $prefix)) {
                        $fail('Invalid logo image format. Please upload a PNG, JPG, WEBP, GIF, or SVG image.');
                    }
                },
            ];
        }

        $signatureRule = 'nullable';
        if ($request->hasFile('signature')) {
            $signatureRule = 'file|mimes:jpeg,png,jpg,gif,webp|max:2048';
        } elseif ($request->filled('signature') && is_string($request->signature)) {
            $signatureRule = [
                'string',
                static function (string $attribute, mixed $value, \Closure $fail): void {
                    $prefix = substr(ltrim((string) $value), 0, 64);
                    if (!preg_match('/^data:image\/(jpeg|png|jpg|gif|webp);base64,/i', $prefix)) {
                        $fail('Invalid signature image format. Please upload or draw a valid image.');
                    }
                },
            ];
        }

        $validator = Validator::make($input, [
            'name' => 'sometimes|required|string|max:255',
            'email' => 'sometimes|required|email|max:255|unique:tenants,email,' . $tenant->id,
            'phone' => 'nullable|string|max:50',
            'contacts' => 'nullable|array',
            'contacts.*.type' => 'required|string|max:50',
            'contacts.*.number' => 'required|string|max:50',
            'address' => 'nullable|string',
            'receipt_color' => 'nullable|string|max:30',
            'logo' => $logoRule,
            'tagline' => 'nullable|string|max:255',
            'tin' => 'nullable|string|max:100',
            'website' => 'nullable|string|max:255',
            'bank_name' => 'nullable|string|max:255',
            'account_name' => 'nullable|string|max:255',
            'account_number' => 'nullable|string|max:255',
            'mobile_money_number' => 'nullable|string|max:100',
            'mobile_money_name' => 'nullable|string|max:255',
            'payment_terms' => 'nullable|string|max:255',
            'invoice_notes' => 'nullable|string',
            'enabled_modules' => 'nullable|array',
            'signature' => $signatureRule,
            'remove_logo' => 'nullable|boolean',
            'remove_signature' => 'nullable|boolean',
        ], [
            'logo.max' => 'Logo image must not exceed 2MB.',
            'signature.max' => 'Signature image must not exceed 2MB.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first() ?: 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $fields = [
            'name', 'email', 'phone', 'address', 'tagline', 'tin', 'website',
            'bank_name', 'account_name', 'account_number',
            'mobile_money_number', 'mobile_money_name',
            'payment_terms', 'invoice_notes', 'enabled_modules', 'receipt_color',
        ];

        $hasLogoDataCol = $this->tenantHasColumn('logo_data');
        $hasSignatureDataCol = $this->tenantHasColumn('signature_data');
        $hasReceiptColorCol = $this->tenantHasColumn('receipt_color');

        $updateData = [];
        foreach ($fields as $field) {
            if ($request->has($field)) {
                if ($field === 'receipt_color') {
                    if ($hasReceiptColorCol) {
                        $color = trim((string) ($request->input('receipt_color') ?? ''));
                        $updateData['receipt_color'] = $color !== '' ? $color : ($tenant->receipt_color ?: 'rose');
                    }
                    continue;
                }
                $updateData[$field] = $request->input($field);
            }
        }

        // Handle contacts separately to ensure proper array format
        if ($request->has('contacts')) {
            $updateData['contacts'] = is_array($input['contacts'] ?? null) ? array_values($input['contacts']) : [];
        }

        $logoDiskWritten = false;
        $signatureDiskWritten = false;

        // Handle Logo Removal or Upload (2MB max; stored both on disk and durably in DB for production resilience)
        if ($request->boolean('remove_logo') || $request->input('remove_logo') === true) {
            $this->safeDeletePublicFile($tenant->logo_path);
            $updateData['logo_path'] = null;
            if ($hasLogoDataCol) {
                $updateData['logo_data'] = null;
            }
        } elseif ($request->hasFile('logo') && $request->file('logo')->isValid()) {
            $file = $request->file('logo');
            $rawBytes = @file_get_contents($file->getRealPath());
            if ($rawBytes === false || $rawBytes === '') {
                return response()->json([
                    'success' => false,
                    'message' => 'Could not read the uploaded logo file. Please try again.',
                    'errors' => ['logo' => ['Could not read the uploaded logo file.']],
                ], 422);
            }
            if (strlen($rawBytes) > self::MAX_LOGO_BYTES) {
                return response()->json([
                    'success' => false,
                    'message' => 'Logo image must not exceed 2MB.',
                    'errors' => ['logo' => ['Logo image must not exceed 2MB.']],
                ], 422);
            }

            $mime = strtolower($file->getMimeType() ?: 'image/png');
            $ext = strtolower($file->getClientOriginalExtension() ?: $this->extFromMime($mime));
            $optimized = $this->optimizeImageBytes($rawBytes, $mime, $ext);

            $this->safeDeletePublicFile($tenant->logo_path);
            $fileName = 'logos/' . Str::random(40) . '.' . $optimized['ext'];
            $logoDiskWritten = $this->safePutPublicFile($fileName, $optimized['bytes']);

            $updateData['logo_path'] = $fileName;
            if ($hasLogoDataCol) {
                $updateData['logo_data'] = 'data:' . $optimized['mime'] . ';base64,' . base64_encode($optimized['bytes']);
            }
        } elseif ($request->filled('logo') && is_string($request->logo) && str_starts_with(ltrim($request->logo), 'data:image/')) {
            $parsed = $this->parseDataImageUri($request->logo);
            if ($parsed === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid logo image data.',
                    'errors' => ['logo' => ['Invalid logo image data.']],
                ], 422);
            }
            if (strlen($parsed['bytes']) > self::MAX_LOGO_BYTES) {
                return response()->json([
                    'success' => false,
                    'message' => 'Logo image must not exceed 2MB.',
                    'errors' => ['logo' => ['Logo image must not exceed 2MB.']],
                ], 422);
            }

            $optimized = $this->optimizeImageBytes($parsed['bytes'], $parsed['mime'], $parsed['ext']);

            $this->safeDeletePublicFile($tenant->logo_path);
            $fileName = 'logos/' . Str::random(40) . '.' . $optimized['ext'];
            $logoDiskWritten = $this->safePutPublicFile($fileName, $optimized['bytes']);

            $updateData['logo_path'] = $fileName;
            if ($hasLogoDataCol) {
                $updateData['logo_data'] = 'data:' . $optimized['mime'] . ';base64,' . base64_encode($optimized['bytes']);
            }
        }

        // Handle Digital Signature Removal or Upload (stored on disk and durably in DB so it always appears in production)
        if ($request->boolean('remove_signature') || $request->input('remove_signature') === true) {
            $this->safeDeletePublicFile($tenant->signature_path);
            $updateData['signature_path'] = null;
            if ($hasSignatureDataCol) {
                $updateData['signature_data'] = null;
            }
        } elseif ($request->hasFile('signature') && $request->file('signature')->isValid()) {
            $file = $request->file('signature');
            $rawBytes = @file_get_contents($file->getRealPath());
            if ($rawBytes === false || $rawBytes === '') {
                return response()->json([
                    'success' => false,
                    'message' => 'Could not read the uploaded signature file. Please try again.',
                    'errors' => ['signature' => ['Could not read the uploaded signature file.']],
                ], 422);
            }
            if (strlen($rawBytes) > self::MAX_SIGNATURE_BYTES) {
                return response()->json([
                    'success' => false,
                    'message' => 'Signature image must not exceed 2MB.',
                    'errors' => ['signature' => ['Signature image must not exceed 2MB.']],
                ], 422);
            }

            $mime = strtolower($file->getMimeType() ?: 'image/png');
            $ext = strtolower($file->getClientOriginalExtension() ?: $this->extFromMime($mime));
            $optimized = $this->optimizeImageBytes($rawBytes, $mime, $ext);

            $this->safeDeletePublicFile($tenant->signature_path);
            $fileName = 'signatures/' . Str::random(40) . '.' . $optimized['ext'];
            $signatureDiskWritten = $this->safePutPublicFile($fileName, $optimized['bytes']);

            $updateData['signature_path'] = $fileName;
            if ($hasSignatureDataCol) {
                $updateData['signature_data'] = 'data:' . $optimized['mime'] . ';base64,' . base64_encode($optimized['bytes']);
            }
        } elseif ($request->filled('signature') && is_string($request->signature) && str_starts_with(ltrim($request->signature), 'data:image/')) {
            $parsed = $this->parseDataImageUri($request->signature);
            if ($parsed === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid signature image data.',
                    'errors' => ['signature' => ['Invalid signature image data.']],
                ], 422);
            }
            if (strlen($parsed['bytes']) > self::MAX_SIGNATURE_BYTES) {
                return response()->json([
                    'success' => false,
                    'message' => 'Signature image must not exceed 2MB.',
                    'errors' => ['signature' => ['Signature image must not exceed 2MB.']],
                ], 422);
            }

            $optimized = $this->optimizeImageBytes($parsed['bytes'], $parsed['mime'], $parsed['ext']);

            $this->safeDeletePublicFile($tenant->signature_path);
            $fileName = 'signatures/' . Str::random(40) . '.' . $optimized['ext'];
            $signatureDiskWritten = $this->safePutPublicFile($fileName, $optimized['bytes']);

            $updateData['signature_path'] = $fileName;
            if ($hasSignatureDataCol) {
                $updateData['signature_data'] = 'data:' . $optimized['mime'] . ';base64,' . base64_encode($optimized['bytes']);
            }
        }

        try {
            $tenant->update($updateData);
        } catch (QueryException $e) {
            $errorMsg = $e->getMessage();
            Log::error('SettingsController::updateBusinessInfo QueryException', [
                'tenant_id' => $tenant->id,
                'sql_state' => $e->getCode(),
                'message' => Str::limit($errorMsg, 500),
            ]);

            // Friendly 422 for column-length truncation (e.g., phone > 20 chars before widening migration runs)
            if (str_contains($errorMsg, '1406') || str_contains(strtolower($errorMsg), 'data too long')) {
                return response()->json([
                    'success' => false,
                    'message' => 'One of the entered text fields (such as phone number) exceeds the maximum allowed length. Please shorten it and try again.',
                ], 422);
            }

            // Fallback if DB rejects large blob columns (e.g. missing migration or MySQL max_allowed_packet)
            $hadBlobs = array_key_exists('logo_data', $updateData) || array_key_exists('signature_data', $updateData);
            if ($hadBlobs) {
                $fallbackData = $updateData;
                unset($fallbackData['logo_data'], $fallbackData['signature_data']);

                // If disk write did not succeed either, avoid pointing logo_path/signature_path to missing files
                if (array_key_exists('logo_data', $updateData) && !$logoDiskWritten) {
                    unset($fallbackData['logo_path']);
                }
                if (array_key_exists('signature_data', $updateData) && !$signatureDiskWritten) {
                    unset($fallbackData['signature_path']);
                }

                try {
                    $tenant->update($fallbackData);
                } catch (\Throwable $retryError) {
                    Log::error('SettingsController::updateBusinessInfo fallback update failed', [
                        'tenant_id' => $tenant->id,
                        'message' => Str::limit($retryError->getMessage(), 500),
                    ]);

                    return response()->json([
                        'success' => false,
                        'message' => 'Could not save business settings. Please try a smaller logo image or try again shortly.',
                    ], 422);
                }
            } else {
                throw $e;
            }
        }

        $tenant->refresh();

        return response()->json([
            'success' => true,
            'message' => 'Business information updated successfully',
            'data' => $this->formatTenantPayload($tenant),
        ]);
    }

    /**
     * Update the current tenant's enabled modules
     */
    public function updateModules(Request $request)
    {
        $tenant = $this->resolveCurrentTenant($request);

        if (!$tenant) {
            return response()->json([
                'success' => false,
                'message' => 'Tenant not found',
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'enabled_modules' => 'required|array',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $modules = $request->input('enabled_modules', []);
        $current = $tenant->enabled_modules ?? Tenant::DEFAULT_MODULES;
        $merged  = array_merge($current, $modules);
        $actor   = $request->user();

        if (!$actor || !$actor->hasRole('developer')) {
            $merged = \App\Services\SubscriptionService::clampModulesToPlan($tenant->subscription_plan, $merged);
        }

        $tenant->update(['enabled_modules' => $merged]);
        $tenant->refresh();

        return response()->json([
            'success' => true,
            'message' => 'System modules updated successfully',
            'data' => [
                'enabled_modules' => $tenant->enabled_modules,
            ],
        ]);
    }

    /**
     * Serve a tenant's uploaded logo or digital signature directly via the API.
     * Falls back to the database blob if the local disk file is missing (e.g. after a production deploy).
     */
    public function serveTenantMedia(Tenant $tenant, string $type)
    {
        if (!in_array($type, ['logo', 'signature'], true)) {
            abort(404);
        }

        $path = $type === 'logo' ? $tenant->logo_path : $tenant->signature_path;
        $inlineData = $type === 'logo' ? ($tenant->logo_data ?? null) : ($tenant->signature_data ?? null);

        if ($path && $this->isSafeRelativeStoragePath($path)) {
            try {
                if (Storage::disk('public')->exists($path)) {
                    $bytes = Storage::disk('public')->get($path);
                    if ($bytes !== null && $bytes !== '') {
                        $mime = $this->guessMimeFromPath($path);
                        return response($bytes, 200, [
                            'Content-Type' => $mime,
                            'Cache-Control' => 'public, max-age=86400',
                        ]);
                    }
                }
            } catch (\Throwable $e) {
                // Fall back to DB blob below
            }
        }

        if ($inlineData && str_starts_with($inlineData, 'data:image/')) {
            $parsed = $this->parseDataImageUri($inlineData);
            if ($parsed !== null) {
                if ($path && $this->isSafeRelativeStoragePath($path)) {
                    $this->safePutPublicFile($path, $parsed['bytes']);
                }

                return response($parsed['bytes'], 200, [
                    'Content-Type' => $parsed['mime'],
                    'Cache-Control' => 'public, max-age=86400',
                ]);
            }
        }

        abort(404);
    }

    /**
     * Serve legacy public logo/signature files without relying on a public/storage symlink.
     */
    public function servePublicMedia(string $path)
    {
        $clean = ltrim($path, '/');
        if (str_contains($clean, '..') || !preg_match('/^(logos|signatures|products)\/[A-Za-z0-9._-]+$/', $clean)) {
            abort(404);
        }

        try {
            if (!Storage::disk('public')->exists($clean)) {
                abort(404);
            }

            return response(Storage::disk('public')->get($clean), 200, [
                'Content-Type' => $this->guessMimeFromPath($clean),
                'Cache-Control' => 'public, max-age=86400',
            ]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            abort(404);
        }
    }

    private function resolveCurrentTenant(Request $request): ?Tenant
    {
        $tenantId = $request->user()?->tenant_id
            ?? (app()->has('current_tenant') ? app('current_tenant')->id : null)
            ?? $request->tenant_id;

        return $tenantId ? Tenant::find($tenantId) : null;
    }

    private function formatTenantPayload(Tenant $tenant): array
    {
        return [
            'id' => $tenant->id,
            'name' => $tenant->name,
            'email' => $tenant->email,
            'phone' => $tenant->phone,
            'contacts' => $tenant->contacts ?? [],
            'address' => $tenant->address,
            'receipt_color' => $tenant->receipt_color ?? 'rose',
            'logo_path' => $tenant->logo_path,
            'logo_url' => $tenant->logo_url,
            'signature_path' => $tenant->signature_path,
            'signature_url' => $tenant->signature_url,
            'tagline' => $tenant->tagline,
            'tin' => $tenant->tin,
            'website' => $tenant->website,
            'bank_name' => $tenant->bank_name,
            'account_name' => $tenant->account_name,
            'account_number' => $tenant->account_number,
            'mobile_money_number' => $tenant->mobile_money_number,
            'mobile_money_name' => $tenant->mobile_money_name,
            'payment_terms' => $tenant->payment_terms,
            'invoice_notes' => $tenant->invoice_notes,
            'enabled_modules' => $tenant->enabled_modules,
            'subscription_plan' => \App\Services\SubscriptionService::slugForPlan($tenant->subscription_plan) ?? 'free',
            'subscription_status' => $tenant->subscription_status ?? 'trial',
            'effective_subscription_status' => $tenant->effectiveSubscriptionStatus(),
            'subscription_expires_at' => $tenant->effectiveSubscriptionExpiresAt(),
            'remaining_subscription_days' => $tenant->remainingSubscriptionDays(),
            'is_subscription_expired' => $tenant->isSubscriptionExpired(),
            'plan_limits' => $tenant->plan_limits,
            'created_at' => $tenant->created_at,
            'updated_at' => $tenant->updated_at,
        ];
    }

    private function tenantHasColumn(string $column): bool
    {
        try {
            return Schema::hasColumn('tenants', $column);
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
            Log::warning('Failed to delete old public branding file', [
                'path' => $path,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function safePutPublicFile(string $path, string $bytes): bool
    {
        try {
            return (bool) Storage::disk('public')->put($path, $bytes);
        } catch (\Throwable $e) {
            // Disk may be read-only on ephemeral hosts; DB blob still serves the asset cleanly
            Log::warning('Failed to write public branding file to disk', [
                'path' => $path,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Zero-backtracking parser for base64 image data URIs (immune to PCRE JIT/backtrack limits on large uploads).
     */
    private function parseDataImageUri(string $dataUri): ?array
    {
        $trimmed = trim($dataUri);
        $commaPos = strpos($trimmed, ',');
        if ($commaPos === false || $commaPos > 80) {
            return null;
        }

        $header = substr($trimmed, 0, $commaPos);
        if (!preg_match('/^data:(image\/(jpeg|jpg|png|gif|webp|svg\+xml));base64$/i', $header, $matches)) {
            return null;
        }

        $mime = strtolower($matches[1]);
        $subtype = strtolower($matches[2]);
        $rawPayload = substr($trimmed, $commaPos + 1);
        $payload = str_replace(["\r", "\n", "\t", ' '], '', $rawPayload);
        if ($payload === '') {
            return null;
        }

        $bytes = base64_decode($payload, true);
        if ($bytes === false || $bytes === '') {
            return null;
        }

        $ext = match ($subtype) {
            'jpeg', 'jpg' => 'jpg',
            'svg+xml' => 'svg',
            default => $subtype,
        };

        return [
            'mime' => $mime === 'image/jpg' ? 'image/jpeg' : $mime,
            'ext' => $ext,
            'bytes' => $bytes,
        ];
    }

    /**
     * Optimize large raster branding assets (> 200KB) via GD while preserving transparency,
     * keeping MySQL packets tiny and tenant queries fast in production.
     */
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
                'mime' => $normalizedMime,
                'ext' => $normalizedExt,
            ];
        }

        try {
            $info = @getimagesizefromstring($bytes);
            if ($info === false || empty($info[0]) || empty($info[1])) {
                return ['bytes' => $bytes, 'mime' => $normalizedMime, 'ext' => $normalizedExt];
            }

            [$origWidth, $origHeight] = $info;
            // Guard against memory exhaustion from extreme dimensions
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
                imagejpeg($target, null, 84);
                $encoded = ob_get_clean();
            } elseif ($normalizedMime === 'image/webp' && function_exists('imagewebp')) {
                imagewebp($target, null, 84);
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
                    'mime' => $outMime,
                    'ext' => $outExt,
                ];
            }
        } catch (\Throwable $e) {
            if (ob_get_level() > 0) {
                @ob_end_clean();
            }
        }

        return [
            'bytes' => $bytes,
            'mime' => $normalizedMime,
            'ext' => $normalizedExt,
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
