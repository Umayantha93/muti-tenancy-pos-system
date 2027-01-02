<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['employee_id', 'role', 'charge', 'charge_per_km'])]
class DeliveryCrew extends Model
{
    protected function casts(): array
    {
        return [
            'charge' => 'decimal:2',
            'charge_per_km' => 'decimal:2',
        ];
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(DeliveryAssignment::class, 'delivery_assignment_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function tripCharge(float $km): float
    {
        if ((float) $this->charge > 0) {
            return round((float) $this->charge, 2);
        }
        if ($this->role === 'driver' && (float) $this->charge_per_km > 0) {
            return round($km * (float) $this->charge_per_km, 2);
        }

        return round((float) $this->charge, 2);
    }
}
