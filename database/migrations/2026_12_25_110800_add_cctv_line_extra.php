<?php

use App\Models\Feature;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bill_items', function (Blueprint $table) {
            $table->decimal('line_extra', 14, 2)->default(0)->after('line_discount');
        });

        Feature::query()->updateOrCreate(['key' => 'line_extra'], [
            'name' => 'Line extra',
            'description' => 'An EXTRA amount on each CCTV bill line, next to discount. EXTRA adds to the line and the bill total. It does not show on the printed or shared bill. Nested under Job cards. Off until super-admin enables it.',
            'group' => 'Service Intake',
            'sort_order' => 38,
        ]);
    }

    public function down(): void
    {
        Schema::table('bill_items', function (Blueprint $table) {
            $table->dropColumn('line_extra');
        });

        $ids = DB::table('features')->where('key', 'line_extra')->pluck('id');
        if ($ids->isNotEmpty()) {
            DB::table('user_permissions')->whereIn('feature_id', $ids)->delete();
            DB::table('tenant_features')->whereIn('feature_id', $ids)->delete();
            DB::table('features')->whereIn('id', $ids)->delete();
        }
    }
};
