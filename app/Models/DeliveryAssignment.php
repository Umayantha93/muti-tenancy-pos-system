<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'delivery_lorry_id', 'cargo_note', 'actual_km', 'batta', 'company_pays_batta', 'advance',
    'fuel_litres', 'fuel_price', 'fuel_amount', 'fuel_is_lump', 'company_pays_fuel',
    'hours_worked', 'ot_hourly_rate', 'toll', 'other_cost', 'other_label',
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

    public function cost(): float
    {
        $people = (float) $this->crew->sum(fn (DeliveryCrew $member) => $member->tripCharge((float) $this->actual_km));
        $batta = $this->company_pays_batta ? 0 : (float) $this->batta;
        $fuel = $this->company_pays_fuel ? 0 : (float) $this->fuel_amount;

        return round($people + $batta + $fuel + (float) $this->toll + (float) $this->other_cost, 2);
    }

    public function otHours(): float
    {
        return round(max(0, (float) $this->hours_worked - 9), 2);
    }

    public function otPay(): float
    {
        return round($this->otHours() * (float) $this->ot_hourly_rate, 2);
    }
}
