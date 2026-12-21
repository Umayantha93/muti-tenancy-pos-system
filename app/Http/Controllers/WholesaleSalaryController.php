<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\EmployeeMonthSalary;
use App\Models\EmployeePayment;
use App\Support\BusinessTypes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WholesaleSalaryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->assertWholesale($request);
        [$month, $year] = $this->period($request);

        return response()->json($this->sheet($month, $year));
    }

    public function save(Request $request): JsonResponse
    {
        $this->assertWholesale($request);
        abort_unless($request->user()->role === 'business_owner', 403, 'Only the company can enter monthly salaries.');

        $data = $request->validate([
            'month' => ['required', 'integer', 'min:1', 'max:12'],
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'rows' => ['required', 'array', 'min:1'],
            'rows.*.employee_id' => ['required', 'integer', Rule::exists('employees', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'rows.*.amount' => ['required', 'numeric', 'min:0'],
        ]);

        DB::transaction(function () use ($data) {
            foreach ($data['rows'] as $row) {
                $salary = EmployeeMonthSalary::query()->firstOrNew([
                    'employee_id' => $row['employee_id'],
                    'year' => $data['year'],
                    'month' => $data['month'],
                ]);
                if ($salary->exists && $salary->status === EmployeeMonthSalary::STATUS_PAID) {
                    throw ValidationException::withMessages([
                        'rows' => ['A paid salary cannot be changed.'],
                    ]);
                }
                $salary->fill([
                    'amount' => round((float) $row['amount'], 2),
                    'status' => EmployeeMonthSalary::STATUS_UNPAID,
                ])->save();
            }
        });

        return response()->json($this->sheet((int) $data['month'], (int) $data['year']));
    }

    public function pay(Request $request): JsonResponse
    {
        $this->assertWholesale($request);
        abort_unless($request->user()->role === 'business_owner', 403, 'Only the company can pay monthly salaries.');

        $data = $request->validate([
            'month' => ['required', 'integer', 'min:1', 'max:12'],
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'employee_id' => ['nullable', 'integer', Rule::exists('employees', 'id')->where('tenant_id', $request->user()->tenant_id)],
        ]);

        $query = EmployeeMonthSalary::query()
            ->where('year', $data['year'])
            ->where('month', $data['month'])
            ->where('status', EmployeeMonthSalary::STATUS_UNPAID)
            ->where('amount', '>', 0);
        if (! empty($data['employee_id'])) {
            $query->where('employee_id', $data['employee_id']);
        }

        $rows = $query->get();
        if ($rows->isEmpty()) {
            throw ValidationException::withMessages([
                'month' => ['Save this month\'s salaries before paying them.'],
            ]);
        }

        DB::transaction(function () use ($rows, $request) {
            foreach ($rows as $salary) {
                $payment = EmployeePayment::query()->create([
                    'employee_id' => $salary->employee_id,
                    'kind' => EmployeePayment::KIND_MONTHLY_SALARY,
                    'amount' => $salary->amount,
                    'paid_on' => today()->toDateString(),
                    'created_by' => $request->user()->id,
                ]);
                $salary->update([
                    'status' => EmployeeMonthSalary::STATUS_PAID,
                    'paid_on' => today()->toDateString(),
                    'paid_by' => $request->user()->id,
                    'employee_payment_id' => $payment->id,
                ]);
            }
        });

        return response()->json($this->sheet((int) $data['month'], (int) $data['year']));
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function period(Request $request): array
    {
        $data = $request->validate([
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
        ]);

        return [
            (int) ($data['month'] ?? now()->month),
            (int) ($data['year'] ?? now()->year),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function sheet(int $month, int $year): array
    {
        $saved = EmployeeMonthSalary::query()
            ->where('year', $year)
            ->where('month', $month)
            ->get()
            ->keyBy('employee_id');

        $rows = Employee::query()
            ->where('active', true)
            ->orderBy('name')
            ->get()
            ->map(function (Employee $employee) use ($saved) {
                $record = $saved->get($employee->id);
                $monthly = round((float) $employee->base_salary, 2);

                return [
                    'id' => $record?->id,
                    'employee_id' => $employee->id,
                    'name' => $employee->name,
                    'position' => $employee->position,
                    'photo_url' => $employee->photo_url,
                    'monthly_salary' => $monthly,
                    'amount' => $record ? round((float) $record->amount, 2) : $monthly,
                    'status' => $record?->status ?? EmployeeMonthSalary::STATUS_UNPAID,
                    'paid_on' => $record?->paid_on?->toDateString(),
                    'saved' => (bool) $record,
                ];
            })
            ->values();

        return [
            'month' => $month,
            'year' => $year,
            'rows' => $rows,
            'unpaid_total' => round($rows->where('status', EmployeeMonthSalary::STATUS_UNPAID)->sum('amount'), 2),
            'paid_total' => round($rows->where('status', EmployeeMonthSalary::STATUS_PAID)->sum('amount'), 2),
        ];
    }

    private function assertWholesale(Request $request): void
    {
        $type = BusinessTypes::normalizeLegacy((string) ($request->user()->tenant?->business_type ?? ''));
        abort_unless($type === BusinessTypes::WHOLESALE, 403, 'This is for wholesale companies.');
    }
}
