<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['employee_id', 'year', 'month', 'rate_per_km'])]
class DeliveryDriverMonth extends Model
{
    use BelongsToTenant;

    protected $table = 'delivery_driver_months';

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'month' => 'integer',
            'rate_per_km' => 'decimal:2',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
