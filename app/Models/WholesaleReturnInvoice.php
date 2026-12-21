<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\StampsBranch;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'bill_id',
    'customer_id',
    'return_number',
    'kind',
    'notes',
    'total',
    'returned_at',
    'created_by',
    'branch_id',
])]
class WholesaleReturnInvoice extends Model
{
    use BelongsToTenant, StampsBranch;

    public const KIND_DAMAGED = 'damaged';

    public const KIND_UNSOLD = 'unsold';

    protected function casts(): array
    {
        return [
            'returned_at' => 'date:Y-m-d',
            'total' => 'decimal:2',
        ];
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(WholesaleReturnInvoiceItem::class, 'return_invoice_id');
    }
}
