<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\LaborCategory;
use App\Models\LaborItem;
use App\Models\Part;
use App\Models\ServiceAddon;
use App\Models\User;
use App\Support\BusinessTypes;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaintShopTenantTest extends TestCase
{

    public function test_super_admin_onboard_seeds_paint_catalogs_not_garage_defaults(): void
    {
        $this->seed(\Database\Seeders\FeatureSeeder::class);
        $superAdmin = User::factory()->create(['tenant_id' => null, 'role' => 'super_admin', 'status' => 'active']);
        Sanctum::actingAs($superAdmin);

        $this->getJson('/api/super-admin/feature-catalog?business_type=paint')
            ->assertOk()
            ->assertJsonFragment(['key' => 'admit_vehicle']);

        $paint = $this->postJson('/api/super-admin/tenants', $this->onboardPayload(
            businessName: 'Booth Colour Works',
            businessType: BusinessTypes::PAINT,
            ownerEmail: 'paint@shop.test',
        ))->assertCreated()
            ->assertJsonPath('business_type', 'paint')
            ->assertJsonPath('plan', 'paint-pro');

        $paintId = $paint->json('id');
        $featureKeys = collect($paint->json('features'))->pluck('key');
        $this->assertTrue($featureKeys->contains('admit_vehicle'));
        $this->assertTrue($featureKeys->contains('parts_inventory'));
        $this->assertTrue($featureKeys->contains('billing'));

        $laborNames = LaborCategory::withoutGlobalScopes()
            ->where('tenant_id', $paintId)
            ->orderBy('sort_order')
            ->pluck('name');
        $this->assertSame(['Prep', 'Paint', 'Finish'], $laborNames->all());
        $this->assertFalse($laborNames->contains('Brakes'));
        $this->assertFalse($laborNames->contains('Bumpers'));

        $addonNames = ServiceAddon::withoutGlobalScopes()->where('tenant_id', $paintId)->pluck('name');
        $this->assertTrue($addonNames->contains('Bumper respray'));
        $this->assertFalse($addonNames->contains('Oil and filter change'));
        $this->assertFalse($addonNames->contains('Full service'));

        $this->assertTrue(
            Part::withoutGlobalScopes()->where('tenant_id', $paintId)->where('name', '2K primer grey')->exists()
        );

        $garageId = $this->postJson('/api/super-admin/tenants', $this->onboardPayload(
            businessName: 'Colombo Auto Care',
            businessType: BusinessTypes::GARAGE,
            ownerEmail: 'garage@shop.test',
        ))->assertCreated()->json('id');

        $garageLabor = LaborCategory::withoutGlobalScopes()
            ->where('tenant_id', $garageId)
            ->orderBy('sort_order')
            ->value('name');
        $this->assertSame('Brakes', $garageLabor);
        $this->assertFalse(
            LaborCategory::withoutGlobalScopes()->where('tenant_id', $garageId)->where('name', 'Prep')->exists()
        );
        $this->assertSame(
            0,
            ServiceAddon::withoutGlobalScopes()->where('tenant_id', $garageId)->count(),
            'Garages type in their own service list.'
        );
        $this->assertFalse(
            Part::withoutGlobalScopes()->where('tenant_id', $garageId)->where('name', '2K primer grey')->exists()
        );
    }

    public function test_paint_owner_can_bill_labor_hours_and_millilitre_stock_and_shared_bill_hides_hours(): void
    {
        $this->seed(\Database\Seeders\FeatureSeeder::class);
        $superAdmin = User::factory()->create(['tenant_id' => null, 'role' => 'super_admin', 'status' => 'active']);
        Sanctum::actingAs($superAdmin);

        $tenantId = $this->postJson('/api/super-admin/tenants', $this->onboardPayload(
            businessName: 'Island Paint',
            businessType: BusinessTypes::PAINT,
            ownerEmail: 'island-paint@shop.test',
        ))->assertCreated()->json('id');

        $owner = User::query()->where('tenant_id', $tenantId)->where('role', 'business_owner')->firstOrFail();
        Sanctum::actingAs($owner);

        $this->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('business_type', 'paint')
            ->assertJsonPath('low_stock_parts', 0);

        $billId = $this->postJson('/api/bills', [
            'customer_name' => 'Nimal Perera',
            'customer_phone' => '0771234567',
            'number_plate' => 'CAA-4521',
            'job_kind' => 'repair',
        ])->assertCreated()->json('id');
        $billNumber = Bill::query()->findOrFail($billId)->bill_number;
        $this->assertSame('JOB-', substr($billNumber, 0, 4));
        $masking = LaborItem::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('name', 'Masking')
            ->firstOrFail();

        $labor = $this->postJson("/api/bills/{$billId}/items", [
            'type' => 'labor',
            'labor_item_id' => $masking->id,
            'quantity' => 3.5,
        ])->assertCreated()->json();

        $this->assertSame('Masking', $labor['item']['description']);
        $this->assertSame('3000.00', $labor['item']['unit_price']);
        $this->assertSame('3.50', $labor['item']['quantity']);
        $this->assertSame('10500.00', $labor['item']['line_total']);

        $primer = Part::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('name', '2K primer grey')
            ->firstOrFail();
        $this->assertEquals(3200, $primer->stock_qty);

        $this->postJson("/api/bills/{$billId}/items", [
            'type' => 'part',
            'part_id' => $primer->id,
            'quantity' => 180,
        ])->assertCreated();
        $this->assertEquals(3020, $primer->fresh()->stock_qty);

        $token = Bill::withoutGlobalScopes()->findOrFail($billId)->share_token;
        $shared = $this->getJson('/api/bills/shared/'.$token)->assertOk()->json();
        $line = collect($shared['items'])->firstWhere('type', 'labor');

        $this->assertTrue($line['hide_hours']);
        $this->assertNull($line['quantity']);
        $this->assertNull($line['unit_price']);
        $this->assertSame('10500.00', $line['line_total']);
        $this->assertSame('Masking', $line['description']);
        $this->assertArrayNotHasKey('hourly_rate', $line);
    }

    public function test_paint_panel_composer_groups_labor_and_stock_and_share_shows_panel_total_only(): void
    {
        $this->seed(\Database\Seeders\FeatureSeeder::class);
        $superAdmin = User::factory()->create(['tenant_id' => null, 'role' => 'super_admin', 'status' => 'active']);
        Sanctum::actingAs($superAdmin);

        $tenantId = $this->postJson('/api/super-admin/tenants', $this->onboardPayload(
            businessName: 'Kandy Colour',
            businessType: BusinessTypes::PAINT,
            ownerEmail: 'kandy-paint@shop.test',
        ))->assertCreated()->json('id');

        $owner = User::query()->where('tenant_id', $tenantId)->where('role', 'business_owner')->firstOrFail();
        Sanctum::actingAs($owner);

        $billId = $this->postJson('/api/bills', [
            'customer_name' => 'Nimal Perera',
            'customer_phone' => '0771234567',
            'number_plate' => 'CAA-4521',
            'job_kind' => 'repair',
        ])->assertCreated()->json('id');

        $masking = LaborItem::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('name', 'Masking')
            ->firstOrFail();
        $primer = Part::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('name', '2K primer grey')
            ->firstOrFail();
        $this->assertEquals(3200, $primer->stock_qty);

        $created = $this->postJson("/api/bills/{$billId}/items/panel", [
            'panel_name' => 'Front bumper',
            'labor' => [
                ['labor_item_id' => $masking->id, 'quantity' => 3.5],
            ],
            'materials' => [
                ['part_id' => $primer->id, 'quantity' => 180],
            ],
        ])->assertCreated()->json();

        $this->assertCount(2, $created['items']);
        $this->assertSame('Front bumper', $created['items'][0]['panel_name']);
        $this->assertSame($created['items'][0]['panel_group_id'], $created['items'][1]['panel_group_id']);
        $this->assertSame('10500.00', collect($created['items'])->firstWhere('type', 'labor')['line_total']);
        $this->assertTrue((bool) collect($created['items'])->firstWhere('type', 'part')['shop_use']);
        $this->assertSame('3960.00', collect($created['items'])->firstWhere('type', 'part')['line_total']);
        $this->assertEquals(3020, $primer->fresh()->stock_qty);
        $this->assertSame('10500.00', Bill::query()->findOrFail($billId)->subtotal);

        $token = Bill::withoutGlobalScopes()->findOrFail($billId)->share_token;
        $shared = $this->getJson('/api/bills/shared/'.$token)->assertOk()->json();
        $this->assertCount(1, $shared['items']);
        $line = $shared['items'][0];
        $this->assertSame('Front bumper', $line['description']);
        $this->assertTrue($line['hide_hours']);
        $this->assertNull($line['quantity']);
        $this->assertNull($line['unit_price']);
        $this->assertSame('10500.00', $line['line_total']);
        $this->assertNull(collect($shared['items'])->firstWhere('description', 'Masking'));
        $descriptions = collect($shared['items'])->pluck('description')->implode(' ');
        $this->assertStringNotContainsString('primer', strtolower($descriptions));

        $itemId = $created['items'][0]['id'];
        $this->deleteJson("/api/bills/{$billId}/items/{$itemId}")->assertOk();
        $this->assertEquals(3200, $primer->fresh()->stock_qty);
        $this->assertSame(0, Bill::query()->findOrFail($billId)->items()->count());
    }

    public function test_paint_shop_use_materials_stay_on_the_job_card_and_off_the_customer_bill(): void
    {
        $this->seed(\Database\Seeders\FeatureSeeder::class);
        $superAdmin = User::factory()->create(['tenant_id' => null, 'role' => 'super_admin', 'status' => 'active']);
        Sanctum::actingAs($superAdmin);

        $tenantId = $this->postJson('/api/super-admin/tenants', $this->onboardPayload(
            businessName: 'Shop Use Colour',
            businessType: BusinessTypes::PAINT,
            ownerEmail: 'shop-use-paint@shop.test',
        ))->assertCreated()->json('id');

        $owner = User::query()->where('tenant_id', $tenantId)->where('role', 'business_owner')->firstOrFail();
        Sanctum::actingAs($owner);

        $billId = $this->postJson('/api/bills', [
            'customer_name' => 'Nimal Perera',
            'customer_phone' => '0771234567',
            'number_plate' => 'CAA-4521',
            'job_kind' => 'repair',
        ])->assertCreated()->json('id');

        $masking = LaborItem::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('name', 'Masking')
            ->firstOrFail();
        $primer = Part::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('name', '2K primer grey')
            ->firstOrFail();

        $this->postJson("/api/bills/{$billId}/items", [
            'type' => 'labor',
            'labor_item_id' => $masking->id,
            'quantity' => 1,
        ])->assertCreated();

        $shopUse = $this->postJson("/api/bills/{$billId}/items", [
            'type' => 'part',
            'part_id' => $primer->id,
            'quantity' => 180,
            'shop_use' => true,
        ])->assertCreated()->json();

        $this->assertTrue((bool) $shopUse['item']['shop_use']);
        $this->assertEquals(3020, $primer->fresh()->stock_qty);
        $this->assertSame('3000.00', Bill::query()->findOrFail($billId)->subtotal);

        $ownerBill = $this->getJson("/api/bills/{$billId}")->assertOk()->json();
        $this->assertNotNull(collect($ownerBill['items'])->firstWhere('description', '2K primer grey'));

        $token = Bill::withoutGlobalScopes()->findOrFail($billId)->share_token;
        $shared = $this->getJson('/api/bills/shared/'.$token)->assertOk()->json();
        $this->assertNull(collect($shared['items'])->firstWhere('description', '2K primer grey'));
        $this->assertSame('3000.00', $shared['subtotal']);

        $profit = $this->getJson("/api/bill-profits/{$billId}")->assertOk()->json();
        $this->assertEquals(3000, $profit['revenue']);
        $this->assertEquals(2160, $profit['cogs']);
        $this->assertEquals(2160, $profit['work_cogs']);

        $door = Part::query()->create([
            'name' => 'Inner door panel',
            'brand' => 'Toyota',
            'type' => 'Body',
            'price' => 8500,
            'cost_price' => 6200,
            'stock_qty' => 2,
            'stock_unit' => 'qty',
        ]);
        $billed = $this->postJson("/api/bills/{$billId}/items", [
            'type' => 'part',
            'part_id' => $door->id,
            'quantity' => 1,
            'shop_use' => false,
        ])->assertCreated()->json();
        $this->assertFalse((bool) $billed['item']['shop_use']);
        $this->assertSame('11500.00', Bill::query()->findOrFail($billId)->fresh()->subtotal);

        $shared = $this->getJson('/api/bills/shared/'.$token)->assertOk()->json();
        $this->assertNotNull(collect($shared['items'])->firstWhere('description', 'Inner door panel'));
        $this->assertSame('11500.00', $shared['subtotal']);
    }

    public function test_garage_cannot_mark_inventory_as_shop_use(): void
    {
        $this->seed(\Database\Seeders\FeatureSeeder::class);
        $superAdmin = User::factory()->create(['tenant_id' => null, 'role' => 'super_admin', 'status' => 'active']);
        Sanctum::actingAs($superAdmin);

        $tenantId = $this->postJson('/api/super-admin/tenants', $this->onboardPayload(
            businessName: 'Colombo Auto Care',
            businessType: BusinessTypes::GARAGE,
            ownerEmail: 'garage-shop-use@shop.test',
        ))->assertCreated()->json('id');

        $owner = User::query()->where('tenant_id', $tenantId)->where('role', 'business_owner')->firstOrFail();
        Sanctum::actingAs($owner);

        $billId = $this->postJson('/api/bills', [
            'customer_name' => 'Nimal Perera',
            'number_plate' => 'CAB-1234',
            'job_kind' => 'repair',
        ])->assertCreated()->json('id');

        $part = Part::query()->create([
            'name' => 'Brake Pads',
            'brand' => 'Nissin',
            'type' => 'brake',
            'price' => 7800,
            'cost_price' => 6200,
            'stock_qty' => 4,
        ]);

        $this->postJson("/api/bills/{$billId}/items", [
            'type' => 'part',
            'part_id' => $part->id,
            'quantity' => 1,
            'shop_use' => true,
        ])->assertStatus(422);
    }

    public function test_garage_cannot_post_panel_groups(): void
    {
        $this->seed(\Database\Seeders\FeatureSeeder::class);
        $superAdmin = User::factory()->create(['tenant_id' => null, 'role' => 'super_admin', 'status' => 'active']);
        Sanctum::actingAs($superAdmin);

        $tenantId = $this->postJson('/api/super-admin/tenants', $this->onboardPayload(
            businessName: 'Colombo Auto Care',
            businessType: BusinessTypes::GARAGE,
            ownerEmail: 'garage-panel@shop.test',
        ))->assertCreated()->json('id');

        $owner = User::query()->where('tenant_id', $tenantId)->where('role', 'business_owner')->firstOrFail();
        Sanctum::actingAs($owner);

        $billId = $this->postJson('/api/bills', [
            'customer_name' => 'Nimal Perera',
            'number_plate' => 'CAB-1234',
            'job_kind' => 'repair',
        ])->assertCreated()->json('id');

        $this->postJson("/api/bills/{$billId}/items/panel", [
            'panel_name' => 'Front bumper',
            'labor' => [],
            'materials' => [],
        ])->assertStatus(422);
    }

    /**
     * @return array<string, mixed>
     */
    private function onboardPayload(string $businessName, string $businessType, string $ownerEmail): array
    {
        return [
            'business_name' => $businessName,
            'business_type' => $businessType,
            'owner_name' => 'Shop Owner',
            'owner_phone' => '0771002003',
            'owner_email' => str_replace('@', '+'.uniqid().'@', $ownerEmail),
            'password' => 'password123',
            'payment_plan' => 'monthly',
            'plan_amount' => 15000,
        ];
    }
}
