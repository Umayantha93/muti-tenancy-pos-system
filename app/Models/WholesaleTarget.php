<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['sales_ref_id', 'area', 'kind', 'starts_on', 'ends_on', 'amount'])]
class WholesaleTarget extends Model
{
    use BelongsToTenant;

    public const KIND_SALE = 'sale';

    public const KIND_PDC = 'pdc';

    protected function casts(): array
    {
        return [
            'starts_on' => 'date:Y-m-d',
            'ends_on' => 'date:Y-m-d',
            'amount' => 'decimal:2',
        ];
    }

    public function salesRef(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sales_ref_id');
    }
}
