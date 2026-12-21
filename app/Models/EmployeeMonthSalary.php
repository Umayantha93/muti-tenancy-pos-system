<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\StampsBranch;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'employee_id',
    'year',
    'month',
    'amount',
    'status',
    'paid_on',
    'paid_by',
    'employee_payment_id',
    'branch_id',
])]
class EmployeeMonthSalary extends Model
{
    use BelongsToTenant, StampsBranch;

    public const STATUS_UNPAID = 'unpaid';

    public const STATUS_PAID = 'paid';

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'paid_on' => 'date',
            'year' => 'integer',
            'month' => 'integer',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(EmployeePayment::class, 'employee_payment_id');
    }
}
