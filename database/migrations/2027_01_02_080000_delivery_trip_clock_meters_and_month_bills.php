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
        if (Schema::hasTable('delivery_assignments')) {
            Schema::table('delivery_assignments', function (Blueprint $table) {
                if (! Schema::hasColumn('delivery_assignments', 'started_at')) {
                    $table->timestamp('started_at')->nullable()->after('other_label');
                }
                if (! Schema::hasColumn('delivery_assignments', 'stopped_at')) {
                    $table->timestamp('stopped_at')->nullable()->after('started_at');
                }
                if (! Schema::hasColumn('delivery_assignments', 'start_meter')) {
                    $table->decimal('start_meter', 12, 1)->nullable()->after('stopped_at');
                }
                if (! Schema::hasColumn('delivery_assignments', 'end_meter')) {
                    $table->decimal('end_meter', 12, 1)->nullable()->after('start_meter');
                }
                if (! Schema::hasColumn('delivery_assignments', 'night_shift')) {
                    $table->boolean('night_shift')->default(false)->after('end_meter');
                }
                if (! Schema::hasColumn('delivery_assignments', 'night_shift_pay')) {
                    $table->decimal('night_shift_pay', 12, 2)->default(0)->after('night_shift');
                }
                if (! Schema::hasColumn('delivery_assignments', 'custom_expenses')) {
                    $table->json('custom_expenses')->nullable()->after('night_shift_pay');
                }
                if (! Schema::hasColumn('delivery_assignments', 'bill_night_shift')) {
                    $table->decimal('bill_night_shift', 12, 2)->default(0)->after('custom_expenses');
                }
                if (! Schema::hasColumn('delivery_assignments', 'bill_night_shift_note')) {
                    $table->string('bill_night_shift_note')->nullable()->after('bill_night_shift');
                }
                if (! Schema::hasColumn('delivery_assignments', 'bill_driver_pay')) {
                    $table->decimal('bill_driver_pay', 12, 2)->default(0)->after('bill_night_shift_note');
                }
                if (! Schema::hasColumn('delivery_assignments', 'bill_driver_pay_note')) {
                    $table->string('bill_driver_pay_note')->nullable()->after('bill_driver_pay');
                }
                if (! Schema::hasColumn('delivery_assignments', 'bill_labor')) {
                    $table->decimal('bill_labor', 12, 2)->default(0)->after('bill_driver_pay_note');
                }
                if (! Schema::hasColumn('delivery_assignments', 'bill_labor_note')) {
                    $table->string('bill_labor_note')->nullable()->after('bill_labor');
                }
                if (! Schema::hasColumn('delivery_assignments', 'bill_ot')) {
                    $table->decimal('bill_ot', 12, 2)->default(0)->after('bill_labor_note');
                }
                if (! Schema::hasColumn('delivery_assignments', 'bill_ot_note')) {
                    $table->string('bill_ot_note')->nullable()->after('bill_ot');
                }
                if (! Schema::hasColumn('delivery_assignments', 'bill_other')) {
                    $table->decimal('bill_other', 12, 2)->default(0)->after('bill_ot_note');
                }
                if (! Schema::hasColumn('delivery_assignments', 'bill_other_note')) {
                    $table->string('bill_other_note')->nullable()->after('bill_other');
                }
            });
        }

        if (! Schema::hasTable('delivery_month_bills')) {
            Schema::create('delivery_month_bills', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->foreignId('customer_id')->constrained()->restrictOnDelete();
                $table->unsignedSmallInteger('year');
                $table->unsignedTinyInteger('month');
                $table->foreignId('bill_id')->nullable()->constrained()->nullOnDelete();
                $table->timestamps();
                $table->unique(['tenant_id', 'customer_id', 'year', 'month']);
            });
        }

        $featureId = DB::table('features')->where('key', 'delivery_rates')->value('id');
        $tenantIds = DB::table('tenants')->where('business_type', BusinessTypes::DELIVERY)->pluck('id');
        if ($featureId && $tenantIds->isNotEmpty()) {
            DB::table('tenant_features')
                ->whereIn('tenant_id', $tenantIds)
                ->where('feature_id', $featureId)
                ->update(['is_enabled' => false]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_month_bills');

        if (Schema::hasTable('delivery_assignments')) {
            Schema::table('delivery_assignments', function (Blueprint $table) {
                foreach ([
                    'started_at', 'stopped_at', 'start_meter', 'end_meter', 'night_shift', 'night_shift_pay',
                    'custom_expenses', 'bill_night_shift', 'bill_night_shift_note', 'bill_driver_pay',
                    'bill_driver_pay_note', 'bill_labor', 'bill_labor_note', 'bill_ot', 'bill_ot_note',
                    'bill_other', 'bill_other_note',
                ] as $column) {
                    if (Schema::hasColumn('delivery_assignments', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
