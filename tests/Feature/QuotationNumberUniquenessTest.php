<?php

namespace Tests\Feature;

use App\Models\Quotation;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class QuotationNumberUniquenessTest extends TestCase
{
    use RefreshDatabase;

    private function createTenantOwner(string $label): array
    {
        $tenant = Tenant::create([
            'name'                    => "Biz {$label}",
            'email'                   => "biz_{$label}_" . uniqid() . '@example.com',
            'subscription_plan'       => 'business',
            'subscription_status'     => 'active',
            'subscription_expires_at' => now()->addDays(30),
        ]);

        $ownerRole = Role::firstOrCreate(
            ['name' => 'owner', 'tenant_id' => null],
            ['description' => 'Owner', 'is_default' => true]
        );

        $owner = User::create([
            'tenant_id' => $tenant->id,
            'name'      => "Owner {$label}",
            'email'     => "owner_{$label}_" . uniqid() . '@example.com',
            'username'  => "owner_{$label}_" . uniqid(),
            'password'  => Hash::make('Password1!'),
            'is_active' => true,
        ]);

        $owner->roles()->attach($ownerRole->id);

        return [$owner, $tenant];
    }

    private function quotationPayload(string $customer = 'Collins'): array
    {
        return [
            'quotation_date'   => '2026-12-04',
            'valid_until'      => '2027-01-03',
            'customer_name'    => $customer,
            'customer_phone'   => '0708909900',
            'customer_email'   => 'collins@example.com',
            'customer_address' => 'Kawuku-Entebbe',
            'discount_amount'  => 455000,
            'tax_amount'       => 0,
            'status'           => 'pending',
            'items'            => [
                ['description' => 'Iphone 15 pro', 'quantity' => 1, 'price' => 2300000, 'subtotal' => 2300000],
            ],
        ];
    }

    public function test_two_tenants_can_independently_create_quotations_and_convert_to_invoices_without_duplicate_key_error(): void
    {
        [$ownerA, $tenantA] = $this->createTenantOwner('A');
        [$ownerB, $tenantB] = $this->createTenantOwner('B');

        $year = date('y');
        $nextYear = (int) $year + 1;
        $qtPrefix = "QT/{$year}-{$nextYear}/";
        $invPrefix = "INV/{$year}-{$nextYear}/";

        // Tenant A creates quotation #1 and #2
        app()->instance('current_tenant', $tenantA);
        $resA1 = $this->actingAs($ownerA, 'sanctum')->postJson('/api/quotations', $this->quotationPayload('Client A1'));
        $resA1->assertStatus(201);
        $this->assertEquals($qtPrefix . '0001', $resA1->json('data.quotation_number'));

        $resA2 = $this->actingAs($ownerA, 'sanctum')->postJson('/api/quotations', $this->quotationPayload('Client A2'));
        $resA2->assertStatus(201);
        $this->assertEquals($qtPrefix . '0002', $resA2->json('data.quotation_number'));

        // Tenant B creates quotation #1 (must NOT collide with Tenant A's QT/YY-YY/0001)
        app()->instance('current_tenant', $tenantB);
        $resB1 = $this->actingAs($ownerB, 'sanctum')->postJson('/api/quotations', $this->quotationPayload('Client B1'));
        $resB1->assertStatus(201);
        $this->assertEquals($qtPrefix . '0001', $resB1->json('data.quotation_number'));

        // Both tenants convert their quotation #1 into invoices independently without collision
        app()->instance('current_tenant', $tenantA);
        $convA = $this->actingAs($ownerA, 'sanctum')->postJson('/api/quotations/' . $resA1->json('data.id') . '/convert');
        $convA->assertStatus(200);
        $this->assertEquals($invPrefix . '0001', $convA->json('data.invoice.invoice_number'));

        app()->instance('current_tenant', $tenantB);
        $convB = $this->actingAs($ownerB, 'sanctum')->postJson('/api/quotations/' . $resB1->json('data.id') . '/convert');
        $convB->assertStatus(200);
        $this->assertEquals($invPrefix . '0001', $convB->json('data.invoice.invoice_number'));
    }

    public function test_quotation_number_uses_true_max_sequence_even_when_numbers_are_out_of_id_order(): void
    {
        [$owner, $tenant] = $this->createTenantOwner('Seq');
        app()->instance('current_tenant', $tenant);

        $year = date('y');
        $nextYear = (int) $year + 1;
        $qtPrefix = "QT/{$year}-{$nextYear}/";

        // Older row has higher sequence number 0005, newer row has lower sequence number 0001
        Quotation::create([
            'tenant_id'        => $tenant->id,
            'user_id'          => $owner->id,
            'quotation_number' => $qtPrefix . '0005',
            'quotation_date'   => '2026-12-01',
            'customer_name'    => 'Older High Seq',
            'subtotal'         => 10000,
            'total_amount'     => 10000,
            'items'            => [['description' => 'Item', 'quantity' => 1, 'price' => 10000, 'subtotal' => 10000]],
        ]);
        Quotation::create([
            'tenant_id'        => $tenant->id,
            'user_id'          => $owner->id,
            'quotation_number' => $qtPrefix . '0001',
            'quotation_date'   => '2026-12-02',
            'customer_name'    => 'Newer Low Seq',
            'subtotal'         => 10000,
            'total_amount'     => 10000,
            'items'            => [['description' => 'Item', 'quantity' => 1, 'price' => 10000, 'subtotal' => 10000]],
        ]);

        // Next generated quotation must be 0006, not 0002
        $res = $this->actingAs($owner, 'sanctum')->postJson('/api/quotations', $this->quotationPayload('Next Seq'));
        $res->assertStatus(201);
        $this->assertEquals($qtPrefix . '0006', $res->json('data.quotation_number'));
    }
}
