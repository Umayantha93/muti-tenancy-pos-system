<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\Feature;
use App\Models\Part;
use App\Models\User;
use App\Support\BusinessTypes;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BillPrintCloseTest extends TestCase
{
    public function test_owner_saves_advance_percent_and_bank_details_only_when_admin_enables_them(): void
    {
        $this->seed(\Database\Seeders\FeatureSeeder::class);
        $superAdmin = User::factory()->create(['tenant_id' => null, 'role' => 'super_admin', 'status' => 'active']);
        Sanctum::actingAs($superAdmin);

        $tenantId = $this->postJson('/api/super-admin/tenants', [
            'business_name' => 'Print Close '.uniqid(),
            'business_type' => BusinessTypes::WHOLESALE,
            'owner_name' => 'Shop Owner',
            'owner_phone' => '0771002003',
            'owner_email' => fake()->unique()->safeEmail(),
            'password' => 'password123',
            'payment_plan' => 'monthly',
            'plan_amount' => 15000,
        ])->assertCreated()->json('id');

        $catalog = $this->getJson('/api/super-admin/feature-catalog?business_type=wholesale')->assertOk();
        $this->assertContains('advance_payment', $catalog->json('optional'));
        $this->assertContains('bill_signatures', $catalog->json('optional'));
        $this->assertContains('bank_details', $catalog->json('optional'));
        $this->assertSame('billing', $catalog->json('nested.advance_payment'));
        $this->assertSame('billing', $catalog->json('nested.bill_signatures'));
        $this->assertSame('billing', $catalog->json('nested.bank_details'));

        $enabled = collect($this->getJson('/api/super-admin/tenants/'.$tenantId.'/features')->json('enabled'));
        $this->assertFalse($enabled->contains('advance_payment'));
        $this->assertFalse($enabled->contains('bill_signatures'));
        $this->assertFalse($enabled->contains('bank_details'));

        $owner = User::query()->where('tenant_id', $tenantId)->where('role', 'business_owner')->firstOrFail();
        Sanctum::actingAs($owner);

        $this->post('/api/tenant/profile', [
            'advance_payment_percent' => 30,
        ])->assertStatus(422);

        $this->post('/api/tenant/profile', [
            'bank_name' => 'Commercial Bank',
        ])->assertStatus(422);

        $this->post('/api/tenant/profile', [
            'show_bill_signatures' => true,
        ])->assertStatus(422);

        $tenant = $owner->tenant;
        $this->assertFalse((bool) $tenant->show_bill_signatures);
        $this->assertFalse((bool) $tenant->show_advance_payment);
        $this->assertFalse((bool) $tenant->show_bank_details);

        foreach (['advance_payment', 'bill_signatures', 'bank_details'] as $key) {
            $feature = Feature::query()->where('key', $key)->firstOrFail();
            $tenant->features()->syncWithoutDetaching([$feature->id => ['is_enabled' => true]]);
        }

        $this->post('/api/tenant/profile', [
            'advance_payment_percent' => 30,
            'bank_name' => 'Commercial Bank',
            'bank_branch' => 'Pettah',
            'bank_account_name' => 'Print Close',
            'bank_account_number' => '1234567890',
        ])->assertOk()
            ->assertJsonPath('advance_payment_percent', '30.00')
            ->assertJsonPath('bank_account_number', '1234567890')
            ->assertJsonPath('show_bill_signatures', false)
            ->assertJsonPath('show_advance_payment', false)
            ->assertJsonPath('show_bank_details', false);

        $customerId = $this->postJson('/api/customers', [
            'name' => 'Print Customer',
            'phone' => '0775550199',
        ])->assertCreated()->json('id');

        $part = Part::create([
            'name' => 'Print carton',
            'brand' => 'Generic',
            'type' => 'Goods',
            'price' => 1000,
            'cost_price' => 600,
            'stock_qty' => 10,
        ]);

        $sale = $this->postJson('/api/part-sales', [
            'customer_id' => $customerId,
            'payment_amount' => 1000,
            'items' => [['part_id' => $part->id, 'quantity' => 1]],
        ])->assertCreated();

        $token = Bill::withoutGlobalScopes()->findOrFail($sale->json('bill.id'))->ensureShareToken();

        $this->getJson('/api/bills/shared/'.$token)
            ->assertOk()
            ->assertJsonPath('show_bill_signatures', false)
            ->assertJsonPath('show_advance_payment', false)
            ->assertJsonPath('show_bank_details', false)
            ->assertJsonPath('tenant.advance_payment_percent', null)
            ->assertJsonPath('tenant.bank_account_number', null);

        $this->post('/api/tenant/profile', [
            'show_bill_signatures' => true,
            'show_advance_payment' => true,
            'show_bank_details' => true,
        ])->assertOk()
            ->assertJsonPath('show_bill_signatures', true)
            ->assertJsonPath('show_advance_payment', true)
            ->assertJsonPath('show_bank_details', true);

        $this->getJson('/api/bills/shared/'.$token)
            ->assertOk()
            ->assertJsonPath('show_bill_signatures', true)
            ->assertJsonPath('show_advance_payment', true)
            ->assertJsonPath('show_bank_details', true)
            ->assertJsonPath('tenant.advance_payment_percent', '30.00')
            ->assertJsonPath('tenant.bank_account_number', '1234567890');

        $this->post('/api/tenant/profile', [
            'show_bank_details' => false,
        ])->assertOk()
            ->assertJsonPath('show_bank_details', false);

        $this->getJson('/api/bills/shared/'.$token)
            ->assertOk()
            ->assertJsonPath('show_bill_signatures', true)
            ->assertJsonPath('show_advance_payment', true)
            ->assertJsonPath('show_bank_details', false)
            ->assertJsonPath('tenant.advance_payment_percent', '30.00')
            ->assertJsonPath('tenant.bank_account_number', null);

        $bank = Feature::query()->where('key', 'bank_details')->firstOrFail();
        $tenant->features()->updateExistingPivot($bank->id, ['is_enabled' => false]);

        $this->getJson('/api/bills/shared/'.$token)
            ->assertOk()
            ->assertJsonPath('show_bill_signatures', true)
            ->assertJsonPath('show_advance_payment', true)
            ->assertJsonPath('show_bank_details', false)
            ->assertJsonPath('tenant.advance_payment_percent', '30.00')
            ->assertJsonPath('tenant.bank_account_number', null);

        $advance = Feature::query()->where('key', 'advance_payment')->firstOrFail();
        $tenant->features()->updateExistingPivot($advance->id, ['is_enabled' => false]);

        $this->post('/api/tenant/profile', [
            'advance_payment_percent' => 40,
        ])->assertStatus(422);

        $this->getJson('/api/bills/shared/'.$token)
            ->assertOk()
            ->assertJsonPath('show_advance_payment', false)
            ->assertJsonPath('tenant.advance_payment_percent', null);
    }

    public function test_every_business_type_can_show_or_hide_print_extras_and_starts_hidden(): void
    {
        $keys = ['advance_payment', 'bill_signatures', 'bank_details'];

        foreach (BusinessTypes::all() as $type) {
            foreach ($keys as $key) {
                $this->assertContains($key, BusinessTypes::featuresForType($type), $type.' '.$key);
                $this->assertContains($key, BusinessTypes::optionalFeatures($type), $type.' '.$key);
                $this->assertNotContains($key, BusinessTypes::defaults($type), $type.' '.$key);
            }
        }
    }

    public function test_super_admin_can_show_or_hide_print_extras_for_a_non_wholesale_tenant(): void
    {
        $this->seed(\Database\Seeders\FeatureSeeder::class);
        $superAdmin = User::factory()->create(['tenant_id' => null, 'role' => 'super_admin', 'status' => 'active']);
        Sanctum::actingAs($superAdmin);

        $tenantId = $this->postJson('/api/super-admin/tenants', [
            'business_name' => 'A/C Print '.uniqid(),
            'business_type' => BusinessTypes::AC_SERVICE,
            'owner_name' => 'Shop Owner',
            'owner_phone' => '0771002004',
            'owner_email' => fake()->unique()->safeEmail(),
            'password' => 'password123',
            'payment_plan' => 'monthly',
            'plan_amount' => 15000,
        ])->assertCreated()->json('id');

        $features = $this->getJson('/api/super-admin/tenants/'.$tenantId.'/features')->assertOk();
        $this->assertContains('advance_payment', $features->json('optional'));
        $this->assertContains('bill_signatures', $features->json('optional'));
        $this->assertContains('bank_details', $features->json('optional'));
        $this->assertFalse(collect($features->json('enabled'))->contains('advance_payment'));
        $this->assertFalse(collect($features->json('enabled'))->contains('bill_signatures'));
        $this->assertFalse(collect($features->json('enabled'))->contains('bank_details'));

        $plan = collect($features->json('available'))->mapWithKeys(
            fn (array $feature) => [$feature['key'] => in_array($feature['key'], $features->json('enabled'), true)]
        )->all();
        $plan['advance_payment'] = true;
        $plan['bill_signatures'] = true;
        $plan['bank_details'] = true;

        $this->putJson('/api/super-admin/tenants/'.$tenantId.'/features', ['features' => $plan])
            ->assertOk()
            ->assertJsonFragment(['advance_payment'])
            ->assertJsonFragment(['bill_signatures'])
            ->assertJsonFragment(['bank_details']);

        $plan['advance_payment'] = false;
        $plan['bill_signatures'] = false;
        $plan['bank_details'] = false;

        $hidden = $this->putJson('/api/super-admin/tenants/'.$tenantId.'/features', ['features' => $plan])->assertOk();
        $this->assertFalse(collect($hidden->json('enabled'))->contains('advance_payment'));
        $this->assertFalse(collect($hidden->json('enabled'))->contains('bill_signatures'));
        $this->assertFalse(collect($hidden->json('enabled'))->contains('bank_details'));
    }
}
