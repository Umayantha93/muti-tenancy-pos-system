<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $withLorry = DB::table('delivery_orders')
            ->where('status', 'pending')
            ->whereExists(function ($query) {
                $query->selectRaw('1')
                    ->from('delivery_assignments')
                    ->whereColumn('delivery_assignments.delivery_order_id', 'delivery_orders.id');
            })
            ->pluck('id');

        if ($withLorry->isNotEmpty()) {
            DB::table('delivery_orders')->whereIn('id', $withLorry)->update(['status' => 'accepted']);
        }
        DB::table('delivery_orders')->where('status', 'pending')->update(['status' => 'draft']);
    }

    public function down(): void
    {
        // Pending is no longer a delivery status.
    }
};
