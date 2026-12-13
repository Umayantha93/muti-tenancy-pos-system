<?php

namespace Database\Seeders;

use Database\Seeders\Support\TenantSample;
use Illuminate\Database\Seeder;

class CoolAirServicesSeeder extends Seeder
{
    public function run(): void
    {
        $shop = TenantSample::forOwner('owner@ac.lk');
        $shop->suppliers([
            ['name' => 'Coolgas Lanka', 'phone' => '0112557788', 'address' => 'Orugodawatta', 'notes' => 'Gas and copper'],
            ['name' => 'LG Parts Colombo', 'phone' => '0112689900', 'address' => 'Colombo 10'],
        ]);
        $shop->customers([
            ['name' => 'Anura Wijesinghe', 'phone' => '0774111001', 'address' => 'Nugegoda'],
            ['name' => 'Shirani Costa', 'phone' => '0774111002', 'address' => 'Maharagama'],
            ['name' => 'City Cafe', 'phone' => '0774111003', 'address' => 'High Level Road'],
        ]);
        $shop->vehicles([
            ['phone' => '0774111001', 'plate' => 'Split 1.5 bedroom', 'chassis' => 'AC-SITE-1001', 'asset_kind' => 'appliance', 'appliance_type' => 'split_ac', 'make' => 'LG', 'model' => '1.5 ton', 'year' => 2020],
            ['phone' => '0774111002', 'plate' => 'Window unit hall', 'chassis' => 'AC-SITE-1002', 'asset_kind' => 'appliance', 'appliance_type' => 'window_ac', 'make' => 'Samsung', 'model' => 'Window', 'year' => 2018],
            ['phone' => '0774111003', 'plate' => 'Cafe cassette', 'chassis' => 'AC-SITE-1003', 'asset_kind' => 'appliance', 'appliance_type' => 'cassette', 'make' => 'Panasonic', 'model' => 'Cassette', 'year' => 2021],
        ]);
        $shop->parts([
            ['name' => 'R134a refrigerant', 'sku' => 'AC-GAS', 'brand' => 'Coolgas', 'type' => 'Gas', 'price' => 4500, 'cost' => 2800, 'qty' => 40],
            ['name' => 'Run capacitor 35uF', 'sku' => 'AC-CAP', 'brand' => 'Shop stock', 'type' => 'Electrical', 'price' => 1800, 'cost' => 750, 'qty' => 16],
            ['name' => 'Indoor filter', 'sku' => 'AC-FLT', 'brand' => 'Shop stock', 'type' => 'Filter', 'price' => 950, 'cost' => 320, 'qty' => 24],
            ['name' => 'Copper pipe 1/4', 'sku' => 'AC-PIPE', 'brand' => 'Shop stock', 'type' => 'Pipe', 'price' => 1200, 'cost' => 700, 'qty' => 50],
        ]);
        $shop->employees([
            ['name' => 'Nuwan Perera', 'nic' => '198841000145', 'phone' => '0774102200', 'position' => 'Technician', 'salary' => 90000, 'ot' => 850, 'fingerprint' => 'AC-FP-01'],
            ['name' => 'Kelum Dias', 'nic' => '199541000246', 'phone' => '0774112002', 'position' => 'Helper', 'salary' => 50000, 'ot' => 450, 'fingerprint' => 'AC-FP-02'],
        ]);
        $shop->expenses([
            ['category' => 'Fuel', 'description' => 'Service van diesel', 'amount' => 12500, 'date' => '2026-12-06'],
            ['category' => 'Utilities', 'description' => 'Workshop electricity', 'amount' => 8900, 'date' => '2026-12-02'],
        ]);
        $shop->jobs([
            [
                'number' => 'JOB-1001', 'customer' => '0774111001', 'vehicle' => 'Split 1.5 bedroom', 'kind' => 'service',
                'date' => '2026-12-07', 'notes' => 'Gas top-up and filter wash.',
                'lines' => [
                    ['type' => 'labor', 'description' => 'Gas charge and service', 'price' => 3500],
                    ['type' => 'part', 'part' => 'R134a refrigerant'],
                    ['type' => 'part', 'part' => 'Indoor filter'],
                ],
                'paid' => 'full',
            ],
            [
                'number' => 'JOB-1002', 'customer' => '0774111002', 'vehicle' => 'Window unit hall', 'kind' => 'repair',
                'date' => '2026-12-11', 'notes' => 'Capacitor replaced. Balance due.',
                'lines' => [
                    ['type' => 'labor', 'description' => 'Capacitor replacement', 'price' => 2000],
                    ['type' => 'part', 'part' => 'Run capacitor 35uF'],
                ],
                'paid' => 1500,
            ],
            [
                'number' => 'JOB-1003', 'customer' => '0774111003', 'vehicle' => 'Cafe cassette', 'kind' => 'repair',
                'date' => '2026-12-12', 'notes' => 'Copper extension booked for Monday.',
                'lines' => [
                    ['type' => 'labor', 'description' => 'Pipe extension', 'price' => 4500],
                    ['type' => 'part', 'part' => 'Copper pipe 1/4', 'qty' => 4],
                ],
                'paid' => 0,
            ],
        ]);
        $shop->finish();
    }
}
