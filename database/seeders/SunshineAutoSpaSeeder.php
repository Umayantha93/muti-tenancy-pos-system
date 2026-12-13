<?php

namespace Database\Seeders;

use Database\Seeders\Support\TenantSample;
use Illuminate\Database\Seeder;

class SunshineAutoSpaSeeder extends Seeder
{
    public function run(): void
    {
        $shop = TenantSample::forOwner('lsanjeewa403@gmail.com');
        $shop->suppliers([
            ['name' => 'Kegalle Chemicals', 'phone' => '0352231100', 'address' => 'Kegalle', 'notes' => 'Shampoo, wax, and polish'],
            ['name' => '3M Auto Care', 'phone' => '0112554400', 'address' => 'Colombo 02', 'contact' => 'Ruwan'],
        ]);
        $shop->customers([
            ['name' => 'Ishara Gunawardena', 'phone' => '0714511001', 'address' => 'Kengalla'],
            ['name' => 'Malith Jayawardena', 'phone' => '0714511002', 'address' => 'Kundasale'],
            ['name' => 'Sanduni Herath', 'phone' => '0714511003', 'address' => 'Digana'],
        ]);
        $shop->vehicles([
            ['phone' => '0714511001', 'plate' => 'CP CAR-1182', 'chassis' => 'SUN-CHS-1182', 'make' => 'Toyota', 'model' => 'Prius', 'year' => 2017],
            ['phone' => '0714511002', 'plate' => 'WP KQ-7741', 'chassis' => 'SUN-CHS-7741', 'make' => 'Suzuki', 'model' => 'Wagon R', 'year' => 2019],
            ['phone' => '0714511003', 'plate' => 'CP KB-3308', 'chassis' => 'SUN-CHS-3308', 'make' => 'Honda', 'model' => 'Vezel', 'year' => 2018],
        ]);
        $shop->parts([
            ['name' => 'Car shampoo 5L', 'sku' => 'SUN-SHP', 'brand' => 'Sunshine', 'type' => 'Chemical', 'price' => 3200, 'cost' => 1800, 'qty' => 20],
            ['name' => 'Wax paste', 'sku' => 'SUN-WAX', 'brand' => '3M', 'type' => 'Chemical', 'price' => 4500, 'cost' => 2700, 'qty' => 14],
            ['name' => 'Microfibre pack', 'sku' => 'SUN-MF', 'brand' => 'Shop stock', 'type' => 'Consumable', 'price' => 1500, 'cost' => 700, 'qty' => 30],
            ['name' => 'Interior dressing', 'sku' => 'SUN-INT', 'brand' => 'Meguiars', 'type' => 'Chemical', 'price' => 2800, 'cost' => 1600, 'qty' => 10],
        ]);
        $shop->employees([
            ['name' => 'Sahan Wickrama', 'nic' => '199845612301', 'phone' => '0714512001', 'position' => 'Detailer', 'salary' => 62000, 'ot' => 500, 'fingerprint' => 'SUN-FP-01'],
            ['name' => 'Pavan Kumara', 'nic' => '200156712302', 'phone' => '0714512002', 'position' => 'Washer', 'salary' => 48000, 'ot' => 400, 'fingerprint' => 'SUN-FP-02'],
        ]);
        $shop->expenses([
            ['category' => 'Utilities', 'description' => 'Water bowser', 'amount' => 6500, 'date' => '2026-12-03'],
            ['category' => 'Supplies', 'description' => 'Towel laundry', 'amount' => 4200, 'date' => '2026-12-09'],
        ]);
        $shop->jobs([
            [
                'number' => 'JOB-1001', 'customer' => '0714511001', 'vehicle' => 'CP CAR-1182', 'kind' => 'service',
                'date' => '2026-12-07', 'notes' => 'Full spa wash and wax.',
                'lines' => [
                    ['type' => 'labor', 'description' => 'Full detail', 'price' => 8500],
                    ['type' => 'part', 'part' => 'Wax paste', 'qty' => 1],
                ],
                'paid' => 'full', 'method' => 'card',
            ],
            [
                'number' => 'JOB-1002', 'customer' => '0714511002', 'vehicle' => 'WP KQ-7741', 'kind' => 'service',
                'date' => '2026-12-11', 'notes' => 'Interior only. Balance tomorrow.',
                'lines' => [
                    ['type' => 'labor', 'description' => 'Interior deep clean', 'price' => 4500],
                    ['type' => 'part', 'part' => 'Interior dressing'],
                ],
                'paid' => 3000,
            ],
            [
                'number' => 'JOB-1003', 'customer' => '0714511003', 'vehicle' => 'CP KB-3308', 'kind' => 'service',
                'date' => '2026-12-12', 'notes' => 'Booked for a ceramic top-up.',
                'lines' => [
                    ['type' => 'labor', 'description' => 'Exterior wash and dry', 'price' => 2500],
                ],
                'paid' => 0,
            ],
        ]);
        $shop->finish();
    }
}
