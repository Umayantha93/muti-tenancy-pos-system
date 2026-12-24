<?php

namespace App\Models;

use App\Services\Commission\CommissionSchemes;
use App\Support\BusinessTypes;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'business_name',
    'business_type',
    'commission_type',
    'owner_name',
    'owner_phone',
    'owner_phones',
    'owner_email',
    'contact_email',
    'contact_phone',
    'contact_phones',
    'address',
    'tin',
    'vat_registered',
    'sscl_registered',
    'vat_rate',
    'sscl_rate',
    'status',
    'demo_ends_at',
    'dual_financial_view_enabled',
    'inventory_cost_method',
    'plan',
    'payment_plan',
    'plan_amount',
    'show_overdue_fee_banner',
    'setup_fee_amount',
    'logo',
    'bill_prefix',
    'bill_sequence',
    'bill_number_locked_at',
    'half_view',
    'advance_payment_percent',
    'bank_name',
    'bank_branch',
    'bank_account_name',
    'bank_account_number',
    'show_bill_signatures',
    'show_advance_payment',
    'show_bank_details',
])]
class Tenant extends Model
{
    use SoftDeletes;

    protected $appends = ['logo_url', 'payment_due_soon', 'payment_due_kind', 'payment_due_year', 'payment_due_month', 'demo_days_left', 'is_demo', 'bill_number_locked', 'next_bill_number', 'commission_rules'];

    protected $hidden = ['dual_financial_view_enabled', 'show_overdue_fee_banner'];

    private ?array $feeReminderMemo = null;

    protected function casts(): array
    {
        return [
            'contact_phones' => 'array',
            'owner_phones' => 'array',
            'plan_amount' => 'decimal:2',
            'show_overdue_fee_banner' => 'boolean',
            'setup_fee_amount' => 'decimal:2',
            'dual_financial_view_enabled' => 'boolean',
            'vat_registered' => 'boolean',
            'sscl_registered' => 'boolean',
            'vat_rate' => 'decimal:2',
            'sscl_rate' => 'decimal:2',
            'demo_ends_at' => 'datetime',
            'bill_number_locked_at' => 'datetime',
            'half_view' => 'boolean',
            'bill_sequence' => 'integer',
            'advance_payment_percent' => 'decimal:2',
            'show_bill_signatures' => 'boolean',
            'show_advance_payment' => 'boolean',
            'show_bank_details' => 'boolean',
        ];
    }

    public function expireDemoIfNeeded(): bool
    {
        if ($this->status !== 'active' || ! $this->demo_ends_at || $this->demo_ends_at->isFuture()) {
            return false;
        }

        $this->update(['status' => 'inactive']);
        $this->users()->each(fn (User $user) => $user->tokens()->delete());

        return true;
    }

    protected function isDemo(): Attribute
    {
        return Attribute::get(fn () => $this->demo_ends_at !== null);
    }

    protected function demoDaysLeft(): Attribute
    {
        return Attribute::get(function () {
            if (! $this->demo_ends_at || $this->status !== 'active') {
                return null;
            }

            return (int) now()->startOfDay()->diffInDays($this->demo_ends_at->copy()->endOfDay(), false);
        });
    }

    public function secondaryUser(): ?User
    {
        return $this->users()->where('is_secondary_view', true)->first();
    }

    protected static function booted(): void
    {
        static::created(function (Tenant $tenant): void {
            Branch::ensureDefault($tenant);
            if ($tenant->business_type === BusinessTypes::GARAGE) {
                Supplier::ensureWalkInFor((int) $tenant->id);
            }
            if ($tenant->business_type === BusinessTypes::DELIVERY) {
                \App\Models\DeliveryRateBand::seedDefaultsFor((int) $tenant->id);
            }
        });
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function partners(): HasMany
    {
        return $this->hasMany(TenantPartner::class);
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    public function features(): BelongsToMany
    {
        return $this->belongsToMany(Feature::class, 'tenant_features')->withPivot('is_enabled')->withTimestamps();
    }

    public function feePayments(): HasMany
    {
        return $this->hasMany(TenantFeePayment::class);
    }

    public function setupFeePayments(): HasMany
    {
        return $this->hasMany(TenantSetupFeePayment::class);
    }

    public function withSetupFeeTotals(): static
    {
        $total = round((float) ($this->setup_fee_amount ?? 0), 2);
        $paid = round((float) ($this->setup_fee_payments_sum_amount ?? $this->setupFeePayments()->sum('amount')), 2);
        $balance = round(max(0, $total - $paid), 2);
        $this->setAttribute('setup_fee_paid', $paid);
        $this->setAttribute('setup_fee_balance', $balance);
        $this->setAttribute('setup_fee_settled', $total > 0 && $balance <= 0);

        return $this;
    }

    protected function commissionRules(): Attribute
    {
        return Attribute::get(fn () => CommissionSchemes::rulesFor($this));
    }

    protected function logoUrl(): Attribute
    {
        return Attribute::get(fn () => $this->logo ? 'storage/'.$this->logo : null);
    }

    protected function billNumberLocked(): Attribute
    {
        return Attribute::get(fn () => $this->bill_number_locked_at !== null);
    }

    protected function nextBillNumber(): Attribute
    {
        return Attribute::get(function () {
            $prefix = $this->normalizedBillPrefix();
            if ($prefix === null) {
                return null;
            }

            return $this->formatBillNumber($prefix, ((int) $this->bill_sequence) + 1);
        });
    }

    public function usesLockedBillNumbers(): bool
    {
        return $this->bill_number_locked_at !== null && $this->normalizedBillPrefix() !== null;
    }

    public function normalizedBillPrefix(): ?string
    {
        $prefix = strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string) $this->bill_prefix) ?? '');

        return $prefix !== '' ? substr($prefix, 0, 12) : null;
    }

    public function formatBillNumber(string $prefix, int $sequence): string
    {
        $shop = str_pad((string) max(1, (int) $this->id), 2, '0', STR_PAD_LEFT);

        return $prefix.'-'.$shop.'-'.str_pad((string) max(1, $sequence), 4, '0', STR_PAD_LEFT);
    }

    /**
     * Atomically claim the next short bill number for this tenant.
     */
    public function claimNextBillNumber(): ?string
    {
        if (! $this->usesLockedBillNumbers()) {
            return null;
        }

        return \Illuminate\Support\Facades\DB::transaction(function () {
            $tenant = static::query()->whereKey($this->id)->lockForUpdate()->first();
            if (! $tenant || ! $tenant->usesLockedBillNumbers()) {
                return null;
            }
            $prefix = $tenant->normalizedBillPrefix();
            if ($prefix === null) {
                return null;
            }
            $next = ((int) $tenant->bill_sequence) + 1;
            $tenant->update(['bill_sequence' => $next]);
            $this->bill_sequence = $next;

            return $tenant->formatBillNumber($prefix, $next);
        });
    }

    protected function paymentDueSoon(): Attribute
    {
        return Attribute::get(fn () => $this->feeReminder()['show']);
    }

    protected function paymentDueKind(): Attribute
    {
        return Attribute::get(fn () => $this->feeReminder()['kind']);
    }

    protected function paymentDueYear(): Attribute
    {
        return Attribute::get(fn () => $this->feeReminder()['year']);
    }

    protected function paymentDueMonth(): Attribute
    {
        return Attribute::get(fn () => $this->feeReminder()['month']);
    }

    /**
     * Last month's unpaid fee stays on the banner until it is marked paid.
     * The month-end reminder only appears in the last five days once that fee is settled.
     *
     * @return array{show: bool, kind: ?string, year: ?int, month: ?int}
     */
    public function feeReminder(): array
    {
        if ($this->feeReminderMemo !== null) {
            return $this->feeReminderMemo;
        }

        $empty = ['show' => false, 'kind' => null, 'year' => null, 'month' => null];
        if ($this->payment_plan !== 'monthly' || $this->plan_amount === null) {
            return $this->feeReminderMemo = $empty;
        }

        $now = now();
        $inWindow = $now->day > ($now->daysInMonth - 5);
        $previous = $now->copy()->subMonthNoOverflow();
        $started = $this->created_at?->copy()->startOfMonth();
        $previousApplies = $started === null || $previous->copy()->startOfMonth()->greaterThanOrEqualTo($started);

        if (! $inWindow && ! $previousApplies) {
            return $this->feeReminderMemo = $empty;
        }

        $paid = $this->feePayments()
            ->where(function ($query) use ($inWindow, $previousApplies, $now, $previous) {
                if ($inWindow) {
                    $query->orWhere(fn ($inner) => $inner->where('year', $now->year)->where('month', $now->month));
                }
                if ($previousApplies) {
                    $query->orWhere(fn ($inner) => $inner->where('year', $previous->year)->where('month', $previous->month));
                }
            })
            ->get(['year', 'month']);

        $isPaid = function (int $year, int $month) use ($paid): bool {
            return $paid->contains(fn ($payment) => (int) $payment->year === $year && (int) $payment->month === $month);
        };

        if ($previousApplies && ! $isPaid((int) $previous->year, (int) $previous->month)) {
            return $this->feeReminderMemo = [
                'show' => true,
                'kind' => 'overdue',
                'year' => (int) $previous->year,
                'month' => (int) $previous->month,
            ];
        }

        if ($inWindow && ! $isPaid((int) $now->year, (int) $now->month)) {
            return $this->feeReminderMemo = [
                'show' => true,
                'kind' => 'month_end',
                'year' => (int) $now->year,
                'month' => (int) $now->month,
            ];
        }

        return $this->feeReminderMemo = $empty;
    }
}
