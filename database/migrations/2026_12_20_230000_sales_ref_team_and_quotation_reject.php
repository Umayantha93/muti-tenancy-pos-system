<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bills', function (Blueprint $table) {
            $table->timestamp('rejected_at')->nullable()->after('approved_by');
            $table->foreignId('rejected_by')->nullable()->after('rejected_at')->constrained('users')->nullOnDelete();
            $table->text('rejection_comment')->nullable()->after('rejected_by');
        });

        $refs = DB::table('users')
            ->where('role', 'sales_ref')
            ->whereNull('deleted_at')
            ->get(['id', 'tenant_id', 'name', 'phone', 'employee_id', 'home_branch_id']);

        foreach ($refs as $ref) {
            if ($ref->employee_id) {
                continue;
            }

            $branchId = $ref->home_branch_id ?: DB::table('branches')
                ->where('tenant_id', $ref->tenant_id)
                ->orderByDesc('is_default')
                ->value('id');

            $employeeId = DB::table('employees')->insertGetId([
                'tenant_id' => $ref->tenant_id,
                'home_branch_id' => $branchId,
                'name' => $ref->name,
                'nic' => 'SR-'.$ref->tenant_id.'-'.$ref->id,
                'phone' => $ref->phone,
                'position' => 'Sales ref',
                'base_salary' => 0,
                'pay_type' => 'monthly',
                'overtime_hourly_rate' => 0,
                'active' => 1,
                'epf_enabled' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('users')->where('id', $ref->id)->update(['employee_id' => $employeeId]);
        }
    }

    public function down(): void
    {
        Schema::table('bills', function (Blueprint $table) {
            $table->dropConstrainedForeignId('rejected_by');
            $table->dropColumn(['rejected_at', 'rejection_comment']);
        });
    }
};
