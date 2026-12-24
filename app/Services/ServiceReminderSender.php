<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\Tenant;
use App\Support\BusinessTypes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use RuntimeException;

class ServiceReminderSender
{
    public const DAYS_AFTER_SERVICE = 50;

    public function __construct(private NotifyLkSmsService $sms) {}

    public function reminderDueOn(Bill $bill): ?Carbon
    {
        if (! $bill->admission_date) {
            return null;
        }

        return $bill->admission_date->copy()->startOfDay()->addDays(self::DAYS_AFTER_SERVICE);
    }

    public function isDue(Bill $bill, ?Carbon $on = null): bool
    {
        $due = $this->reminderDueOn($bill);
        if (! $due) {
            return false;
        }

        return $due->lte(($on ?? today())->copy()->startOfDay());
    }

    /**
     * @return Builder<Bill>
     */
    public function dueQuery(bool $withoutTenantScope = false): Builder
    {
        $query = $withoutTenantScope ? Bill::withoutGlobalScopes() : Bill::query();

        return $query
            ->where('job_kind', Bill::JOB_KIND_SERVICE)
            ->whereNotNull('admission_date')
            ->whereNotIn('status', ['quotation', 'rejected'])
            ->whereDate('admission_date', '<=', today()->subDays(self::DAYS_AFTER_SERVICE));
    }

    public function hasNewerService(Bill $bill): bool
    {
        if (! $bill->vehicle_id || ! $bill->admission_date) {
            return false;
        }

        return Bill::withoutGlobalScopes()
            ->where('tenant_id', $bill->tenant_id)
            ->where('vehicle_id', $bill->vehicle_id)
            ->where('job_kind', Bill::JOB_KIND_SERVICE)
            ->where('id', '!=', $bill->id)
            ->whereNotIn('status', ['quotation', 'rejected'])
            ->where(function (Builder $query) use ($bill): void {
                $query->whereDate('admission_date', '>', $bill->admission_date->toDateString())
                    ->orWhere(function (Builder $sameDay) use ($bill): void {
                        $sameDay->whereDate('admission_date', $bill->admission_date->toDateString())
                            ->where('id', '>', $bill->id);
                    });
            })
            ->exists();
    }

    public function tenantCanSend(?Tenant $tenant): bool
    {
        if (! $tenant instanceof Tenant) {
            return false;
        }
        if ((string) $tenant->business_type !== BusinessTypes::GARAGE) {
            return false;
        }

        $features = $tenant->relationLoaded('features')
            ? $tenant->features
            : $tenant->features()->get();

        $hasReminders = $features->contains(
            fn ($feature) => $feature->key === 'service_reminders' && (bool) $feature->pivot->is_enabled
        );
        $hasSms = $features->contains(
            fn ($feature) => $feature->key === 'bill_sms' && (bool) $feature->pivot->is_enabled
        );

        return $hasReminders && $hasSms;
    }

    public function message(Bill $bill): string
    {
        $business = $bill->tenant?->business_name ?: 'us';
        $name = trim((string) $bill->customer?->name);
        $who = $name !== '' && $name !== 'Walk-in' ? $name : 'Customer';
        $plate = $bill->vehicle?->number_plate;
        $when = $bill->admission_date?->format('d M Y');
        $detail = $plate ? " for {$plate}" : '';
        $on = $when ? " on {$when}" : '';

        return "{$business}: {$who}, it has been 50 days since the service{$detail}{$on}. Please book your next service with us.";
    }

    public function whatsappUrl(string $phone, string $message): ?string
    {
        try {
            return 'https://wa.me/'.$this->sms->normalizePhone($phone).'?text='.rawurlencode($message);
        } catch (RuntimeException) {
            return null;
        }
    }

    /**
     * @throws RuntimeException
     */
    public function sendSms(Bill $bill): void
    {
        $bill->loadMissing(['customer', 'tenant', 'vehicle']);
        $phone = $bill->customer?->phone;
        if (! filled($phone)) {
            throw new RuntimeException('This bill has no customer phone number.');
        }
        if ($bill->customer && $bill->customer->sms_opt_in === false) {
            throw new RuntimeException('This customer has opted out of SMS.');
        }

        $this->sms->send($phone, $this->message($bill));
        $bill->update(['service_reminder_sent_at' => now()]);
    }

    public function markSent(Bill $bill): void
    {
        $bill->update(['service_reminder_sent_at' => now()]);
    }
}
