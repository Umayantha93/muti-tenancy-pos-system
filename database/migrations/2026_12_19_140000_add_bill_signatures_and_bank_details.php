<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->decimal('advance_payment_percent', 5, 2)->nullable()->after('half_view');
            $table->string('bank_name', 120)->nullable()->after('advance_payment_percent');
            $table->string('bank_branch', 120)->nullable()->after('bank_name');
            $table->string('bank_account_name', 160)->nullable()->after('bank_branch');
            $table->string('bank_account_number', 40)->nullable()->after('bank_account_name');
        });

        foreach ($this->features() as $feature) {
            DB::table('features')->updateOrInsert(
                ['key' => $feature['key']],
                [...$feature, 'created_at' => now(), 'updated_at' => now()],
            );
        }
    }

    public function down(): void
    {
        $ids = DB::table('features')->whereIn('key', ['bill_signatures', 'bank_details'])->pluck('id');
        if ($ids->isNotEmpty()) {
            DB::table('tenant_features')->whereIn('feature_id', $ids)->delete();
            DB::table('user_permissions')->whereIn('feature_id', $ids)->delete();
            DB::table('features')->whereIn('id', $ids)->delete();
        }

        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn([
                'advance_payment_percent',
                'bank_name',
                'bank_branch',
                'bank_account_name',
                'bank_account_number',
            ]);
        });
    }

    /**
     * @return list<array{key: string, name: string, description: string, group: string, sort_order: int}>
     */
    private function features(): array
    {
        return [
            [
                'key' => 'bill_signatures',
                'name' => 'Bill signatures',
                'description' => 'On the full bill, print an advance-payment note with the shop percent, then a customer signature and the business signature. Off until super-admin enables it. Not printed on 80 mm.',
                'group' => 'Service Intake',
                'sort_order' => 38,
            ],
            [
                'key' => 'bank_details',
                'name' => 'Bank details',
                'description' => 'The owner saves the shop bank account, and the full bill prints it under the signatures. Off until super-admin enables it. Not printed on 80 mm.',
                'group' => 'Service Intake',
                'sort_order' => 39,
            ],
        ];
    }
};
