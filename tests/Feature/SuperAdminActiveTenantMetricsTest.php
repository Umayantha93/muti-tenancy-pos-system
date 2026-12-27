<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\TenantFeePayment;
use App\Models\TenantSetupFeePayment;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperAdminActiveTenantMetricsTest extends TestCase
{
    public function test_dashboard_counts_only_active_tenants_and_their_users(): void
    {
        $admin = User::factory()->create(['tenant_id' => null, 'role' => 'super_admin', 'status' => 'active']);
        Sanctum::actingAs($admin);

        $before = $this->getJson('/api/super-admin/dashboard')->assertOk()->json();

        $active = $this->tenant('Active Count Garage', 'active');
        $inactive = $this->tenant('Inactive Count Garage', 'inactive');
        User::factory()->create(['tenant_id' => $active->id, 'role' => 'admin', 'status' => 'active']);
        User::factory()->create(['tenant_id' => $inactive->id, 'role' => 'admin', 'status' => 'active']);

        $after = $this->getJson('/api/super-admin/dashboard')->assertOk()->json();

        $this->assertSame($before['active_tenants'] + 1, $after['active_tenants']);
        $this->assertSame($after['active_tenants'], $after['total_tenants']);
        $this->assertSame($before['inactive_tenants'] + 1, $after['inactive_tenants']);
        $this->assertSame($before['total_users'] + 1, $after['total_users']);
    }

    public function test_income_excludes_inactive_and_removed_tenants(): void
    {
        $admin = User::factory()->create(['tenant_id' => null, 'role' => 'super_admin', 'status' => 'active']);
        Sanctum::actingAs($admin);

        $active = $this->tenant('Active Income Garage', 'active', 15000, 20000);
        $inactive = $this->tenant('Inactive Income Garage', 'inactive', 18000, 25000);
        $removed = $this->tenant('Removed Income Garage', 'active', 12000, 10000);

        TenantFeePayment::create([
            'tenant_id' => $active->id,
            'year' => 2027,
            'month' => 4,
            'amount' => 15000,
            'paid_at' => '2027-04-10',
            'marked_by' => $admin->id,
        ]);
        TenantFeePayment::create([
            'tenant_id' => $inactive->id,
            'year' => 2027,
            'month' => 4,
            'amount' => 18000,
            'paid_at' => '2027-04-11',
            'marked_by' => $admin->id,
        ]);
        TenantFeePayment::create([
            'tenant_id' => $removed->id,
            'year' => 2027,
            'month' => 4,
            'amount' => 12000,
            'paid_at' => '2027-04-12',
            'marked_by' => $admin->id,
        ]);
        TenantSetupFeePayment::create([
            'tenant_id' => $active->id,
            'amount' => 5000,
            'paid_at' => '2027-04-08',
            'marked_by' => $admin->id,
        ]);
        TenantSetupFeePayment::create([
            'tenant_id' => $inactive->id,
            'amount' => 7000,
            'paid_at' => '2027-04-09',
            'marked_by' => $admin->id,
        ]);
        $removed->delete();

        $report = $this->getJson('/api/super-admin/income?year=2027&month=4')->assertOk()->json();
        $tenantIds = collect($report['payments'])->pluck('tenant_id');
        $payingIds = collect($report['tenants'])->pluck('tenant_id');

        $this->assertTrue($tenantIds->contains($active->id));
        $this->assertFalse($tenantIds->contains($inactive->id));
        $this->assertFalse($tenantIds->contains($removed->id));
        $this->assertTrue($payingIds->contains($active->id));
        $this->assertFalse($payingIds->contains($inactive->id));
        $this->assertFalse($payingIds->contains($removed->id));
        $this->assertEquals(20000.0, round((float) collect($report['payments'])->where('tenant_id', $active->id)->sum('amount'), 2));
        $this->assertFalse(collect($report['outstanding'])->pluck('tenant_id')->contains($inactive->id));
        $this->assertFalse(collect($report['setup_outstanding'])->pluck('tenant_id')->contains($inactive->id));

        $active->update(['status' => 'inactive']);

        $afterDeactivate = $this->getJson('/api/super-admin/income?year=2027&month=4')->assertOk()->json();
        $this->assertFalse(collect($afterDeactivate['payments'])->pluck('tenant_id')->contains($active->id));
        $this->assertFalse(collect($afterDeactivate['tenants'])->pluck('tenant_id')->contains($active->id));
    }

    private function tenant(string $name, string $status, float $planAmount = 15000, ?float $setupFee = null): Tenant
    {
        return Tenant::create([
            'business_name' => $name,
            'business_type' => 'garage',
            'owner_name' => 'Owner',
            'owner_phone' => '0771234567',
            'owner_email' => fake()->unique()->safeEmail(),
            'status' => $status,
            'payment_plan' => 'monthly',
            'plan_amount' => $planAmount,
            'setup_fee_amount' => $setupFee,
        ]);
    }
}
