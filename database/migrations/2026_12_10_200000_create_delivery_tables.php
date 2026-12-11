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
        Schema::create('delivery_lorries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('plate');
            $table->string('body', 20);
            $table->decimal('capacity_ton', 8, 2)->default(0);
            $table->decimal('km_per_litre', 8, 2)->nullable();
            $table->string('status', 20)->default('available');
            $table->date('revenue_license_on')->nullable();
            $table->date('insurance_on')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'plate']);
        });

        Schema::create('delivery_rate_bands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('key', 30);
            $table->string('name');
            $table->unsignedInteger('min_km');
            $table->unsignedInteger('max_km');
            $table->decimal('rate_per_km', 12, 2);
            $table->decimal('minimum_charge', 12, 2)->default(0);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
            $table->unique(['tenant_id', 'key']);
        });

        Schema::create('delivery_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('number');
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('bill_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 20)->default('draft');
            $table->date('scheduled_on')->nullable();
            $table->string('window_label')->nullable();
            $table->string('pickup_name');
            $table->string('pickup_address')->nullable();
            $table->string('pickup_contact')->nullable();
            $table->string('drop_name');
            $table->string('drop_address')->nullable();
            $table->string('drop_contact')->nullable();
            $table->decimal('distance_km', 8, 1)->default(0);
            $table->decimal('rate_per_km', 12, 2)->default(0);
            $table->string('band_key', 30)->nullable();
            $table->boolean('bill_return')->default(false);
            $table->boolean('count_return_fuel')->default(true);
            $table->decimal('loading_charge', 12, 2)->default(0);
            $table->decimal('unloading_charge', 12, 2)->default(0);
            $table->decimal('waiting_charge', 12, 2)->default(0);
            $table->decimal('extra_lorry_charge', 12, 2)->default(0);
            $table->string('receiver_name')->nullable();
            $table->text('receiver_note')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'number']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'scheduled_on']);
        });

        Schema::create('delivery_stops', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delivery_order_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->string('name');
            $table->string('address')->nullable();
            $table->timestamps();
        });

        Schema::create('delivery_cargo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delivery_order_id')->constrained()->cascadeOnDelete();
            $table->string('description');
            $table->unsignedInteger('pieces')->default(0);
            $table->decimal('weight_ton', 8, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('delivery_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delivery_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('delivery_lorry_id')->constrained()->restrictOnDelete();
            $table->string('cargo_note')->nullable();
            $table->decimal('fuel_litres', 8, 2)->nullable();
            $table->decimal('fuel_price', 12, 2)->nullable();
            $table->decimal('fuel_amount', 12, 2)->default(0);
            $table->boolean('fuel_is_lump')->default(false);
            $table->decimal('toll', 12, 2)->default(0);
            $table->decimal('other_cost', 12, 2)->default(0);
            $table->string('other_label')->nullable();
            $table->timestamps();
        });

        Schema::create('delivery_crews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delivery_assignment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->string('role', 20);
            $table->decimal('charge', 12, 2)->default(0);
            $table->timestamps();
        });

        foreach ($this->features() as $feature) {
            Feature::query()->updateOrCreate(['key' => $feature['key']], $feature);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_crews');
        Schema::dropIfExists('delivery_assignments');
        Schema::dropIfExists('delivery_cargo');
        Schema::dropIfExists('delivery_stops');
        Schema::dropIfExists('delivery_orders');
        Schema::dropIfExists('delivery_rate_bands');
        Schema::dropIfExists('delivery_lorries');

        $keys = ['delivery_orders', 'delivery_lorries', 'delivery_rates'];
        $ids = DB::table('features')->whereIn('key', $keys)->pluck('id');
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
            ['key' => 'delivery_orders', 'name' => 'Orders', 'description' => 'Delivery orders: pickup, drop, distance, and the customer price.', 'group' => 'Dispatch', 'sort_order' => 12],
            ['key' => 'delivery_lorries', 'name' => 'Lorries', 'description' => 'The yard: plates, capacity, and which lorry is free.', 'group' => 'Dispatch', 'sort_order' => 13],
            ['key' => 'delivery_rates', 'name' => 'Rate card', 'description' => 'Distance bands and the charge per kilometre.', 'group' => 'Dispatch', 'sort_order' => 14],
        ];
    }
};
