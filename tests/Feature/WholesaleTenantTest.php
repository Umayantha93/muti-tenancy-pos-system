<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\Part;
use App\Models\StockReceipt;
use App\Models\StockReceiptItem;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\TenantPartner;
use App\Models\User;
use App\Support\BusinessTypes;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WholesaleTenantTest extends TestCase
{
    public function test_super_admin_onboards_a_wholesale_company_with_one_owner(): void
    {
        [$tenant] = $this->wholesale();

        $this->assertSame('wholesale-pro', $tenant->plan);
        $keys = $tenant->features()->pluck('features.key');
        $this->assertTrue($keys->contains('parts_inventory'));
        $this->assertTrue($keys->contains('purchase_orders'));
        $this->assertTrue($keys->contains('customers'));
        $this->assertTrue($keys->contains('sold_inventory_report'));
        $this->assertFalse($keys->contains('repair_bills'));
        $this->assertFalse($keys->contains('admit_vehicle'));
        $this->assertFalse($keys->contains('bill_whatsapp'));
        $this->assertFalse($keys->contains('advance_payment'));
        $this->assertFalse($keys->contains('bill_signatures'));
        $this->assertFalse($keys->contains('bank_details'));

        $partner = TenantPartner::withoutGlobalScopes()->where('tenant_id', $tenant->id)->first();
        $this->assertNotNull($partner);
        $this->assertTrue($partner->is_primary);
        $this->assertSame('100.00', $partner->profit_percent);
    }

    public function test_low_stock_is_under_fifty_for_wholesale_only(): void
    {
        [, $owner] = $this->wholesale();
        Sanctum::actingAs($owner);

        Part::create(['name' => 'Full carton', 'brand' => 'Generic', 'type' => 'Goods', 'price' => 100, 'cost_price' => 40, 'stock_qty' => 50]);
        Part::create(['name' => 'Short carton', 'brand' => 'Generic', 'type' => 'Goods', 'price' => 100, 'cost_price' => 40, 'stock_qty' => 49]);

        $this->getJson('/api/dashboard')->assertOk()->assertJsonPath('low_stock_parts', 1);

        $names = collect($this->getJson('/api/reports')->json('stock.low_stock'))->pluck('name');
        $this->assertTrue($names->contains('Short carton'));
        $this->assertFalse($names->contains('Full carton'));
    }

    public function test_credit_sale_uses_terms_and_blocks_past_the_limit_unless_an_owner_overrides(): void
    {
        [$tenant, $owner] = $this->wholesale();
        Sanctum::actingAs($owner);

        $customerId = $this->postJson('/api/customers', [
            'name' => 'Kandy Stores',
            'phone' => '0775550101',
            'credit_limit' => 1000,
            'payment_terms_days' => 14,
            'area' => 'Kandy',
        ])->assertCreated()->json('id');
        $this->assertSame(14, \App\Models\Customer::find($customerId)->payment_terms_days);

        $part = Part::create([
            'name' => 'Soap box',
            'brand' => 'Generic', 'type' => 'Goods',
            'price' => 1000,
            'cost_price' => 600,
            'stock_qty' => 10,
        ]);

        $sale = $this->postJson('/api/part-sales', [
            'customer_id' => $customerId,
            'on_credit' => true,
            'payment_amount' => 0,
            'items' => [['part_id' => $part->id, 'quantity' => 1]],
        ])->assertCreated();

        $this->assertSame('WHL-', substr($sale->json('bill.bill_number'), 0, 4));
        $this->assertSame('open', $sale->json('bill.status'));
        $this->assertSame(now()->addDays(14)->toDateString(), $sale->json('bill.owe_in_due_date'));
        $this->assertEquals(9, $part->fresh()->stock_qty);

        $this->postJson('/api/part-sales', [
            'customer_id' => $customerId,
            'on_credit' => true,
            'payment_amount' => 0,
            'items' => [['part_id' => $part->id, 'quantity' => 1]],
        ])->assertStatus(422)->assertJsonValidationErrors('credit_limit');
        $this->assertEquals(9, $part->fresh()->stock_qty);

        $staff = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'staff',
            'status' => 'active',
        ]);
        $staff->permissions()->sync(
            $tenant->features()->pluck('features.id')->mapWithKeys(fn ($id) => [$id => ['can_access' => true]])->all()
        );
        Sanctum::actingAs($staff);
        $this->postJson('/api/part-sales', [
            'customer_id' => $customerId,
            'on_credit' => true,
            'payment_amount' => 0,
            'override_credit_limit' => true,
            'items' => [['part_id' => $part->id, 'quantity' => 1]],
        ])->assertStatus(422);
        $this->assertEquals(9, $part->fresh()->stock_qty);

        Sanctum::actingAs($owner);
        $this->postJson('/api/part-sales', [
            'customer_id' => $customerId,
            'on_credit' => true,
            'payment_amount' => 0,
            'override_credit_limit' => true,
            'items' => [['part_id' => $part->id, 'quantity' => 1]],
        ])->assertCreated()->assertJsonPath('bill.status', 'open');
        $this->assertEquals(8, $part->fresh()->stock_qty);
    }

    public function test_owner_percentages_split_billed_profit_and_last_price_is_remembered(): void
    {
        [, $owner] = $this->wholesale();
        Sanctum::actingAs($owner);

        $customerId = $this->postJson('/api/customers', [
            'name' => 'Galle Shop',
            'phone' => '0775550102',
        ])->assertCreated()->json('id');

        $part = Part::create([
            'name' => 'Rice bag',
            'brand' => 'Generic', 'type' => 'Goods',
            'price' => 1000,
            'cost_price' => 600,
            'stock_qty' => 20,
        ]);
        $supplier = Supplier::create(['name' => 'Colombo Traders']);
        $receipt = StockReceipt::create([
            'supplier_id' => $supplier->id,
            'receipt_number' => 'GRN-WS-1',
            'received_at' => today(),
            'payment_status' => 'paid',
        ]);
        StockReceiptItem::create([
            'stock_receipt_id' => $receipt->id,
            'item_type' => 'part',
            'part_id' => $part->id,
            'quantity' => 20,
            'unit_cost' => 600,
        ]);

        $this->postJson('/api/part-sales', [
            'customer_id' => $customerId,
            'on_credit' => true,
            'payment_amount' => 0,
            'items' => [['part_id' => $part->id, 'quantity' => 1, 'unit_price' => 1000]],
        ])->assertCreated();

        Expense::create([
            'category' => 'rent',
            'description' => 'Shop rent',
            'amount' => 50,
            'expense_date' => today(),
            'created_by' => $owner->id,
        ]);
        Expense::create([
            'category' => 'inventory',
            'description' => 'Stock purchase: Rice bag × 20',
            'amount' => 1200,
            'expense_date' => today(),
            'created_by' => $owner->id,
        ]);

        $today = now()->toDateString();
        $profit = $this->getJson("/api/wholesale/profit?from={$today}&to={$today}")->assertOk();
        $profit->assertJsonPath('gross_profit', 400);
        $profit->assertJsonPath('expenses', 50);
        $profit->assertJsonPath('net_profit', 350);
        $profit->assertJsonPath('still_on_credit', 1000);
        $profit->assertJsonPath('partners.0.share', 350);

        $primaryId = TenantPartner::query()->where('is_primary', true)->value('id');
        $this->putJson('/api/wholesale/partners', [
            'partners' => [
                ['id' => $primaryId, 'name' => 'Shop Owner', 'profit_percent' => 60],
                ['name' => 'Partner', 'profit_percent' => 30],
            ],
        ])->assertStatus(422);

        $this->putJson('/api/wholesale/partners', [
            'partners' => [
                ['id' => $primaryId, 'name' => 'Shop Owner', 'profit_percent' => 60],
                ['name' => 'Partner', 'profit_percent' => 40, 'email' => 'partner-'.uniqid().'@wholesale.test', 'password' => 'password123'],
            ],
        ])->assertOk();

        $split = $this->getJson("/api/wholesale/profit?from={$today}&to={$today}")->assertOk();
        $this->assertEqualsCanonicalizing(
            [210.0, 140.0],
            collect($split->json('partners'))->pluck('share')->map(fn ($share) => (float) $share)->all(),
        );

        $this->assertSame('1000.00', $this->getJson("/api/customers/{$customerId}/last-prices")->json('data.0.unit_price'));

        Part::create(['name' => 'Low oil', 'brand' => 'Generic', 'type' => 'Goods', 'price' => 10, 'cost_price' => 4, 'stock_qty' => 49]);
        $reorder = collect($this->getJson('/api/wholesale/reorder')->json('data'));
        $rice = $reorder->firstWhere('name', 'Rice bag');
        $this->assertSame('Colombo Traders', $rice['supplier']);
        $oil = $reorder->firstWhere('name', 'Low oil');
        $this->assertEquals(1, (float) $oil['suggested_qty']);
        $this->assertNull($reorder->firstWhere('name', 'Full carton'));

        $this->get("/api/customers/{$customerId}/statement/pdf")->assertOk();
    }

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function wholesale(): array
    {
        $this->seed(\Database\Seeders\FeatureSeeder::class);
        $superAdmin = User::factory()->create(['tenant_id' => null, 'role' => 'super_admin', 'status' => 'active']);
        Sanctum::actingAs($superAdmin);

        $tenantId = $this->postJson('/api/super-admin/tenants', [
            'business_name' => 'Ceylon Wholesale '.uniqid(),
            'business_type' => BusinessTypes::WHOLESALE,
            'owner_name' => 'Shop Owner',
            'owner_phone' => '0771002003',
            'owner_email' => fake()->unique()->safeEmail(),
            'password' => 'password123',
            'payment_plan' => 'monthly',
            'plan_amount' => 15000,
        ])->assertCreated()
            ->assertJsonPath('business_type', 'wholesale')
            ->assertJsonPath('plan', 'wholesale-pro')
            ->json('id');

        $owner = User::query()->where('tenant_id', $tenantId)->where('role', 'business_owner')->firstOrFail();

        return [$owner->tenant, $owner];
    }
}
