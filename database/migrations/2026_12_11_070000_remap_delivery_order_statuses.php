<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $withDriver = DB::table('delivery_orders')
            ->where('status', 'confirmed')
            ->whereExists(function ($query) {
                $query->selectRaw('1')
                    ->from('delivery_assignments')
                    ->join('delivery_crews', 'delivery_crews.delivery_assignment_id', '=', 'delivery_assignments.id')
                    ->whereColumn('delivery_assignments.delivery_order_id', 'delivery_orders.id')
                    ->where('delivery_crews.role', 'driver');
            })
            ->pluck('id');

        if ($withDriver->isNotEmpty()) {
            DB::table('delivery_orders')->whereIn('id', $withDriver)->update(['status' => 'accepted']);
        }
        DB::table('delivery_orders')->where('status', 'confirmed')->update(['status' => 'pending']);
        DB::table('delivery_orders')->whereIn('status', ['assigned', 'loading'])->update(['status' => 'accepted']);
        DB::table('delivery_orders')->where('status', 'on_the_road')->update(['status' => 'ongoing']);
        DB::table('delivery_orders')->where('status', 'delivered')->update(['status' => 'completed']);
    }

    public function down(): void
    {
        DB::table('delivery_orders')->where('status', 'pending')->update(['status' => 'confirmed']);
        DB::table('delivery_orders')->where('status', 'accepted')->update(['status' => 'assigned']);
        DB::table('delivery_orders')->where('status', 'ongoing')->update(['status' => 'on_the_road']);
        DB::table('delivery_orders')->where('status', 'completed')->update(['status' => 'delivered']);
    }
};
