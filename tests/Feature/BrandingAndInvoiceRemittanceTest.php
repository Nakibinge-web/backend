<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BrandingAndInvoiceRemittanceTest extends TestCase
{
    use RefreshDatabase;

    private const TINY_PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    private function createTenantOwner(): array
    {
        $tenant = Tenant::create([
            'name'                    => 'Catalog Test Shop',
            'email'                   => 'shop_' . uniqid() . '@example.com',
            'phone'                   => '+256700111222',
            'address'                 => 'Kampala Road',
            'subscription_plan'       => 'business_plus',
            'subscription_status'     => 'active',
            'subscription_expires_at' => now()->addDays(30),
        ]);

        $ownerRole = Role::firstOrCreate(
            ['name' => 'owner', 'tenant_id' => null],
            ['description' => 'Owner', 'is_default' => true]
        );

        $owner = User::create([
            'tenant_id' => $tenant->id,
            'name'      => 'Shop Owner',
            'email'     => 'owner_' . uniqid() . '@example.com',
            'username'  => 'owner_' . uniqid(),
            'password'  => Hash::make('Password1!'),
            'is_active' => true,
        ]);

        $owner->roles()->attach($ownerRole->id);
        app()->instance('current_tenant', $tenant);

        return [$owner, $tenant];
    }

    public function test_logo_exceeding_2mb_is_rejected_with_422(): void
    {
        Storage::fake('public');
        [$owner, $tenant] = $this->createTenantOwner();

        // 1. Oversized base64 payload (> 2MB)
        $oversizedRaw = str_repeat('A', (2 * 1024 * 1024) + 128);
        $oversizedDataUri = 'data:image/png;base64,' . base64_encode($oversizedRaw);

        $base64Res = $this->actingAs($owner, 'sanctum')->postJson('/api/settings/business?tenant_id=' . $tenant->id, [
            'name' => $tenant->name,
            'logo' => $oversizedDataUri,
        ]);

        $base64Res->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Logo image must not exceed 2MB.');

        // 2. Oversized multipart file (> 2048 KB)
        $oversizedFile = UploadedFile::fake()->create('huge-logo.png', 2100, 'image/png');
        $multipartRes = $this->actingAs($owner, 'sanctum')->post('/api/settings/business?tenant_id=' . $tenant->id, [
            'name' => $tenant->name,
            'logo' => $oversizedFile,
        ], ['Accept' => 'application/json']);

        $multipartRes->assertStatus(422);
    }

    public function test_logo_and_signature_persist_in_database_and_serve_without_disk_files(): void
    {
        Storage::fake('public');
        [$owner, $tenant] = $this->createTenantOwner();

        $pngDataUri = 'data:image/png;base64,' . self::TINY_PNG_BASE64;
        $expectedBytes = base64_decode(self::TINY_PNG_BASE64, true);

        $saveRes = $this->actingAs($owner, 'sanctum')->postJson('/api/settings/business?tenant_id=' . $tenant->id, [
            'name'      => 'Catalog Test Shop',
            'logo'      => $pngDataUri,
            'signature' => $pngDataUri,
        ]);

        $saveRes->assertStatus(200)->assertJsonPath('success', true);

        $logoUrl = $saveRes->json('data.logo_url');
        $signatureUrl = $saveRes->json('data.signature_url');

        $this->assertStringContainsString("/api/media/tenants/{$tenant->id}/logo", $logoUrl);
        $this->assertStringContainsString("/api/media/tenants/{$tenant->id}/signature", $signatureUrl);
        $this->assertArrayNotHasKey('logo_data', $saveRes->json('data'));
        $this->assertArrayNotHasKey('signature_data', $saveRes->json('data'));

        $tenant->refresh();
        $this->assertNotEmpty($tenant->logo_data);
        $this->assertNotEmpty($tenant->signature_data);

        // Simulate ephemeral production storage / missing symlink by deleting disk files
        Storage::disk('public')->delete([$tenant->logo_path, $tenant->signature_path]);
        $this->assertFalse(Storage::disk('public')->exists($tenant->logo_path));
        $this->assertFalse(Storage::disk('public')->exists($tenant->signature_path));

        // Public media routes must still serve both logo & signature from DB blob fallback
        $logoFetch = $this->get("/api/media/tenants/{$tenant->id}/logo");
        $logoFetch->assertStatus(200);
        $this->assertSame('image/png', $logoFetch->headers->get('Content-Type'));
        $this->assertSame($expectedBytes, $logoFetch->getContent());

        $sigFetch = $this->get("/api/media/tenants/{$tenant->id}/signature");
        $sigFetch->assertStatus(200);
        $this->assertSame('image/png', $sigFetch->headers->get('Content-Type'));
        $this->assertSame($expectedBytes, $sigFetch->getContent());
    }

    public function test_invoice_persists_editable_invoicing_tax_and_remittance_fields(): void
    {
        [$owner, $tenant] = $this->createTenantOwner();

        // Configure defaults in System Settings
        $this->actingAs($owner, 'sanctum')->postJson('/api/settings/business?tenant_id=' . $tenant->id, [
            'name'                => $tenant->name,
            'tin'                 => '1009998887',
            'payment_terms'       => 'Net 14 Days',
            'bank_name'           => 'Stanbic Bank',
            'account_name'        => 'Catalog Default Ltd',
            'account_number'      => '903000111222',
            'mobile_money_number' => '+256772111222',
            'mobile_money_name'   => 'Catalog MoMo',
            'invoice_notes'       => 'Default invoice note',
        ])->assertStatus(200);

        // Create invoice with user-edited remittance fields
        $invoiceRes = $this->actingAs($owner, 'sanctum')->postJson('/api/invoices', [
            'invoice_date'        => '2026-12-14',
            'due_date'            => '2026-12-28',
            'customer_name'       => 'Grace Namono',
            'payment_status'      => 'due',
            'amount_paid'         => 0,
            'tin'                 => '1005554443',
            'payment_terms'       => 'Due in 7 Days',
            'bank_name'           => 'ABSA Bank Uganda',
            'account_name'        => 'Custom Project Escrow',
            'account_number'      => '6008040719',
            'mobile_money_number' => '+256701999888',
            'mobile_money_name'   => 'Custom MoMo Merchant',
            'notes'               => 'Please reference INV number on transfer.',
            'items'               => [
                ['description' => 'Laptop Stand', 'quantity' => 2, 'price' => 150000, 'subtotal' => 300000],
            ],
        ]);

        $invoiceRes->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.tin', '1005554443')
            ->assertJsonPath('data.payment_terms', 'Due in 7 Days')
            ->assertJsonPath('data.bank_name', 'ABSA Bank Uganda')
            ->assertJsonPath('data.account_name', 'Custom Project Escrow')
            ->assertJsonPath('data.account_number', '6008040719')
            ->assertJsonPath('data.mobile_money_number', '+256701999888')
            ->assertJsonPath('data.mobile_money_name', 'Custom MoMo Merchant')
            ->assertJsonPath('data.notes', 'Please reference INV number on transfer.');

        $stored = Invoice::findOrFail($invoiceRes->json('data.id'));
        $this->assertSame('ABSA Bank Uganda', $stored->bank_name);
        $this->assertSame('6008040719', $stored->account_number);
        $this->assertSame('1005554443', $stored->tin);
    }

    public function test_converting_quotation_to_invoice_inherits_tenant_remittance_settings(): void
    {
        [$owner, $tenant] = $this->createTenantOwner();

        $tenant->update([
            'tin'                 => '1001234567',
            'payment_terms'       => 'Due upon receipt',
            'bank_name'           => 'Centenary Bank',
            'account_name'        => 'Catalog Plus SMC',
            'account_number'      => '3100045678',
            'mobile_money_number' => '+256774123456',
            'mobile_money_name'   => 'Catalog Plus',
            'invoice_notes'       => 'Thank you for your business!',
        ]);
        $owner->refresh();

        $qtRes = $this->actingAs($owner, 'sanctum')->postJson('/api/quotations', [
            'quotation_date' => '2026-12-14',
            'valid_until'    => '2026-12-30',
            'customer_name'  => 'David Kato',
            'items'          => [
                ['description' => 'Wireless Mouse', 'quantity' => 3, 'price' => 45000, 'subtotal' => 135000],
            ],
        ]);
        $qtRes->assertStatus(201);

        $convRes = $this->actingAs($owner, 'sanctum')->postJson('/api/quotations/' . $qtRes->json('data.id') . '/convert');
        $convRes->assertStatus(200)
            ->assertJsonPath('data.invoice.tin', '1001234567')
            ->assertJsonPath('data.invoice.payment_terms', 'Due upon receipt')
            ->assertJsonPath('data.invoice.bank_name', 'Centenary Bank')
            ->assertJsonPath('data.invoice.account_number', '3100045678')
            ->assertJsonPath('data.invoice.mobile_money_number', '+256774123456');
    }

    public function test_updating_large_logo_drawn_signature_and_receipt_color_together_succeeds(): void
    {
        Storage::fake('public');
        [$owner, $tenant] = $this->createTenantOwner();

        // Seed a legacy/external logo_path to ensure Storage::exists/delete never crashes on non-local paths
        $tenant->update(['logo_path' => 'https://example.com/old-logo.png']);

        // Generate a real high-res PNG > 250KB (1200x900) to exercise GD resizing & zero-backtrack base64 parsing
        if (function_exists('imagecreatetruecolor')) {
            $img = imagecreatetruecolor(1200, 900);
            for ($y = 0; $y < 900; $y += 3) {
                $color = imagecolorallocate($img, ($y * 7) % 256, ($y * 13) % 256, ($y * 29) % 256);
                imageline($img, 0, $y, 1199, $y, $color);
                for ($x = 0; $x < 1200; $x += 17) {
                    imagesetpixel($img, $x, $y, imagecolorallocate($img, ($x + $y) % 256, ($x * 3) % 256, ($y * 5) % 256));
                }
            }
            ob_start();
            imagepng($img, null, 0); // Uncompressed large PNG (~500KB - 1.5MB)
            $largePngBytes = ob_get_clean();
            unset($img);
        } else {
            $largePngBytes = base64_decode(self::TINY_PNG_BASE64, true);
        }

        $logoDataUri = 'data:image/png;base64,' . base64_encode($largePngBytes);
        $sigDataUri = 'data:image/png;base64,' . self::TINY_PNG_BASE64;

        $res = $this->actingAs($owner, 'sanctum')->postJson('/api/settings/business?tenant_id=' . $tenant->id, [
            'name'          => 'Nakibinge Traders Ltd',
            'email'         => $tenant->email,
            'phone'         => '+256 708 909 900 / +256 772 123 456', // 35 chars (> old VARCHAR(20))
            'contacts'      => [
                ['type' => 'whatsapp', 'number' => '+256708909900'],
                ['type' => 'mobile', 'number' => '   '], // blank UI row should be stripped cleanly
            ],
            'receipt_color' => 'classicBlue',
            'logo'          => $logoDataUri,
            'signature'     => $sigDataUri,
        ]);

        $res->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'Nakibinge Traders Ltd')
            ->assertJsonPath('data.receipt_color', 'classicBlue')
            ->assertJsonPath('data.phone', '+256 708 909 900 / +256 772 123 456')
            ->assertJsonCount(1, 'data.contacts');

        $this->assertNotEmpty($res->headers->get('X-Correlation-ID'));

        $tenant->refresh();
        $this->assertSame('classicBlue', $tenant->receipt_color);
        $this->assertNotEmpty($tenant->logo_data);
        $this->assertNotEmpty($tenant->signature_data);

        // If GD was available and input was large, verify optimization shrunk the stored DB blob significantly
        if (function_exists('imagecreatetruecolor') && strlen($largePngBytes) > 250 * 1024) {
            $this->assertLessThan(strlen($logoDataUri), strlen($tenant->logo_data));
        }

        // Verify both logo and signature serve cleanly even without disk files
        Storage::disk('public')->delete([$tenant->logo_path, $tenant->signature_path]);
        $this->get("/api/media/tenants/{$tenant->id}/logo")->assertStatus(200);
        $this->get("/api/media/tenants/{$tenant->id}/signature")->assertStatus(200);
    }

    public function test_null_receipt_color_defaults_safely_without_500(): void
    {
        [$owner, $tenant] = $this->createTenantOwner();

        $res = $this->actingAs($owner, 'sanctum')->postJson('/api/settings/business?tenant_id=' . $tenant->id, [
            'name'          => $tenant->name,
            'receipt_color' => null,
        ]);

        $res->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.receipt_color', 'rose');
    }

    public function test_telemetry_captures_real_exception_details_on_500_when_debug_is_false(): void
    {
        config(['app.debug' => false]);

        \Illuminate\Support\Facades\Route::middleware(['api'])->get('/api/_test_telemetry_500', function () {
            throw new \RuntimeException('Simulated DB column missing for data:image/png;base64,AAAA1234567890');
        });

        $response = $this->getJson('/api/_test_telemetry_500');
        $response->assertStatus(500);

        $correlationId = $response->headers->get('X-Correlation-ID');
        $this->assertNotEmpty($correlationId);

        $log = \App\Models\ApiRequestLog::where('correlation_id', $correlationId)->first();
        $this->assertNotNull($log);
        $this->assertSame(500, $log->status_code);
        $this->assertSame('RuntimeException', $log->error_type);
        $this->assertStringContainsString('Simulated DB column missing', (string) $log->error_message);
        $this->assertStringContainsString('data:image/[REDACTED_BASE64]', (string) $log->error_message);
        $this->assertStringNotContainsString('AAAA1234567890', (string) $log->error_message);
    }
}
