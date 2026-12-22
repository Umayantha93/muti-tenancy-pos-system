<?php

namespace Tests\Feature;

use App\Models\Part;
use App\Models\User;
use App\Support\BusinessTypes;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WholesaleTradeTest extends TestCase
{
    public function test_sales_ref_bill_stays_a_quotation_until_the_owner_approves_it(): void
    {
        [$tenant, $owner] = $this->wholesale();
        Sanctum::actingAs($owner);

        $createdRef = $this->postJson('/api/tenant/staff', [
            'name' => 'Nimal Ref',
            'phone' => '0771112233',
            'email' => 'ref-'.uniqid().'@wholesale.test',
            'password' => 'password123',
            'role' => 'sales_ref',
        ])->assertCreated();
        $refId = $createdRef->json('id');
        $this->assertNotEmpty($createdRef->json('employee_id'));
        $this->assertSame('Sales ref', $createdRef->json('employee.position'));

        $customerId = $this->postJson('/api/customers', [
            'name' => 'Kandy Stores',
            'phone' => '0775550199',
            'area' => 'Kandy',
            'code' => 'KAN-1',
            'kyc' => ['company_name' => 'Kandy Stores Ltd'],
        ])->assertCreated()->json('id');

        $part = Part::create([
            'name' => 'Soap box',
            'brand' => 'Generic',
            'type' => 'Goods',
            'price' => 100,
            'cost_price' => 40,
            'stock_qty' => 0,
        ]);

        $ref = User::query()->findOrFail($refId);
        Sanctum::actingAs($ref);

        $this->postJson('/api/part-sales', [
            'customer_id' => $customerId,
            'on_credit' => true,
            'items' => [['part_id' => $part->id, 'quantity' => 5]],
        ])->assertStatus(422);

        $sale = $this->postJson('/api/part-sales', [
            'customer_id' => $customerId,
            'quotation_date' => '2026-12-18',
            'items' => [['part_id' => $part->id, 'quantity' => 5]],
        ])->assertCreated();

        $billId = $sale->json('bill.id');
        $this->assertSame('quotation', $sale->json('bill.status'));
        $this->assertSame('2026-12-18', $sale->json('bill.admission_date'));
        $this->assertSame('2026-12-18', $sale->json('bill.quotation_date'));
        $this->assertNull($sale->json('bill.delivery_date'));
        $this->assertEquals(0, $part->fresh()->stock_qty);

        $this->putJson("/api/wholesale/bills/{$billId}/delivery-date", [
            'delivery_date' => '2026-12-22',
        ])->assertOk()->assertJsonPath('delivery_date', '2026-12-22');

        $this->postJson("/api/bills/{$billId}/payments", [
            'amount' => 100,
            'method' => 'cash',
        ])->assertStatus(422);

        Sanctum::actingAs($owner);
        $approved = $this->postJson("/api/wholesale/bills/{$billId}/approve", [
            'settlement' => 'owe_in',
        ])->assertOk();
        $this->assertSame('open', $approved->json('status'));
        $this->assertEquals(-5, $part->fresh()->stock_qty);

        $shown = $this->getJson("/api/bills/{$billId}")->assertOk();
        $this->assertSame('Nimal Ref', $shown->json('sales_ref.name'));
        $this->assertSame('0771112233', $shown->json('sales_ref.phone'));
        $this->assertNotEmpty($shown->json('customer_outstanding'));
    }

    public function test_partial_return_makes_a_return_invoice_and_damaged_stock_stays_out(): void
    {
        [, $owner] = $this->wholesale();
        Sanctum::actingAs($owner);

        $customerId = $this->postJson('/api/customers', [
            'name' => 'Galle Shop',
            'phone' => '0775550188',
            'area' => 'Galle',
        ])->assertCreated()->json('id');

        $part = Part::create([
            'name' => 'Rice bag',
            'brand' => 'Generic',
            'type' => 'Goods',
            'price' => 100,
            'cost_price' => 40,
            'stock_qty' => 50,
        ]);

        $sale = $this->postJson('/api/part-sales', [
            'customer_id' => $customerId,
            'on_credit' => true,
            'payment_amount' => 0,
            'items' => [['part_id' => $part->id, 'quantity' => 50]],
        ])->assertCreated();
        $billId = $sale->json('bill.id');
        $itemId = $sale->json('bill.items.0.id');
        $this->assertEquals(0, $part->fresh()->stock_qty);

        $this->postJson("/api/wholesale/bills/{$billId}/returns", [
            'kind' => 'damaged',
            'items' => [['bill_item_id' => $itemId, 'quantity' => 50]],
        ])->assertStatus(422);

        $returned = $this->postJson("/api/wholesale/bills/{$billId}/returns", [
            'kind' => 'damaged',
            'items' => [['bill_item_id' => $itemId, 'quantity' => 20]],
        ])->assertCreated();
        $this->assertSame('damaged', $returned->json('kind'));
        $this->assertEquals(0, $part->fresh()->stock_qty);

        $bill = $this->getJson("/api/bills/{$billId}")->assertOk();
        $this->assertEquals(3000, (float) $bill->json('balance_due'));
        $this->assertNotEmpty($bill->json('return_invoices'));
    }

    public function test_targets_and_outstanding_pdf_follow_the_date_range(): void
    {
        [, $owner] = $this->wholesale();
        Sanctum::actingAs($owner);

        $refId = $this->postJson('/api/tenant/staff', [
            'name' => 'Fayaz',
            'phone' => '0772223344',
            'email' => 'fayaz-'.uniqid().'@wholesale.test',
            'password' => 'password123',
            'role' => 'sales_ref',
        ])->assertCreated()->json('id');

        $this->postJson('/api/wholesale/targets', [
            'sales_ref_id' => $refId,
            'area' => 'Matara',
            'kind' => 'sale',
            'starts_on' => now()->startOfMonth()->toDateString(),
            'ends_on' => now()->endOfMonth()->toDateString(),
            'amount' => 5000000,
        ])->assertCreated();

        $this->postJson('/api/wholesale/targets', [
            'sales_ref_id' => $refId,
            'area' => 'Matara',
            'kind' => 'pdc',
            'starts_on' => now()->startOfMonth()->toDateString(),
            'ends_on' => now()->endOfMonth()->toDateString(),
            'amount' => 2500000,
        ])->assertCreated();

        $report = $this->getJson('/api/wholesale/targets')->assertOk();
        $this->assertNotEmpty($report->json('sales'));
        $this->assertNotEmpty($report->json('pdc'));

        $this->get('/api/customers/outstanding/pdf')->assertOk();
        $this->get('/api/customers/outstanding/pdf?sales_ref_id='.$refId)->assertOk();

        $part = Part::create([
            'name' => 'Tea pack',
            'brand' => 'Generic',
            'type' => 'Goods',
            'price' => 200,
            'cost_price' => 80,
            'stock_qty' => 20,
        ]);
        $customerId = $this->postJson('/api/customers', [
            'name' => 'Matara Stores',
            'phone' => '0775550177',
            'area' => 'Matara',
            'sales_ref_id' => $refId,
        ])->assertCreated()->json('id');
        $quoted = $this->postJson('/api/part-sales', [
            'customer_id' => $customerId,
            'sales_ref_id' => $refId,
            'on_credit' => true,
            'items' => [['part_id' => $part->id, 'quantity' => 2]],
        ])->assertCreated();
        $this->assertSame('open', $quoted->json('bill.status'));
        $openBillId = $quoted->json('bill.id');
        \App\Models\Bill::query()->whereKey($openBillId)->update(['sales_ref_id' => null]);

        $listedOutstanding = $this->getJson('/api/customers/outstanding?sales_ref_id='.$refId)->assertOk();
        $this->assertTrue(collect($listedOutstanding->json('data'))->contains(fn ($row) => (int) $row['id'] === (int) $customerId));
        $this->assertEquals(400, collect($listedOutstanding->json('data'))->firstWhere('id', $customerId)['outstanding_balance']);

        $quotationCustomer = $this->postJson('/api/customers', [
            'name' => 'Quote Only Shop',
            'phone' => '0775550166',
            'sales_ref_id' => $refId,
        ])->assertCreated()->json('id');
        $ref = User::query()->findOrFail($refId);
        Sanctum::actingAs($ref);
        $this->postJson('/api/part-sales', [
            'customer_id' => $quotationCustomer,
            'quotation_date' => now()->toDateString(),
            'items' => [['part_id' => $part->id, 'quantity' => 1]],
        ])->assertCreated();
        Sanctum::actingAs($owner);
        $afterQuote = $this->getJson('/api/customers/outstanding')->assertOk();
        $this->assertFalse(collect($afterQuote->json('data'))->contains(fn ($row) => (int) $row['id'] === (int) $quotationCustomer));

        $idleId = $this->postJson('/api/tenant/staff', [
            'name' => 'Idle Ref',
            'phone' => '0772223355',
            'email' => 'idle-'.uniqid().'@wholesale.test',
            'password' => 'password123',
            'role' => 'sales_ref',
        ])->assertCreated()->json('id');

        $listed = $this->getJson('/api/wholesale/targets')->assertOk();
        $this->assertTrue(collect($listed->json('sales'))->contains(fn ($row) => (int) $row['sales_ref_id'] === (int) $idleId));
        $this->assertTrue(collect($listed->json('pdc'))->contains(fn ($row) => (int) $row['sales_ref_id'] === (int) $idleId));
        $this->assertSame(1, collect($listed->json('sales'))->where('sales_ref_id', $refId)->count());
        $this->assertSame(1, collect($listed->json('pdc'))->where('sales_ref_id', $refId)->count());

        $saleRow = collect($listed->json('sales'))->first(fn ($row) => (int) $row['sales_ref_id'] === (int) $refId);
        $pdcRow = collect($listed->json('pdc'))->first(fn ($row) => (int) $row['sales_ref_id'] === (int) $refId);
        $expectedDays = (int) now()->startOfMonth()->startOfDay()->diffInDays(now()->startOfDay());
        $this->assertSame($expectedDays, $saleRow['date_count']);
        $this->assertSame($expectedDays, $pdcRow['date_count']);
        $this->assertEquals(5000000, $saleRow['target']);
        $this->assertEquals(2500000, $pdcRow['target']);

        $this->postJson('/api/wholesale/targets', [
            'sales_ref_id' => $refId,
            'kind' => 'sale',
            'starts_on' => now()->startOfMonth()->toDateString(),
            'ends_on' => now()->endOfMonth()->toDateString(),
            'amount' => 5500000,
        ])->assertOk();

        $updated = $this->getJson('/api/wholesale/targets')->assertOk();
        $this->assertSame(1, collect($updated->json('sales'))->where('sales_ref_id', $refId)->count());
        $this->assertEquals(5500000, collect($updated->json('sales'))->firstWhere('sales_ref_id', $refId)['target']);

        $ref = User::query()->findOrFail($refId);
        Sanctum::actingAs($ref);
        $own = $this->getJson('/api/wholesale/targets')->assertOk();
        $this->assertTrue(collect($own->json('sales'))->every(fn ($row) => (int) $row['sales_ref_id'] === (int) $refId));
        $this->assertTrue(collect($own->json('pdc'))->every(fn ($row) => (int) $row['sales_ref_id'] === (int) $refId));
        $this->getJson('/api/wholesale/targets/details?sales_ref_id='.$idleId.'&kind=sale')->assertOk()
            ->assertJsonPath('sales_ref_id', $refId);
    }

    public function test_team_photo_and_wholesale_month_salary_can_be_saved_and_paid(): void
    {
        [, $owner] = $this->wholesale();
        Sanctum::actingAs($owner);
        \Illuminate\Support\Facades\Storage::fake('public');

        $employeeId = $this->postJson('/api/employees', [
            'name' => 'Shop Keeper',
            'nic' => '901234567V',
            'phone' => '0771234500',
            'position' => 'Sales ref',
            'pay_type' => 'monthly',
            'amount' => 45000,
        ])->assertCreated()->json('id');

        $photo = $this->post('/api/employees/'.$employeeId.'/photo', [
            'photo' => \Illuminate\Http\UploadedFile::fake()->image('keeper.jpg'),
        ])->assertOk();
        $this->assertNotEmpty($photo->json('photo_url'));

        $saved = $this->putJson('/api/wholesale/salaries', [
            'month' => 12,
            'year' => 2026,
            'rows' => [
                ['employee_id' => $employeeId, 'amount' => 47250],
            ],
        ])->assertOk();
        $savedRow = collect($saved->json('rows'))->firstWhere('employee_id', $employeeId);
        $this->assertEquals(47250, $savedRow['amount']);

        $paid = $this->postJson('/api/wholesale/salaries/pay', [
            'month' => 12,
            'year' => 2026,
            'employee_id' => $employeeId,
        ])->assertOk();
        $paidRow = collect($paid->json('rows'))->firstWhere('employee_id', $employeeId);
        $this->assertSame('paid', $paidRow['status']);
        $this->assertEquals(47250, $paid->json('paid_total'));
    }

    public function test_owner_can_reject_a_quotation_and_the_sales_ref_can_fix_it(): void
    {
        [, $owner] = $this->wholesale();
        Sanctum::actingAs($owner);

        $refId = $this->postJson('/api/tenant/staff', [
            'name' => 'Fix Ref',
            'phone' => '0773334455',
            'email' => 'fix-'.uniqid().'@wholesale.test',
            'password' => 'password123',
            'role' => 'sales_ref',
        ])->assertCreated()->json('id');

        $otherId = $this->postJson('/api/tenant/staff', [
            'name' => 'Other Ref',
            'phone' => '0773334466',
            'email' => 'other-'.uniqid().'@wholesale.test',
            'password' => 'password123',
            'role' => 'sales_ref',
        ])->assertCreated()->json('id');

        $customerId = $this->postJson('/api/customers', [
            'name' => 'Reject Stores',
            'phone' => '0775550177',
            'area' => 'Galle',
        ])->assertCreated()->json('id');

        $part = Part::create([
            'name' => 'Soap carton',
            'brand' => 'Generic',
            'type' => 'Goods',
            'price' => 100,
            'cost_price' => 40,
            'stock_qty' => 20,
        ]);

        $ref = User::query()->findOrFail($refId);
        Sanctum::actingAs($ref);
        $billId = $this->postJson('/api/part-sales', [
            'customer_id' => $customerId,
            'items' => [['part_id' => $part->id, 'quantity' => 2]],
        ])->assertCreated()->json('bill.id');

        Sanctum::actingAs($owner);
        $this->postJson("/api/wholesale/bills/{$billId}/reject", [])->assertStatus(422);
        $rejected = $this->postJson("/api/wholesale/bills/{$billId}/reject", [
            'comment' => 'Price is too high for this shop.',
        ])->assertOk();
        $this->assertSame('rejected', $rejected->json('status'));
        $this->assertSame('Price is too high for this shop.', $rejected->json('rejection_comment'));
        $this->assertEquals(20, $part->fresh()->stock_qty);

        $this->postJson("/api/wholesale/bills/{$billId}/approve", [
            'settlement' => 'owe_in',
        ])->assertStatus(422);

        Sanctum::actingAs($ref);
        $seen = $this->getJson("/api/bills/{$billId}")->assertOk();
        $this->assertSame('Price is too high for this shop.', $seen->json('rejection_comment'));

        Sanctum::actingAs(User::query()->findOrFail($otherId));
        $hidden = $this->getJson("/api/bills/{$billId}")->assertOk();
        $this->assertNull($hidden->json('rejection_comment'));

        Sanctum::actingAs($ref);
        $fixed = $this->postJson("/api/wholesale/bills/{$billId}/resubmit")->assertOk();
        $this->assertSame('quotation', $fixed->json('status'));

        Sanctum::actingAs($owner);
        $approved = $this->postJson("/api/wholesale/bills/{$billId}/approve", [
            'settlement' => 'paid',
        ])->assertOk();
        $this->assertSame('paid', $approved->json('status'));
        $this->assertEquals(18, $part->fresh()->stock_qty);
    }

    /**
     * @return array{0: \App\Models\Tenant, 1: User}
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
        ])->assertCreated()->json('id');

        $owner = User::query()->where('tenant_id', $tenantId)->where('role', 'business_owner')->firstOrFail();

        return [$owner->tenant, $owner];
    }
}
