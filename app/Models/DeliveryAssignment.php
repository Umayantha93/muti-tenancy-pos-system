<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'delivery_lorry_id', 'cargo_note', 'fuel_litres', 'fuel_price',
    'fuel_amount', 'fuel_is_lump', 'toll', 'other_cost', 'other_label',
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
        $people = (float) $this->crew->sum(fn (DeliveryCrew $member) => (float) $member->charge);

        return round($people + (float) $this->fuel_amount + (float) $this->toll + (float) $this->other_cost, 2);
    }
}
