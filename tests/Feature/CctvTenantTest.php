<?php

namespace Tests\Feature;

use App\Models\Feature;
use App\Models\LaborCategory;
use App\Models\LaborItem;
use App\Models\Tenant;
use App\Models\User;
use App\Support\BusinessTypes;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CctvTenantTest extends TestCase
{
    public function test_cctv_onboard_enables_site_jobs_and_seeds_labor(): void
    {
        $this->seed(\Database\Seeders\FeatureSeeder::class);
        $admin = User::factory()->create(['tenant_id' => null, 'role' => 'super_admin', 'status' => 'active']);
        Sanctum::actingAs($admin);

        $catalog = $this->getJson('/api/super-admin/feature-catalog?business_type=cctv')->assertOk();
        $this->assertContains('admit_site', $catalog->json('defaults'));
        $this->assertContains('parts_inventory', $catalog->json('defaults'));
        $this->assertContains('billing', $catalog->json('defaults'));
        $this->assertContains('job_photos', $catalog->json('optional'));
        $this->assertNotContains('admit_vehicle', $catalog->json('defaults'));
        $this->assertSame('cctv-pro', BusinessTypes::defaultPlan(BusinessTypes::CCTV));

        $tenant = $this->postJson('/api/super-admin/tenants', [
            'business_name' => 'Night Watch CCTV',
            'business_type' => BusinessTypes::CCTV,
            'owner_name' => 'Owner',
            'owner_phone' => '0771234567',
            'owner_email' => fake()->unique()->safeEmail(),
            'password' => 'password123',
            'payment_plan' => 'monthly',
            'plan_amount' => 15000,
        ])->assertCreated();

        $keys = collect($tenant->json('features'))->pluck('key');
        $this->assertTrue($keys->contains('admit_site'));
        $this->assertTrue($keys->contains('billing'));
        $this->assertFalse($keys->contains('admit_vehicle'));
        $this->assertTrue(
            LaborItem::query()->where('tenant_id', $tenant->json('id'))->where('name', 'Camera install')->exists()
        );
    }

    public function test_cctv_shop_admits_home_and_commercial_sites_and_sells_from_the_counter(): void
    {
        $owner = $this->owner(BusinessTypes::CCTV, [
            'admit_site', 'customers', 'billing', 'parts_inventory',
        ]);
        Sanctum::actingAs($owner);

        $home = $this->postJson('/api/bills', [
            'customer_name' => 'Kamal',
            'customer_phone' => '0771112233',
            'customer_address' => '12 Temple Road, Nugegoda',
            'number_plate' => 'KAMAL-HOME',
            'site_type' => 'home',
            'job_kind' => 'installation',
            'make' => 'Hikvision',
            'fault_description' => '4 camera install',
        ])->assertCreated();
        $this->assertSame('site', $home->json('vehicle.asset_kind'));
        $this->assertSame('home', $home->json('vehicle.site_type'));
        $this->assertSame('installation', $home->json('job_kind'));
        $this->assertSame('on_site', $home->json('service_place'));

        $shop = $this->postJson('/api/bills', [
            'customer_name' => 'City Mart',
            'customer_phone' => '0772223344',
            'customer_address' => '88 Main Street, Colombo',
            'number_plate' => 'CITY-MART',
            'site_type' => 'commercial',
            'job_kind' => 'repair',
        ])->assertCreated();
        $this->assertSame('commercial', $shop->json('vehicle.site_type'));
        $this->assertSame('repair', $shop->json('job_kind'));

        $this->postJson('/api/bills', [
            'customer_name' => 'Kamal',
            'customer_phone' => '0771112233',
            'customer_address' => '12 Temple Road, Nugegoda',
            'number_plate' => 'NO-TYPE',
            'job_kind' => 'installation',
        ])->assertStatus(422)->assertJsonPath('errors.site_type.0', 'Choose home or commercial.');

        $this->postJson('/api/bills', [
            'customer_name' => 'Kamal',
            'customer_phone' => '0771112233',
            'customer_address' => '12 Temple Road, Nugegoda',
            'number_plate' => 'SERVICE-1',
            'site_type' => 'home',
            'job_kind' => 'service',
        ])->assertForbidden();

        $this->postJson('/api/bills/instant', [
            'customer_name' => 'Walk-in',
        ])->assertCreated()->assertJsonPath('job_kind', 'parts_sale');
    }

    public function test_installation_and_repair_jobs_can_add_cctv_labor(): void
    {
        $owner = $this->owner(BusinessTypes::CCTV, [
            'admit_site', 'customers', 'billing',
        ]);
        LaborCategory::seedDefaultsFor((int) $owner->tenant_id, BusinessTypes::CCTV);
        $install = LaborItem::query()->where('tenant_id', $owner->tenant_id)->where('name', 'Camera install')->firstOrFail();
        $repair = LaborItem::query()->where('tenant_id', $owner->tenant_id)->where('name', 'Site visit')->firstOrFail();
        Sanctum::actingAs($owner);

        foreach ([
            ['installation', 'HOME-LABOR', $install->id, 'Camera install'],
            ['repair', 'SHOP-LABOR', $repair->id, 'Site visit'],
        ] as [$kind, $plate, $laborId, $name]) {
            $bill = $this->postJson('/api/bills', [
                'customer_name' => 'Kamal',
                'customer_phone' => '0771112233',
                'customer_address' => '12 Temple Road, Nugegoda',
                'number_plate' => $plate,
                'site_type' => $kind === 'installation' ? 'home' : 'commercial',
                'job_kind' => $kind,
            ])->assertCreated();

            $this->postJson('/api/bills/'.$bill->json('id').'/items', [
                'type' => 'labor',
                'labor_item_id' => $laborId,
                'quantity' => 1,
            ])->assertCreated()->assertJsonPath('item.description', $name);
        }
    }

    public function test_other_shops_cannot_admit_a_site(): void
    {
        $garage = $this->owner(BusinessTypes::GARAGE, ['admit_vehicle', 'admit_repair', 'customers', 'billing']);
        Sanctum::actingAs($garage);

        $this->postJson('/api/bills', [
            'number_plate' => 'HOME-1',
            'asset_kind' => 'site',
            'site_type' => 'home',
            'job_kind' => 'installation',
            'customer_name' => 'Nimal',
            'customer_phone' => '0771112233',
            'customer_address' => '1 Lake Road',
        ])->assertStatus(422)->assertJsonPath('errors.asset_kind.0', 'Site jobs are only for CCTV shops.');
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
