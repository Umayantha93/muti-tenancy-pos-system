<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('phone', 20)->nullable()->after('name');
        });

        Schema::table('bills', function (Blueprint $table) {
            $table->foreignId('sales_ref_id')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
            $table->date('quotation_date')->nullable()->after('admission_date');
            $table->date('delivery_date')->nullable()->after('quotation_date');
            $table->timestamp('approved_at')->nullable()->after('closed_at');
            $table->foreignId('approved_by')->nullable()->after('approved_at')->constrained('users')->nullOnDelete();
            $table->decimal('amount_returned', 12, 2)->default(0)->after('amount_refunded');
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->string('code', 40)->nullable()->after('name');
            $table->foreignId('sales_ref_id')->nullable()->after('area')->constrained('users')->nullOnDelete();
            $table->json('kyc')->nullable()->after('sales_ref_id');
        });

        Schema::create('wholesale_return_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('bill_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('return_number');
            $table->string('kind', 20);
            $table->text('notes')->nullable();
            $table->decimal('total', 12, 2)->default(0);
            $table->date('returned_at');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'return_number']);
        });

        Schema::create('wholesale_return_invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('return_invoice_id')->constrained('wholesale_return_invoices')->cascadeOnDelete();
            $table->foreignId('bill_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('part_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->decimal('unit_price', 12, 2);
            $table->decimal('line_total', 12, 2);
            $table->boolean('restock')->default(false);
            $table->timestamps();
        });

        Schema::create('wholesale_targets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sales_ref_id')->constrained('users')->cascadeOnDelete();
            $table->string('area', 120);
            $table->string('kind', 10);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->decimal('amount', 14, 2);
            $table->timestamps();
            $table->index(['tenant_id', 'kind', 'starts_on', 'ends_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wholesale_targets');
        Schema::dropIfExists('wholesale_return_invoice_items');
        Schema::dropIfExists('wholesale_return_invoices');

        Schema::table('customers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sales_ref_id');
            $table->dropColumn(['code', 'kyc']);
        });

        Schema::table('bills', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sales_ref_id');
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn(['quotation_date', 'delivery_date', 'approved_at', 'amount_returned']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('phone');
        });
    }
};
