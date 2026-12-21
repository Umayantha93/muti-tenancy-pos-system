<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('features')->updateOrInsert(
            ['key' => 'advance_payment'],
            [
                'name' => 'Advance payment',
                'description' => 'The owner saves the shop advance-payment percent, and the full bill prints the advance note. Off until super-admin enables it. Not printed on 80 mm.',
                'group' => 'Service Intake',
                'sort_order' => 37,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        DB::table('features')->where('key', 'bill_signatures')->update([
            'description' => 'On the full bill, print a customer signature and the business signature. Off until super-admin enables it. Not printed on 80 mm.',
            'updated_at' => now(),
        ]);

        $advanceId = DB::table('features')->where('key', 'advance_payment')->value('id');
        $signatureId = DB::table('features')->where('key', 'bill_signatures')->value('id');
        if (! $advanceId || ! $signatureId) {
            return;
        }

        $tenantIds = DB::table('tenant_features')
            ->where('feature_id', $signatureId)
            ->where('is_enabled', true)
            ->pluck('tenant_id');

        foreach ($tenantIds as $tenantId) {
            DB::table('tenant_features')->updateOrInsert(
                ['tenant_id' => $tenantId, 'feature_id' => $advanceId],
                ['is_enabled' => true, 'created_at' => now(), 'updated_at' => now()],
            );
        }
    }

    public function down(): void
    {
        $featureId = DB::table('features')->where('key', 'advance_payment')->value('id');
        if ($featureId) {
            DB::table('tenant_features')->where('feature_id', $featureId)->delete();
            DB::table('user_permissions')->where('feature_id', $featureId)->delete();
            DB::table('features')->where('id', $featureId)->delete();
        }
    }
};
