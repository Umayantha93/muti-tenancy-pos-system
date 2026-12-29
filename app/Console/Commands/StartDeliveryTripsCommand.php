<?php

namespace App\Console\Commands;

use App\Models\DeliveryOrder;
use Illuminate\Console\Command;

class StartDeliveryTripsCommand extends Command
{
    protected $signature = 'delivery:start-trips';

    protected $description = 'Move accepted delivery trips to ongoing from 8:00 on the delivery date.';

    public function handle(): int
    {
        $started = DeliveryOrder::startDueTrips();
        $this->info("Started {$started} delivery trips.");

        return self::SUCCESS;
    }
}
