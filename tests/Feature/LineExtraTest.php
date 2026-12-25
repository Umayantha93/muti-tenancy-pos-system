<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\Feature;
use App\Models\Tenant;
use App\Models\User;
use App\Support\BusinessTypes;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LineExtraTest extends TestCase
{
    public function test_line_extra_is_optional_until_the_super_admin_enables_it(): void
    {
        $this->assertContains('line_extra', BusinessTypes::featuresForType(BusinessTypes::CCTV));
        $this->assertContains('line_extra', BusinessTypes::optionalFeatures(BusinessTypes::CCTV));
        $this->assertNotContains('line_extra', BusinessTypes::defaults(BusinessTypes::CCTV));
        $this->assertNotContains('line_extra', BusinessTypes::featuresForType(BusinessTypes::GARAGE));

        $owner = $this->cctvOwner(['admit_site', 'customers', 'billing']);
        Sanctum::actingAs($owner);
        $billId = $this->bill();
        $itemId = $this->labor($billId, 1000);

        $this->putJson("/api/bills/{$billId}/items/{$itemId}", ['line_extra' => 200])
            ->assertForbidden();
    }

    public function test_extra_adds_to_the_line_and_the_bill_total(): void
    {
        $owner = $this->cctvOwner(['admit_site', 'customers', 'billing', 'line_discounts', 'line_extra']);
        Sanctum::actingAs($owner);
        $billId = $this->bill();
        $itemId = $this->labor($billId, 1000);

        $this->putJson("/api/bills/{$billId}/items/{$itemId}", ['line_discount' => 100])
            ->assertOk()
            ->assertJsonPath('item.line_total', '900.00');

        $this->putJson("/api/bills/{$billId}/items/{$itemId}", ['line_extra' => 250])
            ->assertOk()
            ->assertJsonPath('item.unit_price', '1000.00')
            ->assertJsonPath('item.line_discount', '100.00')
            ->assertJsonPath('item.line_extra', '250.00')
            ->assertJsonPath('item.line_total', '1150.00')
            ->assertJsonPath('bill.subtotal', '1150.00')
            ->assertJsonPath('bill.balance_due', '1150.00');
    }

    public function test_printed_and_shared_bills_hide_extra_and_keep_the_total(): void
    {
        $owner = $this->cctvOwner(['admit_site', 'customers', 'billing', 'line_extra']);
        Sanctum::actingAs($owner);
        $billId = $this->bill();
        $itemId = $this->postJson("/api/bills/{$billId}/items", [
            'type' => 'part',
            'description' => 'Dome camera',
            'quantity' => 2,
            'unit_price' => 1000,
            'purchase_unit_cost' => 600,
        ])->assertCreated()->json('item.id');

        $this->putJson("/api/bills/{$billId}/items/{$itemId}", ['line_extra' => 200])
            ->assertOk()
            ->assertJsonPath('item.line_total', '2200.00');

        $token = Bill::withoutGlobalScopes()->findOrFail($billId)->ensureShareToken();
        $shared = $this->getJson('/api/bills/shared/'.$token)->assertOk();
        $shared->assertJsonMissingPath('items.0.line_extra');
        $this->assertSame('1100.00', $shared->json('items.0.unit_price'));
        $this->assertSame('2200.00', $shared->json('items.0.line_total'));
        $this->assertSame('2200.00', $shared->json('subtotal'));
        $this->assertArrayNotHasKey('line_extra', $shared->json('items.0'));
    }

    public function test_garage_shops_cannot_set_line_extra(): void
    {
        $owner = $this->garageOwner(['admit_vehicle', 'admit_repair', 'billing', 'line_extra']);
        Sanctum::actingAs($owner);
        $billId = $this->postJson('/api/bills', [
            'number_plate' => 'EXT-'.fake()->unique()->numerify('####'),
            'job_kind' => 'repair',
        ])->assertCreated()->json('id');
        $itemId = $this->postJson("/api/bills/{$billId}/items", [
            'type' => 'labor',
            'description' => 'Brake work',
            'quantity' => 1,
            'unit_price' => 1000,
        ])->assertCreated()->json('item.id');

        $this->putJson("/api/bills/{$billId}/items/{$itemId}", ['line_extra' => 200])
            ->assertForbidden();
    }

    private function bill(): int
    {
        return $this->postJson('/api/bills', [
            'customer_name' => 'Kamal',
            'customer_phone' => '0771112233',
            'customer_address' => '12 Temple Road, Nugegoda',
            'number_plate' => 'EXT-'.fake()->unique()->numerify('####'),
            'site_type' => 'home',
            'job_kind' => 'installation',
        ])->assertCreated()->json('id');
    }

    private function labor(int $billId, float $price): int
    {
        return $this->postJson("/api/bills/{$billId}/items", [
            'type' => 'labor',
            'description' => 'Camera install',
            'quantity' => 1,
            'unit_price' => $price,
        ])->assertCreated()->json('item.id');
    }

    /**
     * @param  list<string>  $keys
     */
    private function cctvOwner(array $keys): User
    {
        return $this->owner(BusinessTypes::CCTV, $keys);
    }

    /**
     * @param  list<string>  $keys
     */
    private function garageOwner(array $keys): User
    {
        return $this->owner(BusinessTypes::GARAGE, $keys);
    }

    /**
     * @param  list<string>  $keys
     */
    private function owner(string $type, array $keys): User
    {
        $features = collect($keys)->map(
            fn (string $key) => Feature::firstOrCreate(['key' => $key], ['name' => str($key)->headline(), 'group' => 'Other', 'sort_order' => 0])
        );
        $tenant = Tenant::create([
            'business_name' => fake()->company(),
            'business_type' => $type,
            'owner_name' => fake()->name(),
            'owner_phone' => '0771234567',
            'owner_email' => fake()->unique()->safeEmail(),
            'status' => 'active',
        ]);
        $tenant->features()->sync($features->mapWithKeys(fn (Feature $feature) => [$feature->id => ['is_enabled' => true]]));

        return User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'business_owner',
            'status' => 'active',
        ]);
    }
}
