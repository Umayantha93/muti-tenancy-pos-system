<?php

namespace Database\Seeders;

use Database\Seeders\Support\TenantSample;
use Illuminate\Database\Seeder;

class SajeeAutoScanningSeeder extends Seeder
{
    public function run(): void
    {
        $shop = TenantSample::forOwner('chamalkahasintha123@gmail.com');
        $shop->suppliers([
            ['name' => 'Launch Lanka', 'phone' => '0112341100', 'address' => 'Panchikawatta, Colombo 10', 'contact' => 'Nadeeka', 'notes' => 'Scan tools and sensors'],
            ['name' => 'Bosch Diesel Centre', 'phone' => '0112432200', 'address' => 'Peliyagoda', 'notes' => 'Injectors and filters'],
        ]);
        $shop->customers([
            ['name' => 'Chaminda Rathnayake', 'phone' => '0773411001', 'address' => 'Katugastota'],
            ['name' => 'Dilani Ekanayake', 'phone' => '0773411002', 'address' => 'Peradeniya'],
            ['name' => 'Roshan Bandara', 'phone' => '0773411003', 'address' => 'Kandy'],
        ]);
        $shop->vehicles([
            ['phone' => '0773411001', 'plate' => 'WP KP-4521', 'chassis' => 'SAJ-CHS-4521', 'make' => 'Toyota', 'model' => 'Aqua', 'year' => 2016],
            ['phone' => '0773411002', 'plate' => 'CP CAA-8834', 'chassis' => 'SAJ-CHS-8834', 'make' => 'Honda', 'model' => 'Fit', 'year' => 2015],
            ['phone' => '0773411003', 'plate' => 'WP CAB-2290', 'chassis' => 'SAJ-CHS-2290', 'make' => 'Nissan', 'model' => 'Sunny', 'year' => 2014],
        ]);
        $shop->parts([
            ['name' => 'O2 sensor', 'sku' => 'SAJ-O2', 'brand' => 'Denso', 'type' => 'Sensor', 'price' => 14500, 'cost' => 9800, 'qty' => 6],
            ['name' => 'Engine Oil 5W-30', 'sku' => 'SAJ-OIL', 'brand' => 'Castrol', 'type' => 'Lubricant', 'price' => 5400, 'cost' => 4100, 'qty' => 24],
            ['name' => 'Oil filter', 'sku' => 'SAJ-OF', 'brand' => 'Bosch', 'type' => 'Filter', 'price' => 2800, 'cost' => 1900, 'qty' => 18],
            ['name' => 'Throttle body cleaner', 'sku' => 'SAJ-TB', 'brand' => 'Wurth', 'type' => 'Chemical', 'price' => 2200, 'cost' => 1400, 'qty' => 12],
        ]);
        $shop->employees([
            ['name' => 'Kasun Priyantha', 'nic' => '199112345671', 'phone' => '0713412001', 'position' => 'Technician', 'salary' => 75000, 'ot' => 700, 'fingerprint' => 'SAJ-FP-01'],
            ['name' => 'Niroshan Silva', 'nic' => '199334567812', 'phone' => '0713412002', 'position' => 'Scanner', 'salary' => 68000, 'ot' => 650, 'fingerprint' => 'SAJ-FP-02'],
        ]);
        $shop->expenses([
            ['category' => 'Utilities', 'description' => 'CEB bill', 'amount' => 18600, 'date' => '2026-12-02'],
            ['category' => 'Tools', 'description' => 'Scan tool subscription', 'amount' => 8500, 'date' => '2026-12-05'],
        ]);
        $shop->jobs([
            [
                'number' => 'JOB-1001', 'customer' => '0773411001', 'vehicle' => 'WP KP-4521', 'kind' => 'service',
                'date' => '2026-12-08', 'odometer' => 86200, 'notes' => 'Check engine light. O2 sensor and oil service.',
                'lines' => [
                    ['type' => 'labor', 'description' => 'Computer scan and diagnosis', 'price' => 3500],
                    ['type' => 'part', 'part' => 'O2 sensor'],
                    ['type' => 'part', 'part' => 'Engine Oil 5W-30'],
                ],
                'paid' => 'full',
            ],
            [
                'number' => 'JOB-1002', 'customer' => '0773411002', 'vehicle' => 'CP CAA-8834', 'kind' => 'repair',
                'date' => '2026-12-11', 'odometer' => 121400, 'notes' => 'Idle hunting. Throttle clean in progress.',
                'lines' => [
                    ['type' => 'labor', 'description' => 'Throttle body service', 'price' => 4500],
                    ['type' => 'part', 'part' => 'Throttle body cleaner'],
                ],
                'paid' => 2000,
            ],
            [
                'number' => 'JOB-1003', 'customer' => '0773411003', 'vehicle' => 'WP CAB-2290', 'kind' => 'service',
                'date' => '2026-12-12', 'odometer' => 154000, 'notes' => 'Waiting for the oil filter.',
                'lines' => [
                    ['type' => 'labor', 'description' => 'Full service', 'price' => 5500],
                    ['type' => 'part', 'part' => 'Oil filter'],
                ],
                'paid' => 0,
            ],
        ]);
        $shop->finish();
    }
}
