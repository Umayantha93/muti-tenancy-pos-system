<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['description', 'pieces', 'weight_ton'])]
class DeliveryCargo extends Model
{
    protected $table = 'delivery_cargo';
    protected function casts(): array
    {
        return [
            'pieces' => 'integer',
            'weight_ton' => 'decimal:2',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(DeliveryOrder::class, 'delivery_order_id');
    }
}
