<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Feature;
use App\Models\Tenant;
use App\Models\User;
use App\Support\BusinessTypes;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DeliveryTenantTest extends TestCase
{
    public function test_super_admin_onboards_a_delivery_yard_with_rate_bands(): void
    {
        $this->seed(\Database\Seeders\FeatureSeeder::class);
        $admin = User::factory()->create(['tenant_id' => null, 'role' => 'super_admin', 'status' => 'active']);
        Sanctum::actingAs($admin);

        $catalog = $this->getJson('/api/super-admin/feature-catalog?business_type=delivery')->assertOk();
        $keys = collect($catalog->json('features'))->pluck('key');
        $this->assertTrue($keys->contains('delivery_orders'));
        $this->assertFalse($keys->contains('admit_vehicle'));

        $tenant = $this->postJson('/api/super-admin/tenants', [
            'business_name' => 'Ceylon Haul',
            'business_type' => 'delivery',
            'owner_name' => 'Haul Owner',
            'owner_phone' => '0774102200',
            'owner_email' => 'owner@haul.test',
            'password' => 'password123',
            'payment_plan' => 'monthly',
            'plan_amount' => 15000,
        ])->assertCreated()
            ->assertJsonPath('business_type', 'delivery')
            ->assertJsonPath('plan', 'haul-pro');

        $enabled = collect($tenant->json('features'))->pluck('key');
        $this->assertTrue($enabled->contains('delivery_orders'));
        $this->assertTrue($enabled->contains('delivery_lorries'));
        $this->assertFalse($enabled->contains('admit_vehicle'));

        Sanctum::actingAs(User::where('email', 'owner@haul.test')->first());
        $this->getJson('/api/delivery/rates')->assertOk()
            ->assertJsonPath('data.2.key', 'outstation')
            ->assertJsonPath('data.2.rate_per_km', '420.00');
    }

    public function test_kandy_order_prices_two_lorries_and_blocks_a_second_booking(): void
    {
        [, $owner] = $this->tenantWithUser();
        Sanctum::actingAs($owner);

        $box = $this->postJson('/api/delivery/lorries', [
            'plate' => 'WP CA-4821',
            'body' => 'box',
            'trunk_ft' => '14.5',
            'capacity_ton' => 3.5,
            'km_per_litre' => 4.5,
        ])->assertCreated()->assertJsonPath('trunk_ft', '14.5')->json('id');
        $open = $this->postJson('/api/delivery/lorries', [
            'plate' => 'WP LB-2290',
            'body' => 'open',
            'trunk_ft' => '12.5',
            'capacity_ton' => 2,
        ])->assertCreated()->json('id');

        $driver = $this->employee('Sunil Perera', '900000001V');
        $helperA = $this->employee('Ravi Kumara', '900000002V');
        $helperB = $this->employee('Nadeesha Silva', '900000003V');
        $driverB = $this->employee('Ajith Bandara', '900000004V');
        $helperC = $this->employee('Fathima Nizar', '900000005V');

        $order = $this->postJson('/api/delivery/orders', $this->kandyPayload($box, $open, $driver, $helperA, $helperB, $driverB, $helperC))
            ->assertCreated()
            ->assertJsonPath('status', 'accepted')
            ->assertJsonPath('ask_ongoing', true)
            ->assertJsonPath('freight', 48720)
            ->assertJsonPath('customer_total', 54220)
            ->assertJsonPath('trip_cost', 36550)
            ->assertJsonPath('margin', 17670)
            ->assertJsonPath('balance_due', 54220);

        $this->assertNotNull($order->json('bill.id'));
        $this->assertCount(2, $order->json('assignments'));
        $this->assertCount(3, $order->json('assignments.0.crew'));

        $this->postJson('/api/delivery/orders', [
            'customer_name' => 'Other shop',
            'customer_phone' => '0772223344',
            'pickup_name' => 'Pettah',
            'drop_name' => 'Galle',
            'distance_km' => 120,
            'rate_per_km' => 420,
            'scheduled_on' => now()->toDateString(),
            'status' => 'draft',
            'assignments' => [[
                'lorry_id' => $box,
                'crew' => [['employee_id' => $driver, 'role' => 'driver', 'charge' => 1000]],
            ]],
        ])->assertStatus(422);

        $draft = $this->postJson('/api/delivery/orders', [
            'customer_name' => 'Ocean Catch',
            'customer_phone' => '0773334455',
            'pickup_name' => 'Orugodawatta',
            'drop_name' => 'Negombo',
            'distance_km' => 38,
            'rate_per_km' => 380,
            'band_key' => 'regional',
            'loading_charge' => 1500,
            'scheduled_on' => now()->addDay()->toDateString(),
            'status' => 'draft',
        ])->assertCreated()
            ->assertJsonPath('status', 'draft')
            ->assertJsonPath('customer_total', 15940)
            ->assertJsonPath('bill', null);

        $this->postJson('/api/delivery/orders/'.$order->json('id').'/payments', [
            'amount' => 20000,
            'method' => 'cash',
        ])->assertOk()
            ->assertJsonPath('amount_paid', 20000)
            ->assertJsonPath('balance_due', 34220);

        $this->postJson('/api/delivery/orders/'.$draft->json('id').'/status', [
            'status' => 'ongoing',
        ])->assertStatus(422);
    }

    public function test_city_minimum_and_return_kilometres(): void
    {
        [, $owner] = $this->tenantWithUser();
        Sanctum::actingAs($owner);

        $this->postJson('/api/delivery/orders', [
            'customer_name' => 'Short hop',
            'customer_phone' => '0775556677',
            'pickup_name' => 'Yard',
            'drop_name' => 'Pettah',
            'distance_km' => 3,
            'rate_per_km' => 550,
            'band_key' => 'city',
            'status' => 'draft',
        ])->assertCreated()->assertJsonPath('freight', 4500);

        $this->postJson('/api/delivery/orders', [
            'customer_name' => 'Return billed',
            'customer_phone' => '0775556688',
            'pickup_name' => 'Yard',
            'drop_name' => 'Nugegoda',
            'distance_km' => 10,
            'rate_per_km' => 550,
            'band_key' => 'city',
            'bill_return' => true,
            'status' => 'draft',
        ])->assertCreated()->assertJsonPath('freight', 11000);
    }

    public function test_kilometres_bill_company_paid_batta_and_driver_salary(): void
    {
        [, $owner] = $this->tenantWithUser();
        Sanctum::actingAs($owner);

        $lorry = $this->postJson('/api/delivery/lorries', [
            'plate' => 'WP KM-1001',
            'body' => 'box',
            'trunk_ft' => '20.5',
            'rate_per_km' => 80,
        ])->assertCreated()->json('id');

        $driver = $this->employee('Kamal Silva', '910000001V');

        $draft = $this->postJson('/api/delivery/orders', [
            'customer_name' => 'Jaffna Traders',
            'customer_phone' => '0772001004',
            'pickup_name' => 'Jaffna Market',
            'drop_name' => 'Pettah',
            'scheduled_on' => now()->toDateString(),
            'status' => 'draft',
        ])->assertCreated()->assertJsonPath('status', 'draft');

        $order = $this->putJson('/api/delivery/orders/'.$draft->json('id'), [
            'customer_name' => 'Jaffna Traders',
            'customer_phone' => '0772001004',
            'pickup_name' => 'Jaffna Market',
            'drop_name' => 'Pettah',
            'scheduled_on' => now()->toDateString(),
            'status' => 'draft',
            'assignments' => [[
                'lorry_id' => $lorry,
                'actual_km' => 100,
                'batta' => 1500,
                'company_pays_batta' => true,
                'advance' => 500,
                'fuel_amount' => 4000,
                'fuel_is_lump' => true,
                'company_pays_fuel' => false,
                'hours_worked' => 11,
                'ot_hourly_rate' => 200,
                'crew' => [['employee_id' => $driver, 'role' => 'driver', 'charge' => 0]],
            ]],
        ])->assertOk()
            ->assertJsonPath('status', 'accepted')
            ->assertJsonPath('freight', 8000)
            ->assertJsonPath('billed_extras', 1500)
            ->assertJsonPath('customer_total', 9500)
            ->assertJsonPath('trip_cost', 4000)
            ->assertJsonPath('assignments.0.ot_hours', 2)
            ->assertJsonPath('assignments.0.ot_pay', 400);

        $this->postJson('/api/delivery/orders/'.$order->json('id').'/status', [
            'status' => 'draft',
        ])->assertStatus(422);

        $this->postJson('/api/delivery/orders/'.$order->json('id').'/payments', [
            'amount' => 1,
            'method' => 'cash',
        ])->assertOk()
            ->assertJsonPath('status', 'completed');

        $this->putJson('/api/delivery/driver-pay', [
            'employee_id' => $driver,
            'year' => (int) now()->year,
            'month' => (int) now()->month,
            'rate_per_km' => 50,
        ])->assertOk();

        $this->getJson('/api/delivery/driver-pay?year='.now()->year.'&month='.now()->month)
            ->assertOk()
            ->assertJsonPath('data.0.employee_id', $driver)
            ->assertJsonPath('data.0.km', 100)
            ->assertJsonPath('data.0.batta', 1500)
            ->assertJsonPath('data.0.advance', 500)
            ->assertJsonPath('data.0.ot_hours', 2)
            ->assertJsonPath('data.0.ot_pay', 400)
            ->assertJsonPath('data.0.gross', 5000)
            ->assertJsonPath('data.0.net', 3400);

        $held = $this->postJson('/api/delivery/orders', [
            'customer_name' => 'Galle Mills',
            'customer_phone' => '0772001005',
            'pickup_name' => 'Galle',
            'drop_name' => 'Colombo',
            'scheduled_on' => now()->addDay()->toDateString(),
            'status' => 'draft',
            'assignments' => [[
                'lorry_id' => $lorry,
                'actual_km' => 0,
                'crew' => [['employee_id' => $driver, 'role' => 'driver', 'charge' => 0]],
            ]],
        ])->assertCreated()->assertJsonPath('status', 'accepted');

        $this->postJson('/api/delivery/orders/'.$held->json('id').'/payments', [
            'amount' => 100,
            'method' => 'cash',
        ])->assertStatus(422);
    }

    /**
     * @return array<string, mixed>
     */
    private function kandyPayload(int $box, int $open, int $driver, int $helperA, int $helperB, int $driverB, int $helperC): array
    {
        return [
            'customer_name' => 'Pettah Wholesale',
            'customer_phone' => '0771112233',
            'pickup_name' => 'Pettah wholesale',
            'drop_name' => 'Kandy market',
            'distance_km' => 116,
            'rate_per_km' => 420,
            'band_key' => 'outstation',
            'loading_charge' => 3000,
            'unloading_charge' => 2500,
            'scheduled_on' => now()->toDateString(),
            'status' => 'draft',
            'cargo' => [[
                'description' => 'Rice bags',
                'pieces' => 180,
                'weight_ton' => 3.6,
            ]],
            'assignments' => [
                [
                    'lorry_id' => $box,
                    'cargo_note' => '120 bags · 2.4 ton',
                    'fuel_litres' => 32,
                    'fuel_price' => 387,
                    'toll' => 800,
                    'crew' => [
                        ['employee_id' => $driver, 'role' => 'driver', 'charge' => 5000],
                        ['employee_id' => $helperA, 'role' => 'helper', 'charge' => 2500],
                        ['employee_id' => $helperB, 'role' => 'helper', 'charge' => 2500],
                    ],
                ],
                [
                    'lorry_id' => $open,
                    'cargo_note' => '60 bags · 1.2 ton',
                    'fuel_litres' => 18,
                    'fuel_price' => 387,
                    'toll' => 400,
                    'crew' => [
                        ['employee_id' => $driverB, 'role' => 'driver', 'charge' => 4000],
                        ['employee_id' => $helperC, 'role' => 'helper', 'charge' => 2000],
                    ],
                ],
            ],
        ];
    }

    private function employee(string $name, string $nic): int
    {
        return Employee::create([
            'name' => $name,
            'nic' => $nic,
            'position' => 'Driver',
            'active' => true,
        ])->id;
    }

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function tenantWithUser(): array
    {
        $this->seed(\Database\Seeders\FeatureSeeder::class);
        $tenant = Tenant::create([
            'business_name' => 'Ceylon Haul',
            'business_type' => BusinessTypes::DELIVERY,
            'owner_name' => 'Haul Owner',
            'owner_phone' => '0771234567',
            'owner_email' => fake()->unique()->safeEmail(),
            'status' => 'active',
            'plan' => 'haul-pro',
        ]);
        $features = Feature::whereIn('key', BusinessTypes::defaults(BusinessTypes::DELIVERY))->get();
        $tenant->features()->sync($features->mapWithKeys(fn (Feature $feature) => [$feature->id => ['is_enabled' => true]]));
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'business_owner', 'status' => 'active']);

        return [$tenant, $user];
    }
}
