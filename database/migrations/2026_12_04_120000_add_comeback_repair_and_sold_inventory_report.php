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
        Schema::table('bills', function (Blueprint $table) {
            $table->boolean('is_comeback')->default(false)->after('is_free');
        });

        foreach ($this->features() as $feature) {
            Feature::query()->updateOrCreate(['key' => $feature['key']], $feature);
        }
    }

    public function down(): void
    {
        Schema::table('bills', function (Blueprint $table) {
            $table->dropColumn('is_comeback');
        });

        $ids = DB::table('features')->whereIn('key', ['comeback_repair', 'sold_inventory_report'])->pluck('id');
        if ($ids->isNotEmpty()) {
            DB::table('user_permissions')->whereIn('feature_id', $ids)->delete();
            DB::table('tenant_features')->whereIn('feature_id', $ids)->delete();
            DB::table('features')->whereIn('id', $ids)->delete();
        }
    }

    /**
     * @return array<int, array{key: string, name: string, description: string, group: string, sort_order: int}>
     */
    private function features(): array
    {
        return [
            [
                'key' => 'comeback_repair',
                'name' => 'Comeback repair',
                'description' => 'A Comeback checkbox on the job card, between Hide amounts and SMS. Use it when a customer returns with a fault from the shop\'s own repair. The new job is free. Parts used are a shop expense, not profit. Nested under Job cards. Off until super-admin enables it.',
                'group' => 'Service Intake',
                'sort_order' => 38,
            ],
            [
                'key' => 'sold_inventory_report',
                'name' => 'Sold inventory report',
                'description' => 'On Reports, list inventory sold on bills with quantity and income, call out the most sold items, and download PDF or Excel. The normal report has no date column. The full report adds the date. Off until super-admin enables it.',
                'group' => 'Finance',
                'sort_order' => 95,
            ],
        ];
    }
};
