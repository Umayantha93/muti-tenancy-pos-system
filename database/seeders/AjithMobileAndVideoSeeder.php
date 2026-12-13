<?php

namespace Database\Seeders;

use Database\Seeders\Support\TenantSample;
use Illuminate\Database\Seeder;

class AjithMobileAndVideoSeeder extends Seeder
{
    public function run(): void
    {
        $shop = TenantSample::forOwner('ajithvideo5600@gmail.com');
        $shop->suppliers([
            ['name' => 'Pettah Mobile Wholesale', 'phone' => '0112426677', 'address' => 'Pettah', 'contact' => 'Fazal', 'notes' => 'Phones and accessories'],
            ['name' => 'Nittambuwa Electronics', 'phone' => '0332284411', 'address' => 'Nittambuwa'],
        ]);
        $shop->customers([
            ['name' => 'Walk-in counter', 'phone' => '0772600000', 'address' => 'Nittambuwa'],
            ['name' => 'Hasini Fernando', 'phone' => '0772611001', 'address' => 'Nittambuwa'],
            ['name' => 'Ravindu Peiris', 'phone' => '0772611002', 'address' => 'Warakapola'],
        ]);
        $shop->parts([
            ['name' => 'Samsung A15', 'sku' => 'AJT-A15', 'brand' => 'Samsung', 'type' => 'Phone', 'price' => 54900, 'cost' => 48500, 'qty' => 4],
            ['name' => 'Tempered glass', 'sku' => 'AJT-GLS', 'brand' => 'Shop stock', 'type' => 'Accessory', 'price' => 800, 'cost' => 250, 'qty' => 40],
            ['name' => 'Type-C cable', 'sku' => 'AJT-CBL', 'brand' => 'Shop stock', 'type' => 'Accessory', 'price' => 650, 'cost' => 180, 'qty' => 35],
            ['name' => 'Earbuds', 'sku' => 'AJT-EAR', 'brand' => 'Oraimo', 'type' => 'Audio', 'price' => 3500, 'cost' => 2100, 'qty' => 12],
            ['name' => 'Display A15', 'sku' => 'AJT-DSP', 'brand' => 'Samsung', 'type' => 'Spare', 'price' => 8900, 'cost' => 6200, 'qty' => 3],
        ]);
        $shop->employees([
            ['name' => 'Tharindu Avishka', 'nic' => '199826600145', 'phone' => '0772669435', 'position' => 'Owner counter', 'salary' => 0, 'fingerprint' => 'AJT-FP-01'],
            ['name' => 'Nimna Dias', 'nic' => '200126600246', 'phone' => '0772612002', 'position' => 'Sales', 'salary' => 40000, 'ot' => 350, 'fingerprint' => 'AJT-FP-02'],
        ]);
        $shop->expenses([
            ['category' => 'Rent', 'description' => 'Upstairs shop rent', 'amount' => 25000, 'date' => '2026-12-01'],
            ['category' => 'Utilities', 'description' => 'Electricity', 'amount' => 7400, 'date' => '2026-12-05'],
        ]);
        $shop->jobs([
            [
                'number' => 'SALE-1001', 'customer' => '0772600000', 'kind' => 'parts_sale',
                'date' => '2026-12-08', 'notes' => 'Counter sale. Phone, glass, and cable.',
                'lines' => [
                    ['type' => 'part', 'part' => 'Samsung A15'],
                    ['type' => 'part', 'part' => 'Tempered glass'],
                    ['type' => 'part', 'part' => 'Type-C cable'],
                ],
                'paid' => 'full', 'method' => 'cash',
            ],
            [
                'number' => 'SALE-1002', 'customer' => '0772611001', 'kind' => 'repair',
                'date' => '2026-12-11', 'notes' => 'Screen replacement. Deposit taken.',
                'lines' => [
                    ['type' => 'labor', 'description' => 'Display fit', 'price' => 1500],
                    ['type' => 'part', 'part' => 'Display A15'],
                ],
                'paid' => 4000,
            ],
            [
                'number' => 'SALE-1003', 'customer' => '0772611002', 'kind' => 'parts_sale',
                'date' => '2026-12-12', 'notes' => 'Earbuds held until evening.',
                'lines' => [
                    ['type' => 'part', 'part' => 'Earbuds'],
                ],
                'paid' => 0,
            ],
        ]);
        $shop->finish();
    }
}
