<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\Customer;
use App\Models\Feature;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ServiceReminderFiftyDayTest extends TestCase
{
    public function test_command_sends_sms_exactly_fifty_days_after_a_service_job(): void
    {
        $this->configureSms();
        $bill = $this->serviceBill(now()->subDays(50)->toDateString());

        $this->artisan('service-reminders:send')->assertSuccessful();

        Http::assertSentCount(1);
        $this->assertNotNull($bill->fresh()->service_reminder_sent_at);
    }

    public function test_command_does_not_send_before_day_fifty(): void
    {
        $this->configureSms();
        $bill = $this->serviceBill(now()->subDays(49)->toDateString());

        $this->artisan('service-reminders:send')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertNull($bill->fresh()->service_reminder_sent_at);
    }

    public function test_command_sends_the_next_day_when_day_fifty_was_missed(): void
    {
        $this->configureSms();
        $bill = $this->serviceBill(now()->subDays(51)->toDateString());

        $this->artisan('service-reminders:send')->assertSuccessful();

        Http::assertSentCount(1);
        $this->assertNotNull($bill->fresh()->service_reminder_sent_at);
    }

    public function test_command_skips_repair_and_combined_jobs(): void
    {
        $this->configureSms();
        $user = $this->garageUser(['service_reminders', 'bill_sms', 'admit_vehicle', 'admit_service', 'admit_repair']);
        $repair = $this->serviceBill(now()->subDays(50)->toDateString(), 'repair', '0773000011', user: $user);
        $combined = $this->serviceBill(now()->subDays(50)->toDateString(), 'both', '0773000012', user: $user);

        $this->artisan('service-reminders:send')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertNull($repair->fresh()->service_reminder_sent_at);
        $this->assertNull($combined->fresh()->service_reminder_sent_at);
    }

    public function test_command_skips_tenants_without_the_feature(): void
    {
        $this->configureSms();
        $bill = $this->serviceBill(now()->subDays(50)->toDateString(), features: ['bill_sms', 'admit_vehicle', 'admit_service']);

        $this->artisan('service-reminders:send')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertNull($bill->fresh()->service_reminder_sent_at);
    }

    public function test_command_does_not_send_twice(): void
    {
        $this->configureSms();
        $bill = $this->serviceBill(now()->subDays(50)->toDateString());
        $bill->update(['service_reminder_sent_at' => now()->subDay()]);

        $this->artisan('service-reminders:send')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_command_skips_opted_out_customers(): void
    {
        $this->configureSms();
        $bill = $this->serviceBill(now()->subDays(50)->toDateString());
        Customer::query()->find($bill->customer_id)->update(['sms_opt_in' => false]);

        $this->artisan('service-reminders:send')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertNull($bill->fresh()->service_reminder_sent_at);
    }

    public function test_command_skips_a_vehicle_that_already_came_back_for_service(): void
    {
        $this->configureSms();
        $older = $this->serviceBill(now()->subDays(50)->toDateString());
        $newer = $this->postJson('/api/bills', [
            'number_plate' => $older->vehicle->number_plate,
            'customer_name' => 'Kamal',
            'customer_phone' => '0773000003',
            'job_kind' => 'service',
        ])->assertCreated()->json();

        $this->artisan('service-reminders:send')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertNull($older->fresh()->service_reminder_sent_at);
        $this->assertNull(Bill::query()->find($newer['id'])->service_reminder_sent_at);
    }

    private function configureSms(): void
    {
        config([
            'services.notify_lk.user_id' => '1',
            'services.notify_lk.api_key' => 'test-key',
            'services.notify_lk.sender_id' => 'TestSender',
            'services.notify_lk.endpoint' => 'https://app.notify.lk/api/v1/send',
        ]);
        Http::fake(['https://app.notify.lk/api/v1/send' => Http::response(['status' => 'success'], 200)]);

        Bill::withoutGlobalScopes()
            ->where('job_kind', Bill::JOB_KIND_SERVICE)
            ->whereNull('service_reminder_sent_at')
            ->update(['service_reminder_sent_at' => now()]);
    }

    /**
     * @param  list<string>|null  $features
     */
    private function serviceBill(string $admissionDate, string $jobKind = 'service', string $phone = '0773000003', ?array $features = null, ?User $user = null): Bill
    {
        $user ??= $this->garageUser($features ?? ['service_reminders', 'bill_sms', 'admit_vehicle', 'admit_service', 'admit_repair']);
        Sanctum::actingAs($user);

        $created = $this->postJson('/api/bills', [
            'number_plate' => 'CAC-'.fake()->unique()->numerify('####'),
            'customer_name' => 'Kamal',
            'customer_phone' => $phone,
            'job_kind' => $jobKind === 'both' ? 'service' : $jobKind,
        ])->assertCreated()->json();

        $bill = Bill::query()->with('vehicle')->findOrFail($created['id']);
        $bill->update([
            'admission_date' => $admissionDate,
            'job_kind' => $jobKind,
        ]);

        return $bill->fresh(['vehicle', 'customer', 'tenant']);
    }

    /**
     * @param  list<string>  $extraFeatures
     */
    private function garageUser(array $extraFeatures = []): User
    {
        $keys = [
            'admit_vehicle', 'customers', 'billing', 'payroll', 'balance_sheet',
            'parts_inventory', 'employees_management', 'attendance', 'reports',
            ...$extraFeatures,
        ];
        $features = collect($keys)->unique()->map(
            fn (string $key) => Feature::firstOrCreate(['key' => $key], ['name' => str($key)->headline(), 'group' => 'Other', 'sort_order' => 0])
        );
        $tenant = Tenant::create([
            'business_name' => fake()->company(), 'business_type' => 'garage', 'owner_name' => fake()->name(),
            'owner_phone' => '0771234567', 'owner_email' => fake()->unique()->safeEmail(), 'status' => 'active',
        ]);
        $tenant->features()->sync($features->mapWithKeys(fn (Feature $feature) => [$feature->id => ['is_enabled' => true]]));

        return User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'business_owner', 'status' => 'active']);
    }
}
