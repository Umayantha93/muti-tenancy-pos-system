<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\User;

class SalesRefTeam
{
    public static function ensure(User $user): Employee
    {
        if ($user->employee_id) {
            $existing = Employee::query()->find($user->employee_id);
            if ($existing) {
                return $existing;
            }
        }

        $employee = Employee::query()->create([
            'name' => $user->name,
            'nic' => 'SR-'.$user->tenant_id.'-'.$user->id,
            'phone' => $user->phone,
            'position' => 'Sales ref',
            'base_salary' => 0,
            'pay_type' => 'monthly',
            'overtime_hourly_rate' => 0,
            'active' => $user->status !== 'inactive',
            'home_branch_id' => $user->home_branch_id ?: Branch::defaultIdFor((int) $user->tenant_id),
        ]);

        $user->forceFill(['employee_id' => $employee->id])->save();

        return $employee;
    }
}
