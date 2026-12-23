<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use App\Models\Tenant;

class SettingsController extends Controller
{
    /**
     * Get the current tenant's business information
     */
    public function getBusinessInfo(Request $request)
    {
        $tenantId = $request->tenant_id ?? $request->user()?->tenant_id;
        $tenant = Tenant::find($tenantId);
        
        if (!$tenant) {
            return response()->json([
                'success' => false,
                'message' => 'Tenant not found'
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => [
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
            ]
        ]);
    }

    /**
     * Update the current tenant's business information
     */
    public function updateBusinessInfo(Request $request)
    {
        $tenantId = $request->tenant_id ?? $request->user()?->tenant_id;
        $tenant = Tenant::find($tenantId);
        
        if (!$tenant) {
            return response()->json([
                'success' => false,
                'message' => 'Tenant not found'
            ], 404);
        }

        $maxLogoBytes = 2 * 1024 * 1024; // 2MB hard limit for logo images
        $maxSignatureBytes = 2 * 1024 * 1024; // 2MB hard limit for signature images

        $logoRule = 'nullable';
        if ($request->hasFile('logo')) {
            $logoRule = 'file|mimes:jpeg,png,jpg,gif,svg,webp|max:2048';
        } elseif ($request->filled('logo') && is_string($request->logo)) {
            $logoRule = ['string', 'regex:/^data:image\/(jpeg|png|jpg|gif|svg\+xml|webp);base64,/i'];
        }

        $signatureRule = 'nullable';
        if ($request->hasFile('signature')) {
            $signatureRule = 'file|mimes:jpeg,png,jpg,gif,webp|max:2048';
        } elseif ($request->filled('signature') && is_string($request->signature)) {
            $signatureRule = ['string', 'regex:/^data:image\/(jpeg|png|jpg|gif|webp);base64,/i'];
        }

        $validator = Validator::make($request->all(), [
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
                'errors' => $validator->errors()
            ], 422);
        }

        $fields = [
            'name', 'email', 'phone', 'address', 'tagline', 'tin', 'website',
            'bank_name', 'account_name', 'account_number',
            'mobile_money_number', 'mobile_money_name',
            'payment_terms', 'invoice_notes', 'enabled_modules', 'receipt_color'
        ];

        $updateData = [];
        foreach ($fields as $field) {
            if ($request->has($field)) {
                $updateData[$field] = $request->input($field);
            }
        }
        
        // Handle contacts separately to ensure proper array format
        if ($request->has('contacts')) {
            $contacts = $request->input('contacts');
            $updateData['contacts'] = is_array($contacts) ? array_values($contacts) : [];
        }

        // Handle Logo Removal or Upload (2MB max; stored both on disk and durably in DB for production resilience)
        if ($request->boolean('remove_logo') || $request->input('remove_logo') === true) {
            if ($tenant->logo_path && Storage::disk('public')->exists($tenant->logo_path)) {
                Storage::disk('public')->delete($tenant->logo_path);
            }
            $updateData['logo_path'] = null;
            $updateData['logo_data'] = null;
        } elseif ($request->hasFile('logo') && $request->file('logo')->isValid()) {
            $file = $request->file('logo');
            $rawBytes = @file_get_contents($file->getRealPath());
            if ($rawBytes !== false && strlen($rawBytes) > $maxLogoBytes) {
                return response()->json([
                    'success' => false,
                    'message' => 'Logo image must not exceed 2MB.',
                    'errors' => ['logo' => ['Logo image must not exceed 2MB.']],
                ], 422);
            }
            if ($tenant->logo_path && Storage::disk('public')->exists($tenant->logo_path)) {
                Storage::disk('public')->delete($tenant->logo_path);
            }
            $updateData['logo_path'] = $file->store('logos', 'public');
            if ($rawBytes !== false) {
                $mime = $file->getMimeType() ?: 'image/png';
                $updateData['logo_data'] = 'data:' . $mime . ';base64,' . base64_encode($rawBytes);
            }
        } elseif ($request->filled('logo') && is_string($request->logo) && str_starts_with($request->logo, 'data:image/')) {
            $parsed = $this->parseDataImageUri($request->logo);
            if ($parsed === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid logo image data.',
                    'errors' => ['logo' => ['Invalid logo image data.']],
                ], 422);
            }
            if (strlen($parsed['bytes']) > $maxLogoBytes) {
                return response()->json([
                    'success' => false,
                    'message' => 'Logo image must not exceed 2MB.',
                    'errors' => ['logo' => ['Logo image must not exceed 2MB.']],
                ], 422);
            }
            if ($tenant->logo_path && Storage::disk('public')->exists($tenant->logo_path)) {
                Storage::disk('public')->delete($tenant->logo_path);
            }
            $fileName = 'logos/' . Str::random(40) . '.' . $parsed['ext'];
            try {
                Storage::disk('public')->put($fileName, $parsed['bytes']);
            } catch (\Throwable $e) {
                // Disk may be read-only on ephemeral hosts; DB blob still serves the asset cleanly
            }
            $updateData['logo_path'] = $fileName;
            $updateData['logo_data'] = 'data:' . $parsed['mime'] . ';base64,' . base64_encode($parsed['bytes']);
        }

        // Handle Digital Signature Removal or Upload (stored on disk and durably in DB so it always appears in production)
        if ($request->boolean('remove_signature') || $request->input('remove_signature') === true) {
            if ($tenant->signature_path && Storage::disk('public')->exists($tenant->signature_path)) {
                Storage::disk('public')->delete($tenant->signature_path);
            }
            $updateData['signature_path'] = null;
            $updateData['signature_data'] = null;
        } elseif ($request->hasFile('signature') && $request->file('signature')->isValid()) {
            $file = $request->file('signature');
            $rawBytes = @file_get_contents($file->getRealPath());
            if ($rawBytes !== false && strlen($rawBytes) > $maxSignatureBytes) {
                return response()->json([
                    'success' => false,
                    'message' => 'Signature image must not exceed 2MB.',
                    'errors' => ['signature' => ['Signature image must not exceed 2MB.']],
                ], 422);
            }
            if ($tenant->signature_path && Storage::disk('public')->exists($tenant->signature_path)) {
                Storage::disk('public')->delete($tenant->signature_path);
            }
            $updateData['signature_path'] = $file->store('signatures', 'public');
            if ($rawBytes !== false) {
                $mime = $file->getMimeType() ?: 'image/png';
                $updateData['signature_data'] = 'data:' . $mime . ';base64,' . base64_encode($rawBytes);
            }
        } elseif ($request->filled('signature') && is_string($request->signature) && str_starts_with($request->signature, 'data:image/')) {
            $parsed = $this->parseDataImageUri($request->signature);
            if ($parsed === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid signature image data.',
                    'errors' => ['signature' => ['Invalid signature image data.']],
                ], 422);
            }
            if (strlen($parsed['bytes']) > $maxSignatureBytes) {
                return response()->json([
                    'success' => false,
                    'message' => 'Signature image must not exceed 2MB.',
                    'errors' => ['signature' => ['Signature image must not exceed 2MB.']],
                ], 422);
            }
            if ($tenant->signature_path && Storage::disk('public')->exists($tenant->signature_path)) {
                Storage::disk('public')->delete($tenant->signature_path);
            }
            $fileName = 'signatures/' . Str::random(40) . '.' . $parsed['ext'];
            try {
                Storage::disk('public')->put($fileName, $parsed['bytes']);
            } catch (\Throwable $e) {
                // Disk may be read-only on ephemeral hosts; DB blob still serves the asset cleanly
            }
            $updateData['signature_path'] = $fileName;
            $updateData['signature_data'] = 'data:' . $parsed['mime'] . ';base64,' . base64_encode($parsed['bytes']);
        }

        $tenant->update($updateData);
        $tenant->refresh();

        return response()->json([
            'success' => true,
            'message' => 'Business information updated successfully',
            'data' => [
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
                'subscription_plan' => $tenant->subscription_plan ?? 'trial',
                'subscription_status' => $tenant->subscription_status ?? 'trial',
                'subscription_expires_at' => $tenant->subscription_expires_at,
                'updated_at' => $tenant->updated_at,
            ]
        ]);
    }

    /**
     * Update the current tenant's enabled modules
     */
    public function updateModules(Request $request)
    {
        $tenantId = $request->tenant_id ?? $request->user()?->tenant_id;
        $tenant = Tenant::find($tenantId);
        
        if (!$tenant) {
            return response()->json([
                'success' => false,
                'message' => 'Tenant not found'
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'enabled_modules' => 'required|array',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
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
                'enabled_modules' => $tenant->enabled_modules
            ]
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
        $inlineData = $type === 'logo' ? $tenant->logo_data : $tenant->signature_data;

        if ($path && !filter_var($path, FILTER_VALIDATE_URL) && Storage::disk('public')->exists($path)) {
            $bytes = Storage::disk('public')->get($path);
            $mime = $this->guessMimeFromPath($path);
            return response($bytes, 200, [
                'Content-Type' => $mime,
                'Cache-Control' => 'public, max-age=86400',
            ]);
        }

        if ($inlineData && str_starts_with($inlineData, 'data:image/')) {
            $parsed = $this->parseDataImageUri($inlineData);
            if ($parsed !== null) {
                if ($path && !filter_var($path, FILTER_VALIDATE_URL)) {
                    try {
                        Storage::disk('public')->put($path, $parsed['bytes']);
                    } catch (\Throwable $e) {
                        // Ignore read-only filesystem errors
                    }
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
        if (str_contains($clean, '..') || !preg_match('/^(logos|signatures)\/[A-Za-z0-9._-]+$/', $clean)) {
            abort(404);
        }

        if (!Storage::disk('public')->exists($clean)) {
            abort(404);
        }

        return response(Storage::disk('public')->get($clean), 200, [
            'Content-Type' => $this->guessMimeFromPath($clean),
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    private function parseDataImageUri(string $dataUri): ?array
    {
        if (!preg_match('/^data:(image\/(jpeg|jpg|png|gif|webp|svg\+xml));base64,(.+)$/is', trim($dataUri), $matches)) {
            return null;
        }

        $mime = strtolower($matches[1]);
        $subtype = strtolower($matches[2]);
        $payload = preg_replace('/\s+/', '', $matches[3]);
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
