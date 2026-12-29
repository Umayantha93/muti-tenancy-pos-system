<?php

use App\Support\BusinessTypes;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('employees')) {
            Schema::table('employees', function (Blueprint $table) {
                if (! Schema::hasColumn('employees', 'address')) {
                    $table->string('address')->nullable()->after('phone');
                }
                if (! Schema::hasColumn('employees', 'license_copy')) {
                    $table->string('license_copy')->nullable()->after('address');
                }
            });

            Schema::table('employees', function (Blueprint $table) {
                $table->string('nic')->nullable()->change();
            });
        }

        $featureIds = DB::table('features')->whereIn('key', ['attendance', 'payroll'])->pluck('id');
        $tenantIds = DB::table('tenants')->where('business_type', BusinessTypes::DELIVERY)->pluck('id');
        if ($featureIds->isNotEmpty() && $tenantIds->isNotEmpty()) {
            DB::table('tenant_features')
                ->whereIn('tenant_id', $tenantIds)
                ->whereIn('feature_id', $featureIds)
                ->update(['is_enabled' => false]);
        }

        if ($tenantIds->isNotEmpty() && Schema::hasTable('employees')) {
            DB::table('employees')->whereIn('tenant_id', $tenantIds)->update(['base_salary' => 0]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('employees')) {
            Schema::table('employees', function (Blueprint $table) {
                if (Schema::hasColumn('employees', 'license_copy')) {
                    $table->dropColumn('license_copy');
                }
                if (Schema::hasColumn('employees', 'address')) {
                    $table->dropColumn('address');
                }
            });
        }
    }
};
