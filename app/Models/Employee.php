<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'name', 'nic', 'phone', 'address', 'license_copy', 'position', 'photo', 'base_salary', 'pay_type', 'daily_rate', 'commission_percent', 'overtime_hourly_rate', 'fingerprint_id',
    'active', 'epf_enabled', 'paid_leave_days_per_year', 'allowances', 'default_shift_id', 'home_branch_id',
])]
class Employee extends Model
{
    use BelongsToTenant;

    protected $appends = ['photo_url', 'license_url'];

    protected static function booted(): void
    {
        static::creating(function (Employee $employee): void {
            if (! $employee->home_branch_id && $employee->tenant_id) {
                $employee->home_branch_id = Branch::defaultIdFor($employee->tenant_id);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'epf_enabled' => 'boolean',
            'base_salary' => 'decimal:2',
            'daily_rate' => 'decimal:2',
            'commission_percent' => 'decimal:2',
            'allowances' => 'array',
        ];
    }

    protected function photoUrl(): Attribute
    {
        return Attribute::get(fn () => $this->photo ? 'storage/'.$this->photo : null);
    }

    protected function licenseUrl(): Attribute
    {
        return Attribute::get(fn () => $this->license_copy ? 'storage/'.$this->license_copy : null);
    }

    public function user(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function homeBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'home_branch_id');
    }

    public function attendance(): HasMany
    {
        return $this->hasMany(Attendance::class);
    }

    public function payrolls(): HasMany
    {
        return $this->hasMany(Payroll::class);
    }

    public function defaultShift(): BelongsTo
    {
        return $this->belongsTo(WorkShift::class, 'default_shift_id');
    }

    public function leaves(): HasMany
    {
        return $this->hasMany(EmployeeLeave::class);
    }

    public function targets(): HasMany
    {
        return $this->hasMany(EmployeeTarget::class);
    }

    public function shiftAssignments(): HasMany
    {
        return $this->hasMany(ShiftAssignment::class);
    }

    public function bills(): BelongsToMany
    {
        return $this->belongsToMany(Bill::class, 'bill_employees')
            ->withPivot(['commission_amount', 'commission_deducted_at', 'employee_payment_id'])
            ->withTimestamps();
    }

    public function monthSalaries(): HasMany
    {
        return $this->hasMany(EmployeeMonthSalary::class);
    }
}
