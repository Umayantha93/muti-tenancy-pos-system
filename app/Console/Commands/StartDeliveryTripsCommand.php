<?php

namespace App\Console\Commands;

use App\Models\DeliveryOrder;
use Illuminate\Console\Command;

class StartDeliveryTripsCommand extends Command
{
    protected $signature = 'delivery:start-trips';

    protected $description = 'Delivery trips start by hand. This command no longer moves accepted trips to ongoing.';

    public function handle(): int
    {
        $started = DeliveryOrder::startDueTrips();
        $this->info("Started {$started} delivery trips.");

        return self::SUCCESS;
    }
}
