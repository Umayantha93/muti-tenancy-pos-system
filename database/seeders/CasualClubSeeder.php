<?php

namespace Database\Seeders;

use Database\Seeders\Support\TenantSample;
use Illuminate\Database\Seeder;

class CasualClubSeeder extends Seeder
{
    public function run(): void
    {
        $shop = TenantSample::forOwner('owner@clothing.lk');
        $shop->suppliers([
            ['name' => 'Pettah Garments', 'phone' => '0112447788', 'address' => 'Pettah', 'notes' => 'T-shirts and denim'],
            ['name' => 'Katunayake Knitwear', 'phone' => '0112253399', 'address' => 'Katunayake'],
        ]);
        $shop->customers([
            ['name' => 'Ayesha Fernando', 'phone' => '0777611001', 'address' => 'Colombo 03'],
            ['name' => 'Dinuka Perera', 'phone' => '0777611002', 'address' => 'Bambalapitiya'],
            ['name' => 'Walk-in', 'phone' => '0777600000', 'address' => 'Galle Road'],
        ]);
        $shop->products([
            ['name' => 'Oxford shirt', 'sku' => 'CC-SHIRT-M', 'category' => 'Shirts', 'size' => 'M', 'color' => 'White', 'price' => 4500, 'cost' => 2400, 'qty' => 12],
            ['name' => 'Oxford shirt', 'sku' => 'CC-SHIRT-L', 'category' => 'Shirts', 'size' => 'L', 'color' => 'Blue', 'price' => 4500, 'cost' => 2400, 'qty' => 8],
            ['name' => 'Slim jeans', 'sku' => 'CC-JEAN-32', 'category' => 'Denim', 'size' => '32', 'color' => 'Indigo', 'price' => 6900, 'cost' => 3800, 'qty' => 10],
            ['name' => 'Casual tee', 'sku' => 'CC-TEE-M', 'category' => 'T-shirts', 'size' => 'M', 'color' => 'Black', 'price' => 2200, 'cost' => 900, 'qty' => 20],
        ]);
        $shop->employees([
            ['name' => 'Sachini De Silva', 'nic' => '199876500145', 'phone' => '0777612001', 'position' => 'Sales', 'salary' => 48000, 'ot' => 400, 'fingerprint' => 'CC-FP-01'],
        ]);
        $shop->expenses([
            ['category' => 'Rent', 'description' => 'Flagship rent', 'amount' => 80000, 'date' => '2026-12-01'],
            ['category' => 'Supplies', 'description' => 'Shopping bags', 'amount' => 3500, 'date' => '2026-12-04'],
        ]);
        $shop->jobs([
            [
                'number' => 'SALE-1001', 'customer' => '0777611001', 'kind' => 'parts_sale',
                'date' => '2026-12-06', 'notes' => 'Shirt and jeans.',
                'lines' => [
                    ['type' => 'product', 'product' => 'CC-SHIRT-M'],
                    ['type' => 'product', 'product' => 'CC-JEAN-32'],
                ],
                'paid' => 'full', 'method' => 'card',
            ],
            [
                'number' => 'SALE-1002', 'customer' => '0777600000', 'kind' => 'parts_sale',
                'date' => '2026-12-11', 'notes' => 'Two tees. Cash.',
                'lines' => [
                    ['type' => 'product', 'product' => 'CC-TEE-M', 'qty' => 2],
                ],
                'paid' => 'full',
            ],
            [
                'number' => 'SALE-1003', 'customer' => '0777611002', 'kind' => 'parts_sale',
                'date' => '2026-12-12', 'notes' => 'Blue shirt held for a hem.',
                'lines' => [
                    ['type' => 'product', 'product' => 'CC-SHIRT-L'],
                    ['type' => 'alteration', 'description' => 'Sleeve hem', 'price' => 500],
                ],
                'paid' => 2000,
            ],
        ]);
        $shop->finish();
    }
}
