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
        Schema::table('vehicles', function (Blueprint $table) {
            $table->string('site_type', 20)->nullable()->after('appliance_type');
        });

        Feature::query()->updateOrCreate(['key' => 'admit_site'], [
            'name' => 'Admit site',
            'description' => 'Open an installation or repair job for a home or commercial CCTV site.',
            'group' => 'Service Intake',
            'sort_order' => 14,
        ]);
    }

    public function down(): void
    {
        Schema::table('vehicles', function (Blueprint $table) {
            $table->dropColumn('site_type');
        });

        $featureId = DB::table('features')->where('key', 'admit_site')->value('id');
        if ($featureId) {
            DB::table('user_permissions')->where('feature_id', $featureId)->delete();
            DB::table('tenant_features')->where('feature_id', $featureId)->delete();
            DB::table('features')->where('id', $featureId)->delete();
        }
    }
};
