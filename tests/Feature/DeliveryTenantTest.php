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

    public function test_super_admin_onboards_a_delivery_yard_without_a_rate_card(): void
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
        $this->assertFalse($enabled->contains('delivery_rates'));
        $this->assertFalse($enabled->contains('admit_vehicle'));
        $this->assertFalse($enabled->contains('attendance'));
        $this->assertFalse($enabled->contains('payroll'));
    }

    public function test_kandy_order_assigns_lorries_and_blocks_a_second_booking(): void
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
            ->assertJsonPath('customer_total', 0)
            ->assertJsonPath('bill', null);

        $this->assertCount(2, $order->json('assignments'));
        $this->assertCount(3, $order->json('assignments.0.crew'));

        $this->postJson('/api/delivery/orders', [
            'customer_name' => 'Other shop',
            'customer_phone' => '077'.fake()->unique()->numerify('#######'),
            'pickup_name' => 'Pettah',
            'drop_name' => 'Galle',
            'scheduled_on' => now('Asia/Colombo')->toDateString(),
            'status' => 'pending',
            'assignments' => [[
                'lorry_id' => $box,
                'crew' => [['employee_id' => $driver, 'role' => 'driver']],
            ]],
        ])->assertStatus(422);

        $this->postJson('/api/delivery/orders/'.$order->json('id').'/status', [
            'status' => 'ongoing',
        ])->assertStatus(422);

        Carbon::setTestNow(Carbon::parse('2026-12-29 08:05:00', 'Asia/Colombo'));
        $this->getJson('/api/delivery/orders/'.$order->json('id'))
            ->assertOk()
            ->assertJsonPath('status', 'accepted');
    }

    public function test_orders_list_puts_pending_then_ongoing_then_accepted_first(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-29 09:00:00', 'Asia/Colombo'));
        [, $owner] = $this->tenantWithUser();
        Sanctum::actingAs($owner);

        $lorryA = $this->lorry();
        $lorryB = $this->lorry();
        $lorryC = $this->lorry();
        $driver = $this->employee('List Driver', fake()->unique()->numerify('9########V'));

        $pending = $this->order('Pending Co', '0772000001');
        $accepted = $this->assignedOrder('Accepted Co', '0772000002', $lorryA, $driver);
        $ongoing = $this->assignedOrder('Ongoing Co', '0772000003', $lorryB, $driver);
        $this->startTrip($ongoing['id'], $ongoing['assignment_id'], 1000);
        $done = $this->assignedOrder('Done Co', '0772000004', $lorryC, $driver);
        $this->startTrip($done['id'], $done['assignment_id'], 2000);
        Carbon::setTestNow(Carbon::parse('2026-12-29 12:00:00', 'Asia/Colombo'));
        $this->stopTrip($done['id'], $done['assignment_id'], 2040);
        $this->completeTrip($done['id'], $done['assignment_id'], $driver);

        $numbers = collect($this->getJson('/api/delivery/orders')->assertOk()->json('data'))->pluck('status')->all();
        $this->assertSame(['pending', 'ongoing', 'accepted', 'completed'], array_slice($numbers, 0, 4));
        $this->assertSame($pending->json('number'), $this->getJson('/api/delivery/orders')->json('data.0.number'));
    }

    public function test_manual_start_stop_counts_hours_ot_and_night_shift(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-29 16:50:00', 'Asia/Colombo'));
        [, $owner] = $this->tenantWithUser();
        Sanctum::actingAs($owner);

        $lorry = $this->lorry();
        $driver = $this->employee('Night Driver', fake()->unique()->numerify('9########V'));
        $helper = $this->employee('Night Helper', fake()->unique()->numerify('9########V'));
        $trip = $this->assignedOrder('Night Co', '0772000010', $lorry, $driver, $helper);

        $this->postJson('/api/delivery/orders/'.$trip['id'].'/complete', [
            'assignments' => [],
        ])->assertStatus(422);

        $started = $this->startTrip($trip['id'], $trip['assignment_id'], 143022);
        $this->assertSame('ongoing', $started['status']);
        $this->assertNotNull($started['assignments'][0]['started_at']);
        $this->assertEquals(143022, $started['assignments'][0]['start_meter']);

        Carbon::setTestNow(Carbon::parse('2026-12-30 02:30:00', 'Asia/Colombo'));
        $stopped = $this->stopTrip($trip['id'], $trip['assignment_id'], 143083);
        $this->assertTrue($stopped['trip_stopped']);
        $this->assertEquals(9.67, $stopped['assignments'][0]['hours_worked']);
        $this->assertEquals(0.67, $stopped['assignments'][0]['ot_hours']);
        $this->assertTrue($stopped['assignments'][0]['night_shift']);
        $this->assertEquals(61, $stopped['assignments'][0]['actual_km']);

        $done = $this->postJson('/api/delivery/orders/'.$trip['id'].'/complete', [
            'receiver_name' => 'Store keeper',
            'assignments' => [[
                'id' => $trip['assignment_id'],
                'advance' => 200,
                'ot_hourly_rate' => 150,
                'night_shift_pay' => 800,
                'custom_expenses' => [['description' => 'Loading help', 'amount' => 300]],
                'bill_night_shift' => 2500,
                'bill_driver_pay' => 6000,
                'bill_labor' => 1500,
                'bill_ot' => 400,
                'bill_other_items' => [
                    ['description' => 'Parking', 'amount' => 150],
                    ['description' => 'Toll', 'amount' => 50],
                ],
                'crew' => [
                    ['employee_id' => $driver, 'role' => 'driver', 'charge_per_km' => 30],
                    ['employee_id' => $helper, 'role' => 'helper', 'charge' => 700],
                ],
            ]],
        ])->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('customer_total', 10600)
            ->assertJsonPath('assignments.0.crew.0.charge', 1830)
            ->assertJsonPath('assignments.0.crew.0.charge_per_km', 30)
            ->assertJsonPath('assignments.0.bill_other', 200)
            ->assertJsonPath('assignments.0.bill_other_items.0.description', 'Parking')
            ->assertJsonPath('assignments.0.night_shift_pay', 800);

        $this->assertEqualsWithDelta(1830 + 700 + 800 + 100.5 + 300, (float) $done->json('trip_cost'), 0.02);

        $this->postJson('/api/delivery/orders/'.$trip['id'].'/payments', [
            'amount' => 1000,
            'method' => 'cash',
        ])->assertStatus(422);

        $customerId = $done->json('customer.id');
        $index = $this->getJson('/api/delivery/billing?year=2026&month=12')->assertOk();
        $companyRow = collect($index->json('data'))->firstWhere('id', $customerId);
        $this->assertNotNull($companyRow);
        $this->assertSame($done->json('customer.name'), $companyRow['name']);
        $this->assertArrayNotHasKey('plate', $companyRow);
        $this->assertGreaterThanOrEqual(1, $companyRow['vehicles']);

        $sheet = $this->getJson('/api/delivery/billing/'.$customerId.'?year=2026&month=12')->assertOk();
        $this->assertNotEmpty($sheet->json('vehicles.0.plate'));
        $this->assertEquals(2500, $sheet->json('vehicles.0.rows.0.night_shift'));
        $this->assertEquals(6000, $sheet->json('vehicles.0.rows.0.driver_pay'));
        $this->assertEquals(10600, $sheet->json('totals.amount'));

        $lorryId = (int) $sheet->json('vehicles.0.lorry_id');
        $opened = $this->postJson('/api/delivery/billing/'.$customerId.'/lorries/'.$lorryId, [
            'year' => 2026,
            'month' => 12,
        ])->assertOk();
        $billId = $opened->json('bill.id');
        $this->getJson('/api/bills/'.$billId)
            ->assertOk()
            ->assertJsonPath('balance_due', '10600.00')
            ->assertJsonPath('delivery_month.customer_id', $customerId)
            ->assertJsonPath('delivery_month.lorry_id', $lorryId)
            ->assertJsonPath('delivery_month.year', 2026)
            ->assertJsonPath('delivery_month.month', 12);

        $openedSheet = $this->getJson('/api/delivery/billing/'.$customerId.'/lorries/'.$lorryId.'?year=2026&month=12')->assertOk();
        $this->assertNotEmpty($openedSheet->json('bill.share_token'));
        $this->assertCount(1, $openedSheet->json('vehicles'));
        $this->assertNotEmpty($openedSheet->json('header.customer_name'));
        $this->assertNotEmpty($openedSheet->json('header.vehicle_no'));
        $this->assertSame($openedSheet->json('bill.bill_number'), $openedSheet->json('header.invoice_no'));
        $this->assertSame(2026, $openedSheet->json('header.year'));
        $this->assertSame(12, $openedSheet->json('header.month'));
        $this->assertNull($openedSheet->json('header.supervisor'));
        $this->assertIsArray($openedSheet->json('header.phones'));
        $this->assertIsArray($openedSheet->json('header.drivers'));

        $this->postJson('/api/bills/'.$billId.'/items', [
            'type' => 'discount',
            'description' => 'Month discount',
            'quantity' => 1,
            'unit_price' => 600,
        ])->assertCreated();
        $this->postJson('/api/delivery/billing/'.$customerId.'/lorries/'.$lorryId, [
            'year' => 2026,
            'month' => 12,
        ])->assertOk();
        $this->getJson('/api/bills/'.$billId)
            ->assertOk()
            ->assertJsonPath('balance_due', '10000.00');
        $discountId = collect($this->getJson('/api/bills/'.$billId)->json('items'))->firstWhere('type', 'discount')['id'];
        $this->deleteJson('/api/bills/'.$billId.'/items/'.$discountId)->assertOk();

        $this->postJson('/api/bills/'.$billId.'/payments', [
            'amount' => 10600,
            'method' => 'cash',
        ])->assertCreated();

        $this->getJson('/api/delivery/orders/'.$trip['id'])
            ->assertOk()
            ->assertJsonPath('status', 'settled');

        $salaries = collect($this->getJson('/api/delivery/driver-pay?year=2026&month=12')->assertOk()->json('data'));
        $driverPay = $salaries->firstWhere('employee_id', $driver);
        $this->assertSame(2930.0, (float) $driverPay['gross']);
        $this->assertSame(800.0, (float) $driverPay['night_shift_pay']);
        $this->assertSame(300.0, (float) $driverPay['custom_pay']);
        $this->assertEqualsWithDelta(0.67, (float) $driverPay['ot_hours'], 0.01);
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

    /**
     * @return array{id: int, assignment_id: int}
     */
    private function assignedOrder(string $company, string $phone, int $lorry, int $driver, ?int $helper = null): array
    {
        $pending = $this->order($company, $phone);
        $crew = [['employee_id' => $driver, 'role' => 'driver']];
        if ($helper) {
            $crew[] = ['employee_id' => $helper, 'role' => 'helper'];
        }
        $order = $this->putJson('/api/delivery/orders/'.$pending->json('id'), [
            'customer_name' => $company,
            'customer_phone' => $phone,
            'pickup_name' => 'Yard',
            'drop_name' => 'Pettah',
            'scheduled_on' => now('Asia/Colombo')->toDateString(),
            'status' => 'pending',
            'assignments' => [[
                'lorry_id' => $lorry,
                'crew' => $crew,
            ]],
        ])->assertOk()->assertJsonPath('status', 'accepted');

        return [
            'id' => (int) $order->json('id'),
            'assignment_id' => (int) $order->json('assignments.0.id'),
        ];
    }

    private function order(string $company, string $phone)
    {
        return $this->postJson('/api/delivery/orders', [
            'customer_name' => $company,
            'customer_phone' => $phone,
            'pickup_name' => 'Yard',
            'drop_name' => 'Pettah',
            'scheduled_on' => now('Asia/Colombo')->toDateString(),
            'status' => 'pending',
        ])->assertCreated();
    }

    /**
     * @return array<string, mixed>
     */
    private function startTrip(int $orderId, int $assignmentId, float $meter): array
    {
        return $this->postJson('/api/delivery/orders/'.$orderId.'/start', [
            'assignments' => [['id' => $assignmentId, 'start_meter' => $meter]],
        ])->assertOk()->json();
    }

    /**
     * @return array<string, mixed>
     */
    private function stopTrip(int $orderId, int $assignmentId, float $meter): array
    {
        return $this->postJson('/api/delivery/orders/'.$orderId.'/stop', [
            'assignments' => [['id' => $assignmentId, 'end_meter' => $meter]],
        ])->assertOk()->json();
    }

    private function completeTrip(int $orderId, int $assignmentId, int $driver): void
    {
        $this->postJson('/api/delivery/orders/'.$orderId.'/complete', [
            'assignments' => [[
                'id' => $assignmentId,
                'bill_driver_pay' => 1000,
                'crew' => [['employee_id' => $driver, 'role' => 'driver', 'charge_per_km' => 10]],
            ]],
        ])->assertOk();
    }

    private function lorry(): int
    {
        return $this->postJson('/api/delivery/lorries', [
            'plate' => 'WP TEST-'.fake()->unique()->numerify('####'),
            'body' => 'box',
            'trunk_ft' => '14.5',
        ])->assertCreated()->json('id');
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
                    'crew' => [
                        ['employee_id' => $driver, 'role' => 'driver'],
                        ['employee_id' => $helperA, 'role' => 'helper'],
                        ['employee_id' => $helperB, 'role' => 'helper'],
                    ],
                ],
                [
                    'lorry_id' => $open,
                    'cargo_note' => '60 bags · 1.2 ton',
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
