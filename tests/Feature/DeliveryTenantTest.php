<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Feature;
use App\Models\Tenant;
use App\Models\User;
use App\Support\BusinessTypes;
use Carbon\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DeliveryTenantTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_super_admin_onboards_a_delivery_yard_with_rate_bands(): void
    {
        $this->seed(\Database\Seeders\FeatureSeeder::class);
        $admin = User::factory()->create(['tenant_id' => null, 'role' => 'super_admin', 'status' => 'active']);
        Sanctum::actingAs($admin);

        $catalog = $this->getJson('/api/super-admin/feature-catalog?business_type=delivery')->assertOk();
        $keys = collect($catalog->json('features'))->pluck('key');
        $this->assertTrue($keys->contains('delivery_orders'));
        $this->assertFalse($keys->contains('admit_vehicle'));

        $email = fake()->unique()->safeEmail();
        $tenant = $this->postJson('/api/super-admin/tenants', [
            'business_name' => 'Ceylon Haul',
            'business_type' => 'delivery',
            'owner_name' => 'Haul Owner',
            'owner_phone' => '0774102200',
            'owner_email' => $email,
            'password' => 'password123',
            'payment_plan' => 'monthly',
            'plan_amount' => 15000,
        ])->assertCreated()
            ->assertJsonPath('business_type', 'delivery')
            ->assertJsonPath('plan', 'haul-pro');

        $enabled = collect($tenant->json('features'))->pluck('key');
        $this->assertTrue($enabled->contains('delivery_orders'));
        $this->assertTrue($enabled->contains('delivery_lorries'));
        $this->assertTrue($enabled->contains('employees_management'));
        $this->assertFalse($enabled->contains('admit_vehicle'));
        $this->assertFalse($enabled->contains('attendance'));
        $this->assertFalse($enabled->contains('payroll'));

        Sanctum::actingAs(User::where('email', $email)->first());
        $this->getJson('/api/delivery/rates')->assertOk()
            ->assertJsonPath('data.2.key', 'outstation')
            ->assertJsonPath('data.2.rate_per_km', '420.00');
    }

    public function test_kandy_order_prices_two_lorries_and_blocks_a_second_booking(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-29 07:30:00', 'Asia/Colombo'));
        [, $owner] = $this->tenantWithUser();
        Sanctum::actingAs($owner);

        $box = $this->postJson('/api/delivery/lorries', [
            'plate' => 'WP CA-'.fake()->unique()->numerify('####'),
            'body' => 'box',
            'trunk_ft' => '14.5',
            'capacity_ton' => 3.5,
            'km_per_litre' => 4.5,
        ])->assertCreated()->assertJsonPath('trunk_ft', '14.5')->json('id');
        $open = $this->postJson('/api/delivery/lorries', [
            'plate' => 'WP LB-'.fake()->unique()->numerify('####'),
            'body' => 'open',
            'trunk_ft' => '12.5',
            'capacity_ton' => 2,
        ])->assertCreated()->json('id');

        $driver = $this->employee('Sunil Perera', fake()->unique()->numerify('9########V'));
        $helperA = $this->employee('Ravi Kumara', fake()->unique()->numerify('9########V'));
        $helperB = $this->employee('Nadeesha Silva', fake()->unique()->numerify('9########V'));
        $driverB = $this->employee('Ajith Bandara', fake()->unique()->numerify('9########V'));
        $helperC = $this->employee('Fathima Nizar', fake()->unique()->numerify('9########V'));

        $pending = $this->postJson('/api/delivery/orders', [
            'customer_name' => 'Pettah Wholesale',
            'customer_phone' => '077'.fake()->unique()->numerify('#######'),
            'pickup_name' => 'Pettah wholesale',
            'drop_name' => 'Kandy market',
            'distance_km' => 116,
            'rate_per_km' => 420,
            'band_key' => 'outstation',
            'loading_charge' => 3000,
            'unloading_charge' => 2500,
            'scheduled_on' => now('Asia/Colombo')->toDateString(),
            'status' => 'pending',
            'cargo' => [[
                'description' => 'Rice bags',
                'pieces' => 180,
                'weight_ton' => 3.6,
            ]],
        ])->assertCreated()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('bill', null);

        $order = $this->putJson('/api/delivery/orders/'.$pending->json('id'), $this->kandyPayload($box, $open, $driver, $helperA, $helperB, $driverB, $helperC) + [
            'customer_phone' => $pending->json('customer.phone'),
        ])
            ->assertOk()
            ->assertJsonPath('status', 'accepted')
            ->assertJsonPath('freight', 48720)
            ->assertJsonPath('customer_total', 54220);

        $this->assertNotNull($order->json('bill.id'));
        $this->assertCount(2, $order->json('assignments'));
        $this->assertCount(3, $order->json('assignments.0.crew'));

        $this->postJson('/api/delivery/orders', [
            'customer_name' => 'Other shop',
            'customer_phone' => '077'.fake()->unique()->numerify('#######'),
            'pickup_name' => 'Pettah',
            'drop_name' => 'Galle',
            'distance_km' => 120,
            'rate_per_km' => 420,
            'scheduled_on' => now('Asia/Colombo')->toDateString(),
            'status' => 'pending',
            'assignments' => [[
                'lorry_id' => $box,
                'crew' => [['employee_id' => $driver, 'role' => 'driver']],
            ]],
        ])->assertStatus(422);

        $draft = $this->postJson('/api/delivery/orders', [
            'customer_name' => 'Ocean Catch',
            'customer_phone' => '077'.fake()->unique()->numerify('#######'),
            'pickup_name' => 'Orugodawatta',
            'drop_name' => 'Negombo',
            'distance_km' => 38,
            'rate_per_km' => 380,
            'band_key' => 'regional',
            'loading_charge' => 1500,
            'scheduled_on' => now('Asia/Colombo')->addDay()->toDateString(),
            'status' => 'pending',
        ])->assertCreated()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('customer_total', 15940)
            ->assertJsonPath('bill', null);

        $this->postJson('/api/delivery/orders/'.$order->json('id').'/payments', [
            'amount' => 20000,
            'method' => 'cash',
        ])->assertStatus(422);

        $this->postJson('/api/delivery/orders/'.$draft->json('id').'/status', [
            'status' => 'ongoing',
        ])->assertStatus(422);

        Carbon::setTestNow(Carbon::parse('2026-12-29 08:05:00', 'Asia/Colombo'));
        $this->getJson('/api/delivery/orders/'.$order->json('id'))
            ->assertOk()
            ->assertJsonPath('status', 'ongoing');
    }

    public function test_city_minimum_and_return_kilometres(): void
    {
        [, $owner] = $this->tenantWithUser();
        Sanctum::actingAs($owner);

        $this->postJson('/api/delivery/orders', [
            'customer_name' => 'Short hop',
            'customer_phone' => '077'.fake()->unique()->numerify('#######'),
            'pickup_name' => 'Yard',
            'drop_name' => 'Pettah',
            'distance_km' => 3,
            'rate_per_km' => 550,
            'band_key' => 'city',
            'status' => 'pending',
        ])->assertCreated()->assertJsonPath('freight', 4500);

        $this->postJson('/api/delivery/orders', [
            'customer_name' => 'Return billed',
            'customer_phone' => '077'.fake()->unique()->numerify('#######'),
            'pickup_name' => 'Yard',
            'drop_name' => 'Nugegoda',
            'distance_km' => 10,
            'rate_per_km' => 550,
            'band_key' => 'city',
            'bill_return' => true,
            'status' => 'pending',
        ])->assertCreated()->assertJsonPath('freight', 11000);
    }

    public function test_kilometres_bill_company_paid_batta_and_driver_salary(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-29 07:30:00', 'Asia/Colombo'));
        [, $owner] = $this->tenantWithUser();
        Sanctum::actingAs($owner);

        $lorry = $this->postJson('/api/delivery/lorries', [
            'plate' => 'WP KM-'.fake()->unique()->numerify('####'),
            'body' => 'box',
            'trunk_ft' => '20.5',
            'rate_per_km' => 80,
        ])->assertCreated()->json('id');

        $driver = $this->employee('Kamal Silva', fake()->unique()->numerify('9########V'));

        $pending = $this->postJson('/api/delivery/orders', [
            'customer_name' => 'Jaffna Traders',
            'customer_phone' => '077'.fake()->unique()->numerify('#######'),
            'pickup_name' => 'Jaffna Market',
            'drop_name' => 'Pettah',
            'scheduled_on' => now('Asia/Colombo')->toDateString(),
            'status' => 'pending',
        ])->assertCreated()->assertJsonPath('status', 'pending');

        $phone = $pending->json('customer.phone');
        $order = $this->putJson('/api/delivery/orders/'.$pending->json('id'), [
            'customer_name' => 'Jaffna Traders',
            'customer_phone' => $phone,
            'pickup_name' => 'Jaffna Market',
            'drop_name' => 'Pettah',
            'scheduled_on' => now('Asia/Colombo')->toDateString(),
            'status' => 'pending',
            'assignments' => [[
                'lorry_id' => $lorry,
                'batta' => 1500,
                'company_pays_batta' => true,
                'fuel_amount' => 4000,
                'fuel_is_lump' => true,
                'company_pays_fuel' => false,
                'crew' => [['employee_id' => $driver, 'role' => 'driver']],
            ]],
        ])->assertOk()
            ->assertJsonPath('status', 'accepted')
            ->assertJsonPath('billed_extras', 1500)
            ->assertJsonPath('trip_cost', 4000);

        $this->postJson('/api/delivery/orders/'.$order->json('id').'/status', [
            'status' => 'pending',
        ])->assertStatus(422);

        $this->postJson('/api/delivery/orders/'.$order->json('id').'/status', [
            'status' => 'ongoing',
        ])->assertOk();

        $this->postJson('/api/delivery/orders/'.$order->json('id').'/status', [
            'status' => 'completed',
        ])->assertOk()->assertJsonPath('status', 'completed');

        $this->putJson('/api/delivery/orders/'.$order->json('id'), [
            'customer_name' => 'Jaffna Traders',
            'customer_phone' => $phone,
            'pickup_name' => 'Jaffna Market',
            'drop_name' => 'Pettah',
            'scheduled_on' => now('Asia/Colombo')->toDateString(),
            'status' => 'completed',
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
                'crew' => [['employee_id' => $driver, 'role' => 'driver', 'charge_per_km' => 50]],
            ]],
        ])->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('freight', 8000)
            ->assertJsonPath('customer_total', 9500)
            ->assertJsonPath('assignments.0.crew.0.charge', 5000)
            ->assertJsonPath('assignments.0.ot_hours', 2)
            ->assertJsonPath('assignments.0.ot_pay', 400);

        $this->postJson('/api/delivery/orders/'.$order->json('id').'/payments', [
            'amount' => 1,
            'method' => 'cash',
        ])->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('amount_paid', 1);

        $this->getJson('/api/delivery/driver-pay?year=2026&month=12')
            ->assertOk()
            ->assertJsonPath('data.0.employee_id', $driver)
            ->assertJsonPath('data.0.orders', 1)
            ->assertJsonPath('data.0.order_numbers.0', $order->json('number'))
            ->assertJsonPath('data.0.km', 100)
            ->assertJsonPath('data.0.batta', 0)
            ->assertJsonPath('data.0.advance', 500)
            ->assertJsonPath('data.0.advance_orders.0.number', $order->json('number'))
            ->assertJsonPath('data.0.ot_hours', 2)
            ->assertJsonPath('data.0.ot_pay', 400)
            ->assertJsonPath('data.0.gross', 5000)
            ->assertJsonPath('data.0.net', 4900);

        $held = $this->postJson('/api/delivery/orders', [
            'customer_name' => 'Galle Mills',
            'customer_phone' => '077'.fake()->unique()->numerify('#######'),
            'pickup_name' => 'Galle',
            'drop_name' => 'Colombo',
            'scheduled_on' => now('Asia/Colombo')->addDay()->toDateString(),
            'status' => 'pending',
            'assignments' => [[
                'lorry_id' => $lorry,
                'actual_km' => 0,
                'crew' => [['employee_id' => $driver, 'role' => 'driver']],
            ]],
        ])->assertCreated()->assertJsonPath('status', 'accepted');

        $this->postJson('/api/delivery/orders/'.$held->json('id').'/payments', [
            'amount' => 100,
            'method' => 'cash',
        ])->assertStatus(422);
    }

    public function test_crew_can_be_added_without_a_salary_or_nic(): void
    {
        [, $owner] = $this->tenantWithUser();
        Sanctum::actingAs($owner);

        $this->postJson('/api/employees', [
            'name' => 'Kasun Silva',
            'phone' => '077'.fake()->unique()->numerify('#######'),
            'address' => 'Peliyagoda',
            'position' => 'Driver',
        ])->assertCreated()
            ->assertJsonPath('name', 'Kasun Silva')
            ->assertJsonPath('address', 'Peliyagoda')
            ->assertJsonPath('base_salary', '0.00')
            ->assertJsonPath('nic', null);

        $this->postJson('/api/employees', [
            'name' => 'Missing phone',
            'address' => 'Peliyagoda',
            'position' => 'Helper',
        ])->assertStatus(422);
    }

    public function test_complete_records_trip_pay_and_owe_in_then_settles_when_the_bill_is_paid(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-29 08:05:00', 'Asia/Colombo'));
        [, $owner] = $this->tenantWithUser();
        Sanctum::actingAs($owner);

        $lorry = $this->postJson('/api/delivery/lorries', [
            'plate' => 'WP CL-'.fake()->unique()->numerify('####'),
            'body' => 'box',
            'trunk_ft' => '14.5',
            'rate_per_km' => 100,
        ])->assertCreated()->json('id');
        $driver = $this->employee('Nimal Perera', fake()->unique()->numerify('9########V'));
        $helper = $this->employee('Lahiru Madushan', fake()->unique()->numerify('9########V'));

        $pending = $this->postJson('/api/delivery/orders', [
            'customer_name' => 'Pettah Wholesale',
            'customer_phone' => '077'.fake()->unique()->numerify('#######'),
            'pickup_name' => 'Yard',
            'drop_name' => 'Pettah',
            'scheduled_on' => now('Asia/Colombo')->toDateString(),
            'status' => 'pending',
        ])->assertCreated();

        $orderId = $pending->json('id');
        $this->putJson('/api/delivery/orders/'.$orderId, [
            'customer_name' => 'Pettah Wholesale',
            'customer_phone' => $pending->json('customer.phone'),
            'pickup_name' => 'Yard',
            'drop_name' => 'Pettah',
            'scheduled_on' => now('Asia/Colombo')->toDateString(),
            'status' => 'pending',
            'assignments' => [[
                'lorry_id' => $lorry,
                'crew' => [
                    ['employee_id' => $driver, 'role' => 'driver'],
                    ['employee_id' => $helper, 'role' => 'helper'],
                ],
            ]],
        ])->assertOk()->assertJsonPath('status', 'ongoing');

        $shown = $this->getJson('/api/delivery/orders/'.$orderId)->assertOk();
        $assignmentId = $shown->json('assignments.0.id');

        $this->postJson('/api/delivery/orders/'.$orderId.'/complete', [
            'receiver_name' => 'Shop keeper',
            'settlement' => 'owe_in',
            'owe_in_due_date' => now('Asia/Colombo')->addDays(7)->toDateString(),
            'assignments' => [[
                'id' => $assignmentId,
                'actual_km' => 40,
                'advance' => 200,
                'hours_worked' => 10,
                'ot_hourly_rate' => 150,
                'crew' => [
                    ['employee_id' => $driver, 'role' => 'driver', 'charge_per_km' => 25],
                    ['employee_id' => $helper, 'role' => 'helper', 'charge' => 800],
                ],
            ]],
        ])->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('freight', 4000)
            ->assertJsonPath('assignments.0.crew.0.charge', 1000)
            ->assertJsonPath('assignments.0.crew.1.charge', 800)
            ->assertJsonPath('bill.status', 'owe_in')
            ->assertJsonPath('balance_due', 4000);

        $billId = $shown->json('bill.id') ?? $this->getJson('/api/delivery/orders/'.$orderId)->json('bill.id');
        $this->getJson('/api/bills/'.$billId)->assertOk()->assertJsonPath('status', 'owe_in');

        $this->postJson('/api/bills/'.$billId.'/payments', [
            'amount' => 4000,
            'method' => 'cash',
        ])->assertCreated();

        $this->getJson('/api/delivery/orders/'.$orderId)
            ->assertOk()
            ->assertJsonPath('status', 'settled')
            ->assertJsonPath('balance_due', 0);

        $salaries = collect($this->getJson('/api/delivery/driver-pay?year=2026&month=12')->assertOk()->json('data'));
        $driverPay = $salaries->firstWhere('employee_id', $driver);
        $helperPay = $salaries->firstWhere('employee_id', $helper);
        $this->assertSame(1000.0, (float) $driverPay['gross']);
        $this->assertSame(200.0, (float) $driverPay['advance']);
        $this->assertSame($pending->json('number'), $driverPay['advance_orders'][0]['number']);
        $this->assertSame(800.0, (float) $helperPay['gross']);
        $this->assertSame('helper', $helperPay['role']);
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
            'scheduled_on' => now('Asia/Colombo')->toDateString(),
            'status' => 'pending',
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
                        ['employee_id' => $driver, 'role' => 'driver'],
                        ['employee_id' => $helperA, 'role' => 'helper'],
                        ['employee_id' => $helperB, 'role' => 'helper'],
                    ],
                ],
                [
                    'lorry_id' => $open,
                    'cargo_note' => '60 bags · 1.2 ton',
                    'fuel_litres' => 18,
                    'fuel_price' => 387,
                    'toll' => 400,
                    'crew' => [
                        ['employee_id' => $driverB, 'role' => 'driver'],
                        ['employee_id' => $helperC, 'role' => 'helper'],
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
