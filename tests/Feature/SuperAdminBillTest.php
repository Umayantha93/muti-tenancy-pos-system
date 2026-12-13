<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Customer;
use App\Models\Feature;
use App\Models\Part;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Vehicle;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperAdminBillTest extends TestCase
{

    public function test_super_admin_can_reopen_edit_close_and_delete_tenant_bills(): void
    {
        [$tenant, $owner, $admin] = $this->garageTenantWithAdmin();
        Sanctum::actingAs($owner);

        $part = Part::create([
            'name' => 'Oil Filter', 'brand' => 'Toyota', 'type' => 'filter',
            'model' => 'Corolla', 'year' => 2018, 'price' => 1500, 'cost_price' => 800, 'stock_qty' => 10,
        ]);

        $billId = $this->postJson('/api/bills', [
            'customer_name' => 'Nimal Perera',
            'customer_phone' => '0771234567',
            'number_plate' => 'CAB-1234',
        ])->assertCreated()->json('id');

        $this->postJson("/api/bills/{$billId}/items", [
            'type' => 'part', 'part_id' => $part->id, 'quantity' => 1,
        ])->assertCreated();

        Bill::findOrFail($billId)->update(['status' => 'closed']);
        $this->assertSame(9, $part->fresh()->stock_qty);

        Sanctum::actingAs($owner);
        $this->postJson("/api/bills/{$billId}/items", [
            'type' => 'labor', 'description' => 'Fit filter', 'quantity' => 1, 'unit_price' => 1000,
        ])->assertStatus(422);

        Sanctum::actingAs($admin);
        $this->getJson("/api/super-admin/tenants/{$tenant->id}/bills")
            ->assertOk()
            ->assertJsonPath('data.0.id', $billId)
            ->assertJsonPath('data.0.status', 'closed');

        $this->postJson("/api/super-admin/tenants/{$tenant->id}/bills/{$billId}/reopen")
            ->assertOk()
            ->assertJsonPath('status', 'open');

        $this->postJson("/api/super-admin/tenants/{$tenant->id}/bills/{$billId}/items", [
            'type' => 'labor', 'description' => 'Fit filter', 'quantity' => 1, 'unit_price' => 1000,
        ])->assertCreated();

        $this->putJson("/api/super-admin/tenants/{$tenant->id}/bills/{$billId}", [
            'notes' => 'Reopened by platform admin',
        ])->assertOk()->assertJsonPath('notes', 'Reopened by platform admin');

        $this->postJson("/api/super-admin/tenants/{$tenant->id}/bills/{$billId}/close")
            ->assertOk()
            ->assertJsonPath('status', 'closed');

        $this->deleteJson("/api/super-admin/tenants/{$tenant->id}/bills/{$billId}")
            ->assertOk();

        $this->assertNull(Bill::find($billId));
        $this->assertSame(10, $part->fresh()->stock_qty);
    }

    public function test_super_admin_can_update_a_service_line_on_an_owe_in_bill(): void
    {
        [$tenant, $owner, $admin] = $this->garageTenantWithAdmin();
        Sanctum::actingAs($owner);

        $billId = $this->postJson('/api/bills', [
            'customer_name' => 'Nimal Perera',
            'customer_phone' => '0771234567',
            'number_plate' => 'CAB-1234',
        ])->assertCreated()->json('id');

        Sanctum::actingAs($admin);
        $created = $this->postJson("/api/super-admin/tenants/{$tenant->id}/bills/{$billId}/items", [
            'type' => 'service_addon',
            'description' => 'GREASE POINT',
            'quantity' => 27,
            'unit_price' => 200,
        ])->assertCreated();

        $itemId = collect($created->json('items'))->firstWhere('description', 'GREASE POINT')['id'];
        Bill::findOrFail($billId)->update(['status' => 'owe_in']);

        $this->putJson("/api/super-admin/tenants/{$tenant->id}/bills/{$billId}/items/{$itemId}", [
            'description' => 'GREASE POINT',
            'quantity' => 20,
            'unit_price' => 200,
        ])->assertOk()
            ->assertJsonPath('status', 'owe_in');

        $item = BillItem::findOrFail($itemId);
        $this->assertEquals(20, (float) $item->quantity);
        $this->assertEquals(4000, (float) $item->line_total);
        $this->assertEquals(4000, (float) Bill::findOrFail($billId)->subtotal);
    }

    public function test_super_admin_can_page_and_filter_tenant_bills_by_date(): void
    {
        [$tenant, $owner, $admin] = $this->garageTenantWithAdmin();
        Sanctum::actingAs($owner);

        $older = $this->postJson('/api/bills', [
            'customer_name' => 'Nimal Perera',
            'customer_phone' => '0771234567',
            'number_plate' => 'CAB-1234',
        ])->assertCreated()->json('id');

        $newer = $this->postJson('/api/bills', [
            'customer_name' => 'Kamal Silva',
            'customer_phone' => '0777654321',
            'number_plate' => 'WP-9999',
        ])->assertCreated()->json('id');

        Bill::findOrFail($older)->update(['admission_date' => '2026-01-10']);
        Bill::findOrFail($newer)->update(['admission_date' => '2026-03-20']);

        Sanctum::actingAs($admin);

        $this->getJson("/api/super-admin/tenants/{$tenant->id}/bills?date_from=2026-03-01&date_to=2026-03-31")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $newer)
            ->assertJsonPath('data.0.admission_date', '2026-03-20');

        $this->getJson("/api/super-admin/tenants/{$tenant->id}/bills?per_page=1&page=2")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('current_page', 2)
            ->assertJsonPath('last_page', 2)
            ->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.id', $older);
    }

    public function test_super_admin_can_edit_customer_details_on_a_closed_bill(): void
    {
        [$tenant, $owner, $admin] = $this->garageTenantWithAdmin();
        Sanctum::actingAs($owner);

        $bill = $this->postJson('/api/bills', [
            'customer_name' => 'Atthanagalla Rajamaha Wiharaya',
            'customer_phone' => '0771234567',
            'customer_address' => 'Atthanagalla',
            'number_plate' => '32 SRI 3113',
        ])->assertCreated()->json();
        Bill::findOrFail($bill['id'])->update(['status' => 'closed']);

        Sanctum::actingAs($admin);
        $this->putJson("/api/super-admin/tenants/{$tenant->id}/bills/{$bill['id']}", [
            'customer_name' => 'Atthanagalla Rajamaha Viharaya',
            'customer_phone' => '0777654321',
            'customer_address' => 'Attanagalla',
        ])->assertOk()
            ->assertJsonPath('status', 'closed')
            ->assertJsonPath('customer.id', $bill['customer']['id'])
            ->assertJsonPath('customer.name', 'Atthanagalla Rajamaha Viharaya')
            ->assertJsonPath('customer.phone', '0777654321')
            ->assertJsonPath('customer.address', 'Attanagalla');
    }

    public function test_super_admin_can_edit_the_invoice_panel_on_a_closed_bill(): void
    {
        [$tenant, $owner, $admin] = $this->garageTenantWithAdmin();
        Sanctum::actingAs($owner);

        $bill = $this->postJson('/api/bills', [
            'customer_name' => 'Atthanagalla Rajamaha Wiharaya',
            'customer_phone' => '0771234567',
            'number_plate' => '32 SRI 3113',
            'make' => 'Mercedenze',
            'model' => 'Benz',
        ])->assertCreated()->json();
        Bill::findOrFail($bill['id'])->update([
            'status' => 'closed',
            'mileage' => 265519,
            'next_service_mileage' => 270519,
            'admission_date' => '2026-11-05',
        ]);

        Sanctum::actingAs($admin);
        $this->putJson("/api/super-admin/tenants/{$tenant->id}/bills/{$bill['id']}", [
            'number_plate' => '',
            'make' => 'Mercedes',
        ])->assertStatus(422);

        $this->putJson("/api/super-admin/tenants/{$tenant->id}/bills/{$bill['id']}", [
            'customer_name' => 'Atthanagalla Rajamaha Viharaya',
            'customer_phone' => '0771234567',
            'number_plate' => '32 sri 3114',
            'make' => 'Mercedes',
            'model' => 'Benz',
            'mileage' => 265520,
            'next_service_mileage' => 270520,
            'admission_date' => '2026-11-06',
        ])->assertOk()
            ->assertJsonPath('status', 'closed')
            ->assertJsonPath('customer.name', 'Atthanagalla Rajamaha Viharaya')
            ->assertJsonPath('vehicle.number_plate', '32 SRI 3114')
            ->assertJsonPath('vehicle.make', 'Mercedes')
            ->assertJsonPath('vehicle.model', 'Benz')
            ->assertJsonPath('mileage', 265520)
            ->assertJsonPath('next_service_mileage', 270520)
            ->assertJsonPath('admission_date', '2026-11-06');

        $this->assertSame($bill['vehicle']['id'], Vehicle::query()->where('number_plate', '32 SRI 3114')->value('id'));
    }

    public function test_super_admin_customer_rename_on_a_shared_customer_stays_on_this_bill(): void
    {
        [$tenant, $owner, $admin] = $this->garageTenantWithAdmin();
        Sanctum::actingAs($owner);

        $first = $this->postJson('/api/bills', [
            'customer_name' => 'Alutek Group',
            'customer_phone' => '0771111111',
            'number_plate' => 'AL-1001',
        ])->assertCreated()->json();
        $second = $this->postJson('/api/bills', [
            'customer_name' => 'Alutek Group',
            'customer_phone' => '0771111111',
            'number_plate' => 'AL-1002',
        ])->assertCreated()->json();
        Bill::findOrFail($first['id'])->update(['status' => 'paid']);

        Sanctum::actingAs($admin);
        $moved = $this->putJson("/api/super-admin/tenants/{$tenant->id}/bills/{$first['id']}", [
            'customer_name' => 'AKU Industries',
            'customer_phone' => '0772222222',
            'customer_address' => 'Kandy',
        ])->assertOk()
            ->assertJsonPath('status', 'paid')
            ->assertJsonPath('customer.name', 'AKU Industries')
            ->assertJsonPath('customer.phone', '0772222222');

        $this->assertNotSame($first['customer']['id'], $moved->json('customer.id'));
        $this->assertSame('Alutek Group', Customer::query()->findOrFail($first['customer']['id'])->name);
        $this->assertSame($first['customer']['id'], Bill::query()->findOrFail($second['id'])->customer_id);
    }

    public function test_tenant_users_cannot_access_platform_invoice_tools(): void
    {
        [$tenant, $owner] = $this->garageTenantWithAdmin();
        Sanctum::actingAs($owner);

        $this->getJson("/api/super-admin/tenants/{$tenant->id}/bills")->assertForbidden();
    }

    /**
     * @return array{0: Tenant, 1: User, 2: User}
     */
    private function garageTenantWithAdmin(): array
    {
        $features = collect(['admit_vehicle', 'customers', 'billing', 'parts_inventory'])
            ->map(fn (string $key) => Feature::firstOrCreate(['key' => $key], ['name' => str($key)->headline(), 'group' => 'Other', 'sort_order' => 0]));
        $tenant = Tenant::create([
            'business_name' => fake()->company(),
            'business_type' => 'garage',
            'owner_name' => fake()->name(),
            'owner_phone' => '0771234567',
            'owner_email' => fake()->unique()->safeEmail(),
            'status' => 'active',
        ]);
        $tenant->features()->sync($features->mapWithKeys(fn (Feature $feature) => [$feature->id => ['is_enabled' => true]]));
        $owner = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'business_owner',
            'status' => 'active',
        ]);
        $admin = User::factory()->create([
            'tenant_id' => null,
            'role' => 'super_admin',
            'status' => 'active',
        ]);

        return [$tenant, $owner, $admin];
    }
}
