<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('delivery_assignments') && ! Schema::hasColumn('delivery_assignments', 'bill_other_items')) {
            Schema::table('delivery_assignments', function (Blueprint $table) {
                $table->json('bill_other_items')->nullable()->after('bill_other_note');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('delivery_assignments') && Schema::hasColumn('delivery_assignments', 'bill_other_items')) {
            Schema::table('delivery_assignments', function (Blueprint $table) {
                $table->dropColumn('bill_other_items');
            });
        }
    }
};
