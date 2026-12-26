<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductImage;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProductImageMediaTest extends TestCase
{
    use RefreshDatabase;

    private const TINY_PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    private function createOwner(): array
    {
        $tenant = Tenant::create([
            'name'                    => 'Media Test Store',
            'email'                   => 'media_' . uniqid() . '@example.com',
            'phone'                   => '+256700111222',
            'address'                 => 'Kampala',
            'subscription_plan'       => 'business_max',
            'subscription_status'     => 'active',
            'subscription_expires_at' => now()->addDays(30),
        ]);

        $ownerRole = Role::firstOrCreate(
            ['name' => 'owner', 'tenant_id' => null],
            ['description' => 'Owner', 'is_default' => true]
        );

        $owner = User::create([
            'tenant_id' => $tenant->id,
            'name'      => 'Store Owner',
            'email'     => 'owner_' . uniqid() . '@example.com',
            'username'  => 'owner_' . uniqid(),
            'password'  => Hash::make('Password1!'),
            'is_active' => true,
        ]);

        $owner->roles()->attach($ownerRole->id);
        app()->instance('current_tenant', $tenant);

        return [$owner, $tenant];
    }

    private function makePngUpload(string $filename = 'phone.png'): UploadedFile
    {
        $bytes = base64_decode(self::TINY_PNG_BASE64, true);
        return UploadedFile::fake()->createWithContent($filename, $bytes);
    }

    public function test_created_product_image_persists_in_db_and_serves_without_disk_files(): void
    {
        Storage::fake('public');
        [$owner] = $this->createOwner();

        $res = $this->actingAs($owner, 'sanctum')->post('/api/products', [
            'name'  => 'iPhone 15 Pro',
            'unit'  => 'Pieces (pcs)',
            'stock' => 5,
            'price' => 3500000,
            'image' => $this->makePngUpload('iphone.png'),
        ], ['Accept' => 'application/json']);

        $res->assertStatus(201)->assertJsonPath('success', true);

        $productId = $res->json('data.id');
        $imageUrl = $res->json('data.image_url');
        $imagePath = $res->json('data.image_path');

        $this->assertNotEmpty($imagePath);
        $this->assertStringContainsString("/api/media/products/{$productId}", $imageUrl);
        $this->assertDatabaseHas('product_images', ['product_id' => $productId]);

        // Simulate Railway ephemeral filesystem wipe
        Storage::disk('public')->delete($imagePath);
        $this->assertFalse(Storage::disk('public')->exists($imagePath));

        // Clear current_tenant to simulate unauthenticated browser <img> fetch
        app()->forgetInstance('current_tenant');

        $mediaRes = $this->get("/api/media/products/{$productId}");
        $mediaRes->assertStatus(200);
        $this->assertSame('image/png', $mediaRes->headers->get('Content-Type'));
        $this->assertSame(base64_decode(self::TINY_PNG_BASE64, true), $mediaRes->getContent());
    }

    public function test_bulk_store_persists_product_images_durably(): void
    {
        Storage::fake('public');
        [$owner] = $this->createOwner();

        $res = $this->actingAs($owner, 'sanctum')->post('/api/products/bulk', [
            'products' => [
                ['name' => 'Galaxy S25', 'unit' => 'Pieces (pcs)', 'stock' => 8, 'price' => 2800000],
                ['name' => 'USB-C Cable', 'unit' => 'Pieces (pcs)', 'stock' => 25, 'price' => 25000],
            ],
            'images' => [
                0 => $this->makePngUpload('galaxy.png'),
            ],
        ], ['Accept' => 'application/json']);

        $res->assertStatus(201)->assertJsonPath('success', true);

        $firstId = $res->json('data.0.id');
        $firstPath = $res->json('data.0.image_path');
        $this->assertStringContainsString("/api/media/products/{$firstId}", (string) $res->json('data.0.image_url'));
        $this->assertNull($res->json('data.1.image_url'));

        Storage::disk('public')->delete($firstPath);
        app()->forgetInstance('current_tenant');

        $this->get("/api/media/products/{$firstId}")->assertStatus(200);
    }

    public function test_updating_and_removing_product_image_syncs_db_blob(): void
    {
        Storage::fake('public');
        [$owner] = $this->createOwner();

        $createRes = $this->actingAs($owner, 'sanctum')->post('/api/products', [
            'name'  => 'Bluetooth Speaker',
            'unit'  => 'Pieces (pcs)',
            'stock' => 10,
            'price' => 120000,
            'image' => $this->makePngUpload('speaker1.png'),
        ], ['Accept' => 'application/json']);
        $createRes->assertStatus(201);
        $productId = $createRes->json('data.id');

        // Remove image via update
        $removeRes = $this->actingAs($owner, 'sanctum')->post("/api/products/{$productId}", [
            '_method'      => 'PUT',
            'name'         => 'Bluetooth Speaker',
            'stock'        => 10,
            'price'        => 120000,
            'remove_image' => 1,
        ], ['Accept' => 'application/json']);

        $removeRes->assertStatus(200);
        $this->assertNull($removeRes->json('data.image_path'));
        $this->assertNull($removeRes->json('data.image_url'));
        $this->assertDatabaseMissing('product_images', ['product_id' => $productId]);

        app()->forgetInstance('current_tenant');
        $this->get("/api/media/products/{$productId}")->assertStatus(404);

        // Clean up verify cascade on delete
        $product = Product::withoutGlobalScopes()->findOrFail($productId);
        ProductImage::create([
            'product_id' => $product->id,
            'mime_type'  => 'image/png',
            'image_data' => 'data:image/png;base64,' . self::TINY_PNG_BASE64,
        ]);
        $product->delete();
        $this->assertDatabaseMissing('product_images', ['product_id' => $productId]);
    }
}
