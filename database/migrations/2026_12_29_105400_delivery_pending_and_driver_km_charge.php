<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('delivery_crews') && ! Schema::hasColumn('delivery_crews', 'charge_per_km')) {
            Schema::table('delivery_crews', function (Blueprint $table) {
                $table->decimal('charge_per_km', 12, 2)->default(0)->after('charge');
            });
        }

        if (Schema::hasTable('delivery_orders')) {
            DB::table('delivery_orders')->where('status', 'draft')->update(['status' => 'pending']);
        }

        if (! Schema::hasTable('delivery_crews') || ! Schema::hasTable('delivery_driver_months') || ! Schema::hasTable('delivery_assignments') || ! Schema::hasTable('delivery_orders')) {
            return;
        }

        $rows = DB::table('delivery_crews')
            ->join('delivery_assignments', 'delivery_assignments.id', '=', 'delivery_crews.delivery_assignment_id')
            ->join('delivery_orders', 'delivery_orders.id', '=', 'delivery_assignments.delivery_order_id')
            ->where('delivery_crews.role', 'driver')
            ->where('delivery_crews.charge_per_km', 0)
            ->get([
                'delivery_crews.id',
                'delivery_crews.employee_id',
                'delivery_orders.tenant_id',
                'delivery_orders.scheduled_on',
            ]);

        foreach ($rows as $row) {
            if (! $row->scheduled_on) {
                continue;
            }
            $date = substr((string) $row->scheduled_on, 0, 10);
            $rate = DB::table('delivery_driver_months')
                ->where('tenant_id', $row->tenant_id)
                ->where('employee_id', $row->employee_id)
                ->where('year', (int) substr($date, 0, 4))
                ->where('month', (int) substr($date, 5, 2))
                ->value('rate_per_km');
            if ($rate === null) {
                continue;
            }
            DB::table('delivery_crews')->where('id', $row->id)->update(['charge_per_km' => $rate]);
        }

        $drivers = DB::table('delivery_crews')
            ->join('delivery_assignments', 'delivery_assignments.id', '=', 'delivery_crews.delivery_assignment_id')
            ->where('delivery_crews.role', 'driver')
            ->where('delivery_crews.charge_per_km', '>', 0)
            ->get([
                'delivery_crews.id',
                'delivery_crews.charge_per_km',
                'delivery_assignments.actual_km',
            ]);

        foreach ($drivers as $driver) {
            DB::table('delivery_crews')->where('id', $driver->id)->update([
                'charge' => round((float) $driver->actual_km * (float) $driver->charge_per_km, 2),
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('delivery_orders')) {
            DB::table('delivery_orders')->where('status', 'pending')->update(['status' => 'draft']);
        }
        if (Schema::hasTable('delivery_crews') && Schema::hasColumn('delivery_crews', 'charge_per_km')) {
            Schema::table('delivery_crews', function (Blueprint $table) {
                $table->dropColumn('charge_per_km');
            });
        }
    }
};
