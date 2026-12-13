<?php

namespace Database\Seeders;

use Database\Seeders\Support\TenantSample;
use Illuminate\Database\Seeder;

class RusiruMotorsSeeder extends Seeder
{
    public function run(): void
    {
        $shop = TenantSample::forOwner('rusiruudayanga1984@gmail.com');
        $shop->suppliers([
            ['name' => 'TVS Lanka', 'phone' => '0112865500', 'address' => 'Orugodawatta', 'notes' => 'Genuine TVS spares'],
            ['name' => 'Minuwangoda Tyres', 'phone' => '0112293344', 'address' => 'Minuwangoda'],
        ]);
        $shop->customers([
            ['name' => 'Pradeep Silva', 'phone' => '0771911001', 'address' => 'Minuwangoda'],
            ['name' => 'Nadeesha Perera', 'phone' => '0771911002', 'address' => 'Gampaha'],
            ['name' => 'Lahiru Madusanka', 'phone' => '0771911003', 'address' => 'Ja-Ela'],
        ]);
        $shop->vehicles([
            ['phone' => '0771911001', 'plate' => 'WP BBK-5521', 'chassis' => 'RUS-CHS-5521', 'make' => 'TVS', 'model' => 'Apache', 'year' => 2021],
            ['phone' => '0771911002', 'plate' => 'WP BBD-8830', 'chassis' => 'RUS-CHS-8830', 'make' => 'TVS', 'model' => 'NTORQ', 'year' => 2022],
            ['phone' => '0771911003', 'plate' => 'WP CAC-1194', 'chassis' => 'RUS-CHS-1194', 'make' => 'Bajaj', 'model' => 'CT 100', 'year' => 2019],
        ]);
        $shop->parts([
            ['name' => 'Apache chain kit', 'sku' => 'RUS-CHN', 'brand' => 'TVS', 'type' => 'Drive', 'price' => 6200, 'cost' => 4500, 'qty' => 8],
            ['name' => 'Engine oil 1L', 'sku' => 'RUS-OIL', 'brand' => 'TVS', 'type' => 'Lubricant', 'price' => 1450, 'cost' => 980, 'qty' => 40],
            ['name' => 'Brake shoe set', 'sku' => 'RUS-BRK', 'brand' => 'TVS', 'type' => 'Braking', 'price' => 1800, 'cost' => 1100, 'qty' => 16],
            ['name' => 'Spark plug', 'sku' => 'RUS-SPK', 'brand' => 'NGK', 'type' => 'Ignition', 'price' => 650, 'cost' => 380, 'qty' => 30],
        ]);
        $shop->employees([
            ['name' => 'Gayan Rathna', 'nic' => '199245600178', 'phone' => '0771912001', 'position' => 'Mechanic', 'salary' => 70000, 'ot' => 600, 'fingerprint' => 'RUS-FP-01'],
            ['name' => 'Tharindu Peiris', 'nic' => '199745600279', 'phone' => '0771912002', 'position' => 'Cashier', 'salary' => 45000, 'ot' => 400, 'fingerprint' => 'RUS-FP-02'],
        ]);
        $shop->expenses([
            ['category' => 'Rent', 'description' => 'Showroom rent', 'amount' => 35000, 'date' => '2026-12-01'],
            ['category' => 'Utilities', 'description' => 'Electricity', 'amount' => 9800, 'date' => '2026-12-06'],
        ]);
        $shop->jobs([
            [
                'number' => 'JOB-1001', 'customer' => '0771911001', 'vehicle' => 'WP BBK-5521', 'kind' => 'repair',
                'date' => '2026-12-05', 'odometer' => 18400, 'notes' => 'Chain kit and oil.',
                'lines' => [
                    ['type' => 'labor', 'description' => 'Chain and sprocket fit', 'price' => 1500],
                    ['type' => 'part', 'part' => 'Apache chain kit'],
                    ['type' => 'part', 'part' => 'Engine oil 1L'],
                ],
                'paid' => 'full',
            ],
            [
                'number' => 'JOB-1002', 'customer' => '0771911002', 'vehicle' => 'WP BBD-8830', 'kind' => 'service',
                'date' => '2026-12-11', 'odometer' => 9200, 'notes' => 'First service. Deposit taken.',
                'lines' => [
                    ['type' => 'labor', 'description' => 'Periodic service', 'price' => 1200],
                    ['type' => 'part', 'part' => 'Engine oil 1L'],
                    ['type' => 'part', 'part' => 'Spark plug'],
                ],
                'paid' => 1500,
            ],
            [
                'number' => 'JOB-1003', 'customer' => '0771911003', 'vehicle' => 'WP CAC-1194', 'kind' => 'repair',
                'date' => '2026-12-12', 'odometer' => 24600, 'notes' => 'Rear brake shoes. Not paid yet.',
                'lines' => [
                    ['type' => 'labor', 'description' => 'Rear brake overhaul', 'price' => 800],
                    ['type' => 'part', 'part' => 'Brake shoe set'],
                ],
                'paid' => 0,
            ],
        ]);
        $shop->finish();
    }
}
