<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delivery_lorries', function (Blueprint $table) {
            $table->decimal('rate_per_km', 12, 2)->default(0)->after('km_per_litre');
        });

        Schema::table('delivery_assignments', function (Blueprint $table) {
            $table->decimal('actual_km', 8, 1)->default(0)->after('cargo_note');
            $table->decimal('batta', 12, 2)->default(0)->after('actual_km');
            $table->boolean('company_pays_batta')->default(false)->after('batta');
            $table->decimal('advance', 12, 2)->default(0)->after('company_pays_batta');
            $table->boolean('company_pays_fuel')->default(false)->after('fuel_is_lump');
            $table->decimal('hours_worked', 8, 2)->nullable()->after('company_pays_fuel');
            $table->decimal('ot_hourly_rate', 12, 2)->default(0)->after('hours_worked');
        });

        Schema::create('delivery_driver_months', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->decimal('rate_per_km', 12, 2)->default(0);
            $table->timestamps();
            $table->unique(['tenant_id', 'employee_id', 'year', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_driver_months');
        Schema::table('delivery_assignments', function (Blueprint $table) {
            $table->dropColumn([
                'actual_km', 'batta', 'company_pays_batta', 'advance',
                'company_pays_fuel', 'hours_worked', 'ot_hourly_rate',
            ]);
        });
        Schema::table('delivery_lorries', function (Blueprint $table) {
            $table->dropColumn('rate_per_km');
        });
    }
};
