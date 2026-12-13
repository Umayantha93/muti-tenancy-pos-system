<?php

namespace Database\Seeders;

use Database\Seeders\Support\TenantSample;
use Illuminate\Database\Seeder;

class BobbyLankaAutoMartSeeder extends Seeder
{
    public function run(): void
    {
        $shop = TenantSample::forOwner('bobbylankaautomart@gmail.com');
        $shop->suppliers([
            ['name' => 'Panchikawatta Spares', 'phone' => '0112437788', 'address' => 'Panchikawatta', 'contact' => 'Ajith', 'notes' => 'Japanese used parts'],
            ['name' => 'Nittambuwa Oil Depot', 'phone' => '0332291100', 'address' => 'Nittambuwa', 'notes' => 'Lubricants'],
        ]);
        $shop->customers([
            ['name' => 'Sunil Jayasena', 'phone' => '0773711001', 'address' => 'Nittambuwa'],
            ['name' => 'Kumari Pathirana', 'phone' => '0773711002', 'address' => 'Veyangoda'],
            ['name' => 'Asela Fernando', 'phone' => '0773711003', 'address' => 'Attanagalla'],
        ]);
        $shop->vehicles([
            ['phone' => '0773711001', 'plate' => 'WP CAD-6612', 'chassis' => 'BOB-CHS-6612', 'make' => 'Toyota', 'model' => 'Corolla', 'year' => 2013],
            ['phone' => '0773711002', 'plate' => 'WP NA-4419', 'chassis' => 'BOB-CHS-4419', 'make' => 'Suzuki', 'model' => 'Alto', 'year' => 2018],
            ['phone' => '0773711003', 'plate' => 'NW KH-2284', 'chassis' => 'BOB-CHS-2284', 'make' => 'Nissan', 'model' => 'X-Trail', 'year' => 2012],
        ]);
        $shop->parts([
            ['name' => 'Brake pads', 'sku' => 'BOB-BP', 'brand' => 'Nissin', 'type' => 'Braking', 'price' => 7800, 'cost' => 5600, 'qty' => 10],
            ['name' => 'Oil filter', 'sku' => 'BOB-OF', 'brand' => 'Toyota', 'type' => 'Filter', 'price' => 2600, 'cost' => 1700, 'qty' => 22],
            ['name' => 'Engine Oil 10W-40', 'sku' => 'BOB-OIL', 'brand' => 'Caltex', 'type' => 'Lubricant', 'price' => 4800, 'cost' => 3600, 'qty' => 30],
            ['name' => 'Air filter', 'sku' => 'BOB-AF', 'brand' => 'Denso', 'type' => 'Filter', 'price' => 3200, 'cost' => 2100, 'qty' => 15],
        ]);
        $shop->employees([
            ['name' => 'Chathura Perera', 'nic' => '198812300145', 'phone' => '0773712001', 'position' => 'Mechanic', 'salary' => 80000, 'ot' => 800, 'fingerprint' => 'BOB-FP-01'],
            ['name' => 'Dinesh Kumara', 'nic' => '199512300246', 'phone' => '0773712002', 'position' => 'Parts counter', 'salary' => 55000, 'ot' => 500, 'fingerprint' => 'BOB-FP-02'],
        ]);
        $shop->expenses([
            ['category' => 'Rent', 'description' => 'Shop rent', 'amount' => 45000, 'date' => '2026-12-01'],
            ['category' => 'Utilities', 'description' => 'Electricity', 'amount' => 14200, 'date' => '2026-12-04'],
        ]);
        $shop->jobs([
            [
                'number' => 'JOB-1001', 'customer' => '0773711001', 'vehicle' => 'WP CAD-6612', 'kind' => 'repair',
                'date' => '2026-12-06', 'odometer' => 186400, 'notes' => 'Front brake pads replaced.',
                'lines' => [
                    ['type' => 'labor', 'description' => 'Front brake job', 'price' => 3500],
                    ['type' => 'part', 'part' => 'Brake pads'],
                ],
                'paid' => 'full',
            ],
            [
                'number' => 'JOB-1002', 'customer' => '0773711002', 'vehicle' => 'WP NA-4419', 'kind' => 'service',
                'date' => '2026-12-10', 'odometer' => 64200, 'notes' => 'Oil service. Half paid.',
                'lines' => [
                    ['type' => 'labor', 'description' => 'Oil and filter service', 'price' => 2500],
                    ['type' => 'part', 'part' => 'Engine Oil 10W-40'],
                    ['type' => 'part', 'part' => 'Oil filter'],
                ],
                'paid' => 5000,
            ],
            [
                'number' => 'JOB-1003', 'customer' => '0773711003', 'vehicle' => 'NW KH-2284', 'kind' => 'repair',
                'date' => '2026-12-12', 'odometer' => 210800, 'notes' => 'Air filter on order.',
                'lines' => [
                    ['type' => 'labor', 'description' => 'Filter inspection', 'price' => 1500],
                    ['type' => 'part', 'part' => 'Air filter'],
                ],
                'paid' => 0,
            ],
        ]);
        $shop->finish();
    }
}
