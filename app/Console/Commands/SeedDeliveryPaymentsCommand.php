<?php

namespace App\Console\Commands;

use Database\Seeders\IslandFreightPaymentsSeeder;
use Illuminate\Console\Command;

class SeedDeliveryPaymentsCommand extends Command
{
    protected $signature = 'delivery:seed-payments';

    protected $description = 'Seed January company payment trips for Island Freight.';

    public function handle(): int
    {
        $this->call('db:seed', ['--class' => IslandFreightPaymentsSeeder::class, '--force' => true]);
        $this->info('Island Freight January payment trips are ready.');

        return self::SUCCESS;
    }
}
