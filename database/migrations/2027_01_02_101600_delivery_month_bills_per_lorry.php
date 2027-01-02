<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('delivery_month_bills')) {
            return;
        }

        Schema::table('delivery_month_bills', function (Blueprint $table) {
            if (! Schema::hasColumn('delivery_month_bills', 'delivery_lorry_id')) {
                $table->foreignId('delivery_lorry_id')->nullable()->after('customer_id')->constrained('delivery_lorries')->restrictOnDelete();
            }
        });

        Schema::table('delivery_month_bills', function (Blueprint $table) {
            $table->index('tenant_id');
        });

        Schema::table('delivery_month_bills', function (Blueprint $table) {
            $table->dropUnique('delivery_month_bills_tenant_id_customer_id_year_month_unique');
            $table->unique(
                ['tenant_id', 'customer_id', 'delivery_lorry_id', 'year', 'month'],
                'delivery_month_bills_lorry_month_unique'
            );
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('delivery_month_bills')) {
            return;
        }

        Schema::table('delivery_month_bills', function (Blueprint $table) {
            $table->dropUnique('delivery_month_bills_lorry_month_unique');
            if (Schema::hasColumn('delivery_month_bills', 'delivery_lorry_id')) {
                $table->dropConstrainedForeignId('delivery_lorry_id');
            }
            $table->unique(['tenant_id', 'customer_id', 'year', 'month']);
            $table->dropIndex(['tenant_id']);
        });
    }
};
