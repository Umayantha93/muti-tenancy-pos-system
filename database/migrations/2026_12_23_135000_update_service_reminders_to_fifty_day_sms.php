<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('features')->where('key', 'service_reminders')->update([
            'name' => '50-day SMS reminder',
            'description' => 'Automatically SMS customers 50 days after a service job. Repair and combined jobs are skipped. If the server misses that day, the SMS goes out on the next run. Needs Service jobs and Bill SMS. Off until super-admin enables it.',
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('features')->where('key', 'service_reminders')->update([
            'name' => 'Next-service reminders',
            'description' => 'SMS or WhatsApp before the next-service due date. Needs Service jobs and Bill SMS. Off until enabled.',
            'updated_at' => now(),
        ]);
    }
};
