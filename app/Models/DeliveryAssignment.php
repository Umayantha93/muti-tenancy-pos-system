<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

#[Fillable([
    'delivery_lorry_id', 'cargo_note', 'actual_km', 'batta', 'company_pays_batta', 'advance',
    'fuel_litres', 'fuel_price', 'fuel_amount', 'fuel_is_lump', 'company_pays_fuel',
    'hours_worked', 'ot_hourly_rate', 'toll', 'other_cost', 'other_label',
    'started_at', 'stopped_at', 'start_meter', 'end_meter', 'night_shift', 'night_shift_pay',
    'custom_expenses',
    'bill_night_shift', 'bill_night_shift_note', 'bill_driver_pay', 'bill_driver_pay_note',
    'bill_labor', 'bill_labor_note', 'bill_ot', 'bill_ot_note', 'bill_other', 'bill_other_note',
    'bill_other_items',
])]
class DeliveryAssignment extends Model
{
    protected function casts(): array
    {
        return [
            'fuel_litres' => 'decimal:2',
            'fuel_price' => 'decimal:2',
            'fuel_amount' => 'decimal:2',
            'fuel_is_lump' => 'boolean',
            'actual_km' => 'decimal:1',
            'batta' => 'decimal:2',
            'company_pays_batta' => 'boolean',
            'advance' => 'decimal:2',
            'company_pays_fuel' => 'boolean',
            'hours_worked' => 'decimal:2',
            'ot_hourly_rate' => 'decimal:2',
            'toll' => 'decimal:2',
            'other_cost' => 'decimal:2',
            'started_at' => 'datetime',
            'stopped_at' => 'datetime',
            'start_meter' => 'decimal:1',
            'end_meter' => 'decimal:1',
            'night_shift' => 'boolean',
            'night_shift_pay' => 'decimal:2',
            'custom_expenses' => 'array',
            'bill_night_shift' => 'decimal:2',
            'bill_driver_pay' => 'decimal:2',
            'bill_labor' => 'decimal:2',
            'bill_ot' => 'decimal:2',
            'bill_other' => 'decimal:2',
            'bill_other_items' => 'array',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(DeliveryOrder::class, 'delivery_order_id');
    }

    public function lorry(): BelongsTo
    {
        return $this->belongsTo(DeliveryLorry::class, 'delivery_lorry_id');
    }

    public function crew(): HasMany
    {
        return $this->hasMany(DeliveryCrew::class);
    }

    public function started(): bool
    {
        return $this->started_at !== null;
    }

    public function stopped(): bool
    {
        return $this->stopped_at !== null;
    }

    public function mileage(): float
    {
        if ($this->start_meter !== null && $this->end_meter !== null) {
            return round(max(0, (float) $this->end_meter - (float) $this->start_meter), 1);
        }

        return round((float) $this->actual_km, 1);
    }

    public function clockHours(): float
    {
        if (! $this->started_at || ! $this->stopped_at) {
            return round((float) $this->hours_worked, 2);
        }

        $start = $this->started_at instanceof Carbon ? $this->started_at : Carbon::parse($this->started_at);
        $stop = $this->stopped_at instanceof Carbon ? $this->stopped_at : Carbon::parse($this->stopped_at);

        return round(max(0, $start->diffInMinutes($stop) / 60), 2);
    }

    public function spansNight(): bool
    {
        if (! $this->started_at || ! $this->stopped_at) {
            return (bool) $this->night_shift;
        }

        $start = $this->started_at instanceof Carbon ? $this->started_at : Carbon::parse($this->started_at);
        $stop = $this->stopped_at instanceof Carbon ? $this->stopped_at : Carbon::parse($this->stopped_at);

        return $start->toDateString() !== $stop->toDateString();
    }

    public function customExpenseTotal(): float
    {
        return round((float) collect($this->custom_expenses ?? [])->sum(fn ($row) => (float) ($row['amount'] ?? 0)), 2);
    }

    /**
     * @return list<array{description: string, amount: float}>
     */
    public function billOtherItems(): array
    {
        $items = collect($this->bill_other_items ?? [])
            ->map(fn ($row) => [
                'description' => (string) ($row['description'] ?? ''),
                'amount' => round((float) ($row['amount'] ?? 0), 2),
            ])
            ->filter(fn ($row) => $row['description'] !== '' || $row['amount'] > 0)
            ->values();

        if ($items->isEmpty() && ((float) $this->bill_other > 0 || filled($this->bill_other_note))) {
            return [[
                'description' => (string) ($this->bill_other_note ?: 'Other'),
                'amount' => round((float) $this->bill_other, 2),
            ]];
        }

        return $items->all();
    }

    public function billOtherTotal(): float
    {
        $items = $this->billOtherItems();
        if ($items !== []) {
            return round((float) collect($items)->sum('amount'), 2);
        }

        return round((float) $this->bill_other, 2);
    }

    public function billTotal(): float
    {
        return round(
            (float) $this->bill_night_shift
            + (float) $this->bill_driver_pay
            + (float) $this->bill_labor
            + (float) $this->bill_ot
            + $this->billOtherTotal(),
            2
        );
    }

    public function cost(): float
    {
        $people = (float) $this->crew->sum(fn (DeliveryCrew $member) => $member->tripCharge((float) $this->actual_km));
        $batta = $this->company_pays_batta ? 0 : (float) $this->batta;
        $fuel = $this->company_pays_fuel ? 0 : (float) $this->fuel_amount;

        return round(
            $people
            + $batta
            + $fuel
            + (float) $this->toll
            + (float) $this->other_cost
            + (float) $this->night_shift_pay
            + $this->otPay()
            + $this->customExpenseTotal(),
            2
        );
    }

    public function otHours(): float
    {
        $hours = $this->hours_worked !== null ? (float) $this->hours_worked : $this->clockHours();

        return round(max(0, $hours - 9), 2);
    }

    public function otPay(): float
    {
        return round($this->otHours() * (float) $this->ot_hourly_rate, 2);
    }

    public function applyStop(Carbon $stoppedAt, float $endMeter): void
    {
        $this->stopped_at = $stoppedAt;
        $this->end_meter = $endMeter;
        $this->actual_km = $this->mileage();
        $this->hours_worked = $this->clockHours();
        $this->night_shift = $this->spansNight();
        $this->save();
    }
}
