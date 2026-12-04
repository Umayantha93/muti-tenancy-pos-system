<?php

namespace Tests\Feature;

use App\Models\Feature;
use App\Models\Tenant;
use App\Models\User;
use App\Support\BusinessTypes;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ComebackRepairAndSoldInventoryTest extends TestCase
{
    public function test_comeback_and_sold_inventory_stay_off_until_super_admin_enables_them(): void
    {
        $this->assertContains('comeback_repair', BusinessTypes::optionalFeatures(BusinessTypes::GARAGE));
        $this->assertNotContains('comeback_repair', BusinessTypes::defaults(BusinessTypes::GARAGE));
        $this->assertContains('sold_inventory_report', BusinessTypes::optionalFeatures(BusinessTypes::GARAGE));
        $this->assertNotContains('sold_inventory_report', BusinessTypes::defaults(BusinessTypes::STORE));
        $this->assertNotContains('comeback_repair', BusinessTypes::featuresForType(BusinessTypes::STORE));
    }

    public function test_comeback_is_refused_until_the_feature_is_enabled(): void
    {
        $user = $this->garageUser();
        Sanctum::actingAs($user);
        $billId = $this->jobWithPart('CAB-1001', 'Oil filter', 1, 6000, 4500);

        $this->putJson("/api/bills/{$billId}/comeback", ['is_comeback' => true])->assertForbidden();
        $this->getJson('/api/reports/sold-inventory')->assertForbidden();
    }

    public function test_comeback_repair_is_free_and_its_parts_cost_is_an_expense(): void
    {
        $user = $this->garageUser(['comeback_repair', 'bill_profits']);
        Sanctum::actingAs($user);
        $billId = $this->jobWithPart('CAB-2002', 'Oil filter', 1, 6000, 4500);

        $this->putJson("/api/bills/{$billId}/comeback", ['is_comeback' => true])
            ->assertOk()
            ->assertJsonPath('is_comeback', true)
            ->assertJsonPath('balance_due', '0.00');

        $this->postJson("/api/bills/{$billId}/close")->assertOk();

        $profit = $this->getJson("/api/bill-profits/{$billId}")->assertOk()->json();
        $this->assertEquals(0, (float) $profit['revenue']);
        $this->assertEquals(4500, (float) $profit['cogs']);
        $this->assertEquals(-4500, (float) $profit['profit']);

        $sheet = $this->getJson('/api/balance-sheet?year='.now()->year.'&month='.now()->month)->assertOk()->json();
        $this->assertEquals(4500, (float) $sheet['expenses']);
        $this->assertEquals(-4500, (float) $sheet['net_profit']);
        $outside = collect($sheet['accounts'])->first(
            fn (array $row) => str_contains((string) ($row['description'] ?? ''), 'Outside part')
        );
        $this->assertNotNull($outside);
        $this->assertEquals(4500, (float) $outside['debit']);
        $note = collect($sheet['accounts'])->first(
            fn (array $row) => ($row['category'] ?? '') === 'Comeback repair'
        );
        $this->assertNotNull($note);
        $this->assertStringContainsString('not profit', (string) $note['description']);
    }

    public function test_sold_inventory_report_lists_sales_and_downloads(): void
    {
        $user = $this->garageUser(['sold_inventory_report', 'comeback_repair']);
        Sanctum::actingAs($user);
        $sale = $this->jobWithPart('CAB-3003', 'Filter Alpha', 2, 1000, 400);
        $this->postJson("/api/bills/{$sale}/items", [
            'type' => 'part',
            'description' => 'Pad Beta',
            'quantity' => 1,
            'unit_price' => 500,
            'purchase_unit_cost' => 200,
        ])->assertCreated();

        $comeback = $this->jobWithPart('CAB-3004', 'Filter Alpha', 5, 1000, 400);
        $this->putJson("/api/bills/{$comeback}/comeback", ['is_comeback' => true])->assertOk();

        $from = now()->startOfMonth()->toDateString();
        $to = now()->endOfMonth()->toDateString();
        $normal = $this->getJson("/api/reports/sold-inventory?from={$from}&to={$to}&type=normal")->assertOk()->json();
        $this->assertSame('normal', $normal['detail']);
        $filter = collect($normal['rows'])->firstWhere('name', 'Filter Alpha');
        $this->assertNotNull($filter);
        $this->assertArrayNotHasKey('date', $filter);
        $this->assertEquals(2, (float) $filter['sold_qty']);
        $this->assertEquals(2000, (float) $filter['income']);
        $this->assertSame('Filter Alpha', $normal['most_sold'][0]['name']);

        $full = $this->getJson("/api/reports/sold-inventory?from={$from}&to={$to}&type=full")->assertOk()->json();
        $fullFilter = collect($full['rows'])->firstWhere('name', 'Filter Alpha');
        $this->assertSame(now()->toDateString(), $fullFilter['date']);
        $this->assertEquals(2, (float) $fullFilter['sold_qty']);
        $this->assertEquals(3, (float) $full['sold_qty']);

        $this->get("/api/reports/sold-inventory/export?from={$from}&to={$to}&type=normal&format=pdf")
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $this->get("/api/reports/sold-inventory/export?from={$from}&to={$to}&type=full&format=xlsx")
            ->assertOk();
    }

    private function jobWithPart(string $plate, string $name, float $qty, float $price, float $cost): int
    {
        $billId = $this->postJson('/api/bills', [
            'customer_name' => 'Nimal Perera',
            'customer_phone' => '0771234567',
            'number_plate' => $plate,
        ])->assertCreated()->json('id');

        $this->postJson("/api/bills/{$billId}/items", [
            'type' => 'part',
            'description' => $name,
            'quantity' => $qty,
            'unit_price' => $price,
            'purchase_unit_cost' => $cost,
        ])->assertCreated();

        return (int) $billId;
    }

    /**
     * @param  list<string>  $extraFeatures
     */
    private function garageUser(array $extraFeatures = []): User
    {
        $keys = [
            'admit_vehicle', 'customers', 'billing', 'balance_sheet', 'parts_inventory', 'reports',
            ...$extraFeatures,
        ];
        $features = collect($keys)->unique()->map(
            fn (string $key) => Feature::firstOrCreate(['key' => $key], ['name' => str($key)->headline(), 'group' => 'Other', 'sort_order' => 0])
        );
        $tenant = Tenant::create([
            'business_name' => fake()->company(),
            'business_type' => 'garage',
            'owner_name' => fake()->name(),
            'owner_phone' => '0771234567',
            'owner_email' => fake()->unique()->safeEmail(),
            'status' => 'active',
        ]);
        $tenant->features()->sync($features->mapWithKeys(fn (Feature $feature) => [$feature->id => ['is_enabled' => true]]));

        return User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'business_owner', 'status' => 'active']);
    }
}
