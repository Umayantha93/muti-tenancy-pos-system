<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\StampsBranch;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'plate', 'body', 'capacity_ton', 'km_per_litre', 'status',
    'revenue_license_on', 'insurance_on', 'notes', 'branch_id',
])]
class DeliveryLorry extends Model
{
    use BelongsToTenant, StampsBranch;

    protected $table = 'delivery_lorries';

    public const BODIES = ['box', 'open', 'heavy', 'city'];

    public const STATUSES = ['available', 'maintenance'];

    protected function casts(): array
    {
        return [
            'capacity_ton' => 'decimal:2',
            'km_per_litre' => 'decimal:2',
            'revenue_license_on' => 'date',
            'insurance_on' => 'date',
        ];
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(DeliveryAssignment::class);
    }
}
