<?php

namespace Database\Seeders;

use Database\Seeders\Support\TenantSample;
use Illuminate\Database\Seeder;

class ClearViewCctvSeeder extends Seeder
{
    public function run(): void
    {
        $shop = TenantSample::forOwner('owner@cctv.lk');
        $shop->suppliers([
            ['name' => 'Hikvision Colombo', 'phone' => '0112559900', 'address' => 'Colombo 10', 'notes' => 'Cameras and recorders'],
            ['name' => 'Seagate Distributors', 'phone' => '0112442211', 'address' => 'Colombo 02'],
        ]);
        $shop->customers([
            ['name' => 'Lake House Stores', 'phone' => '0773311001', 'address' => 'Colombo 03'],
            ['name' => 'Mrs Perera', 'phone' => '0773311002', 'address' => 'Bambalapitiya'],
            ['name' => 'Fort Pharmacy', 'phone' => '0773311003', 'address' => 'Fort'],
        ]);
        $shop->vehicles([
            ['phone' => '0773311001', 'plate' => 'Lake House shop', 'chassis' => 'CV-SITE-1001', 'asset_kind' => 'site', 'site_type' => 'commercial', 'make' => 'Site', 'model' => 'Shop'],
            ['phone' => '0773311002', 'plate' => 'Perera home', 'chassis' => 'CV-SITE-1002', 'asset_kind' => 'site', 'site_type' => 'home', 'make' => 'Site', 'model' => 'House'],
            ['phone' => '0773311003', 'plate' => 'Fort Pharmacy', 'chassis' => 'CV-SITE-1003', 'asset_kind' => 'site', 'site_type' => 'commercial', 'make' => 'Site', 'model' => 'Pharmacy'],
        ]);
        $shop->parts([
            ['name' => 'Bullet camera 2MP', 'sku' => 'CV-CAM', 'brand' => 'Hikvision', 'type' => 'Camera', 'price' => 8500, 'cost' => 6200, 'qty' => 24],
            ['name' => '4 channel DVR', 'sku' => 'CV-DVR', 'brand' => 'Hikvision', 'type' => 'Recorder', 'price' => 18500, 'cost' => 14200, 'qty' => 8],
            ['name' => 'CCTV cable', 'sku' => 'CV-CBL', 'brand' => 'Shop stock', 'type' => 'Cable', 'price' => 120, 'cost' => 70, 'qty' => 200],
            ['name' => '1TB surveillance disk', 'sku' => 'CV-HDD', 'brand' => 'Seagate', 'type' => 'Storage', 'price' => 14500, 'cost' => 11200, 'qty' => 6],
        ]);
        $shop->employees([
            ['name' => 'Kamal Fernando', 'nic' => '199033100145', 'phone' => '0773312001', 'position' => 'Installer', 'salary' => 72000, 'ot' => 700, 'fingerprint' => 'CV-FP-01'],
            ['name' => 'Sajith Perera', 'nic' => '199633100246', 'phone' => '0773312002', 'position' => 'Helper', 'salary' => 48000, 'ot' => 450, 'fingerprint' => 'CV-FP-02'],
        ]);
        $shop->expenses([
            ['category' => 'Fuel', 'description' => 'Install van', 'amount' => 9800, 'date' => '2026-12-05'],
            ['category' => 'Tools', 'description' => 'Crimping kit', 'amount' => 4500, 'date' => '2026-12-02'],
        ]);
        $shop->jobs([
            [
                'number' => 'JOB-1001', 'customer' => '0773311001', 'vehicle' => 'Lake House shop', 'kind' => 'installation',
                'date' => '2026-12-04', 'notes' => 'Four cameras and a DVR. Paid.',
                'lines' => [
                    ['type' => 'labor', 'description' => 'Four-camera install', 'price' => 12000],
                    ['type' => 'part', 'part' => 'Bullet camera 2MP', 'qty' => 4],
                    ['type' => 'part', 'part' => '4 channel DVR'],
                    ['type' => 'part', 'part' => 'CCTV cable', 'qty' => 40],
                ],
                'paid' => 'full', 'method' => 'bank_transfer',
            ],
            [
                'number' => 'JOB-1002', 'customer' => '0773311002', 'vehicle' => 'Perera home', 'kind' => 'installation',
                'date' => '2026-12-11', 'notes' => 'Home kit. Half paid.',
                'lines' => [
                    ['type' => 'labor', 'description' => 'Home camera install', 'price' => 6000],
                    ['type' => 'part', 'part' => 'Bullet camera 2MP', 'qty' => 2],
                    ['type' => 'part', 'part' => '1TB surveillance disk'],
                ],
                'paid' => 15000,
            ],
            [
                'number' => 'JOB-1003', 'customer' => '0773311003', 'vehicle' => 'Fort Pharmacy', 'kind' => 'repair',
                'date' => '2026-12-12', 'notes' => 'One camera down. Cable to replace.',
                'lines' => [
                    ['type' => 'labor', 'description' => 'Camera fault find', 'price' => 2500],
                    ['type' => 'part', 'part' => 'CCTV cable', 'qty' => 15],
                ],
                'paid' => 0,
            ],
        ]);
        $shop->finish();
    }
}
