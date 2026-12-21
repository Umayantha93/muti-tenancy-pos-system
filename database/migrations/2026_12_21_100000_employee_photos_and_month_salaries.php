<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->string('photo')->nullable()->after('position');
        });

        Schema::create('employee_month_salaries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->decimal('amount', 14, 2)->default(0);
            $table->string('status', 20)->default('unpaid');
            $table->date('paid_on')->nullable();
            $table->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('employee_payment_id')->nullable()->constrained('employee_payments')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'employee_id', 'year', 'month'], 'employee_month_salaries_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_month_salaries');

        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn('photo');
        });
    }
};
