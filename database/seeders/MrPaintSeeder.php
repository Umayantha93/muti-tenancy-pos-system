<?php

namespace Database\Seeders;

use Database\Seeders\Support\TenantSample;
use Illuminate\Database\Seeder;

class MrPaintSeeder extends Seeder
{
    public function run(): void
    {
        $shop = TenantSample::forOwner('owner@paint.lk');
        $shop->suppliers([
            ['name' => 'Nippon Paint Lanka', 'phone' => '0112867700', 'address' => 'Kelaniya', 'notes' => 'Base coats and clear'],
            ['name' => 'Baseline Abrasives', 'phone' => '0112694411', 'address' => 'Colombo 09'],
        ]);
        $shop->customers([
            ['name' => 'Harsha Wickramasinghe', 'phone' => '0773011001', 'address' => 'Borella'],
            ['name' => 'Nimali Jayasinghe', 'phone' => '0773011002', 'address' => 'Rajagiriya'],
            ['name' => 'Suresh Fernando', 'phone' => '0773011003', 'address' => 'Dematagoda'],
        ]);
        $shop->vehicles([
            ['phone' => '0773011001', 'plate' => 'WP CAR-5520', 'chassis' => 'PNT-CHS-5520', 'make' => 'Toyota', 'model' => 'Axio', 'year' => 2016],
            ['phone' => '0773011002', 'plate' => 'WP KB-7712', 'chassis' => 'PNT-CHS-7712', 'make' => 'Honda', 'model' => 'Grace', 'year' => 2017],
            ['phone' => '0773011003', 'plate' => 'WP CAP-2291', 'chassis' => 'PNT-CHS-2291', 'make' => 'Suzuki', 'model' => 'Swift', 'year' => 2015],
        ]);
        $shop->parts([
            ['name' => 'White base 1L', 'sku' => 'PNT-WHT', 'brand' => 'Nippon', 'type' => 'Paint', 'price' => 4200, 'cost' => 2800, 'qty' => 18],
            ['name' => 'Clear coat 1L', 'sku' => 'PNT-CLR', 'brand' => 'Nippon', 'type' => 'Paint', 'price' => 5600, 'cost' => 3900, 'qty' => 12],
            ['name' => 'Primer 1L', 'sku' => 'PNT-PRM', 'brand' => 'Nippon', 'type' => 'Paint', 'price' => 3100, 'cost' => 2000, 'qty' => 10],
            ['name' => 'Sandpaper pack', 'sku' => 'PNT-SND', 'brand' => 'Shop stock', 'type' => 'Consumable', 'price' => 850, 'cost' => 400, 'qty' => 25],
        ]);
        $shop->employees([
            ['name' => 'Janaka Silva', 'nic' => '198930100145', 'phone' => '0773012001', 'position' => 'Painter', 'salary' => 85000, 'ot' => 800, 'fingerprint' => 'PNT-FP-01'],
            ['name' => 'Roshan Peiris', 'nic' => '199530100246', 'phone' => '0773012002', 'position' => 'Prep', 'salary' => 60000, 'ot' => 550, 'fingerprint' => 'PNT-FP-02'],
        ]);
        $shop->expenses([
            ['category' => 'Utilities', 'description' => 'Spray booth power', 'amount' => 22000, 'date' => '2026-12-03'],
            ['category' => 'Supplies', 'description' => 'Masking tape and film', 'amount' => 6400, 'date' => '2026-12-08'],
        ]);
        $shop->jobs([
            [
                'number' => 'JOB-1001', 'customer' => '0773011001', 'vehicle' => 'WP CAR-5520', 'kind' => 'paint',
                'date' => '2026-12-04', 'notes' => 'Front bumper respray. Collected.',
                'lines' => [
                    ['type' => 'labor', 'description' => 'Bumper paint', 'price' => 18000],
                    ['type' => 'part', 'part' => 'White base 1L'],
                    ['type' => 'part', 'part' => 'Clear coat 1L'],
                ],
                'paid' => 'full',
            ],
            [
                'number' => 'JOB-1002', 'customer' => '0773011002', 'vehicle' => 'WP KB-7712', 'kind' => 'paint',
                'date' => '2026-12-10', 'notes' => 'Left door. Deposit received.',
                'lines' => [
                    ['type' => 'labor', 'description' => 'Door panel paint', 'price' => 14000],
                    ['type' => 'part', 'part' => 'Primer 1L'],
                    ['type' => 'part', 'part' => 'Sandpaper pack', 'qty' => 2],
                ],
                'paid' => 8000,
            ],
            [
                'number' => 'JOB-1003', 'customer' => '0773011003', 'vehicle' => 'WP CAP-2291', 'kind' => 'paint',
                'date' => '2026-12-12', 'notes' => 'Bonnet in the booth.',
                'lines' => [
                    ['type' => 'labor', 'description' => 'Bonnet paint', 'price' => 16000],
                    ['type' => 'part', 'part' => 'Clear coat 1L'],
                ],
                'paid' => 0,
            ],
        ]);
        $shop->finish();
    }
}
