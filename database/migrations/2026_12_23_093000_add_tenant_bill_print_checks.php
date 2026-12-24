<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->boolean('show_bill_signatures')->default(false)->after('bank_account_number');
            $table->boolean('show_advance_payment')->default(false)->after('show_bill_signatures');
            $table->boolean('show_bank_details')->default(false)->after('show_advance_payment');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn([
                'show_bill_signatures',
                'show_advance_payment',
                'show_bank_details',
            ]);
        });
    }
};
