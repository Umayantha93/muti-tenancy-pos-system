<?php

namespace Database\Seeders;

use Database\Seeders\Support\TenantSample;
use Illuminate\Database\Seeder;

class GlobalClientSeeder extends Seeder
{
    public function run(): void
    {
        $shop = TenantSample::forOwner('umayantha93@gmail.com');
        $shop->suppliers([
            ['name' => 'Kandy CCTV House', 'phone' => '0812234455', 'address' => 'Kandy', 'notes' => 'Cameras and cable'],
            ['name' => 'Pilimathalawa Electricals', 'phone' => '0812577788', 'address' => 'Pilimathalawa'],
        ]);
        $shop->customers([
            ['name' => 'Gadaladeniya Temple shop', 'phone' => '0752111001', 'address' => 'Gadaladeniya'],
            ['name' => 'Nimal Bandara', 'phone' => '0752111002', 'address' => 'Pilimathalawa'],
            ['name' => 'Peradeniya Stores', 'phone' => '0752111003', 'address' => 'Peradeniya'],
        ]);
        $shop->vehicles([
            ['phone' => '0752111001', 'plate' => 'Temple shop', 'chassis' => 'GC-SITE-1001', 'asset_kind' => 'site', 'site_type' => 'commercial', 'make' => 'Site', 'model' => 'Shop'],
            ['phone' => '0752111002', 'plate' => 'Bandara house', 'chassis' => 'GC-SITE-1002', 'asset_kind' => 'site', 'site_type' => 'home', 'make' => 'Site', 'model' => 'House'],
            ['phone' => '0752111003', 'plate' => 'Peradeniya Stores', 'chassis' => 'GC-SITE-1003', 'asset_kind' => 'site', 'site_type' => 'commercial', 'make' => 'Site', 'model' => 'Store'],
        ]);
        $shop->parts([
            ['name' => 'Dome camera 2MP', 'sku' => 'GC-DOM', 'brand' => 'Dahua', 'type' => 'Camera', 'price' => 7200, 'cost' => 5100, 'qty' => 16],
            ['name' => '8 channel DVR', 'sku' => 'GC-DVR', 'brand' => 'Dahua', 'type' => 'Recorder', 'price' => 24500, 'cost' => 18800, 'qty' => 4],
            ['name' => 'Power supply 12V', 'sku' => 'GC-PSU', 'brand' => 'Shop stock', 'type' => 'Power', 'price' => 1800, 'cost' => 900, 'qty' => 12],
            ['name' => 'CCTV cable', 'sku' => 'GC-CBL', 'brand' => 'Shop stock', 'type' => 'Cable', 'price' => 110, 'cost' => 65, 'qty' => 300],
        ]);
        $shop->employees([
            ['name' => 'Bandara', 'nic' => '199375200145', 'phone' => '0752166622', 'position' => 'Installer', 'salary' => 65000, 'ot' => 600, 'fingerprint' => 'GC-FP-01'],
            ['name' => 'Saman Kumara', 'nic' => '199875200246', 'phone' => '0752112002', 'position' => 'Helper', 'salary' => 42000, 'ot' => 400, 'fingerprint' => 'GC-FP-02'],
        ]);
        $shop->expenses([
            ['category' => 'Fuel', 'description' => 'Bike fuel', 'amount' => 4500, 'date' => '2026-12-07'],
            ['category' => 'Rent', 'description' => 'Store room', 'amount' => 8000, 'date' => '2026-12-01'],
        ]);
        $shop->jobs([
            [
                'number' => 'JOB-1001', 'customer' => '0752111001', 'vehicle' => 'Temple shop', 'kind' => 'installation',
                'date' => '2026-12-03', 'notes' => 'Shop front cameras. Settled.',
                'lines' => [
                    ['type' => 'labor', 'description' => 'Shop install', 'price' => 8000],
                    ['type' => 'part', 'part' => 'Dome camera 2MP', 'qty' => 3],
                    ['type' => 'part', 'part' => 'Power supply 12V'],
                    ['type' => 'part', 'part' => 'CCTV cable', 'qty' => 30],
                ],
                'paid' => 'full',
            ],
            [
                'number' => 'JOB-1002', 'customer' => '0752111002', 'vehicle' => 'Bandara house', 'kind' => 'installation',
                'date' => '2026-12-10', 'notes' => 'Home DVR. Advance received.',
                'lines' => [
                    ['type' => 'labor', 'description' => 'Home install', 'price' => 5000],
                    ['type' => 'part', 'part' => 'Dome camera 2MP', 'qty' => 2],
                    ['type' => 'part', 'part' => '8 channel DVR'],
                ],
                'paid' => 20000,
            ],
            [
                'number' => 'JOB-1003', 'customer' => '0752111003', 'vehicle' => 'Peradeniya Stores', 'kind' => 'repair',
                'date' => '2026-12-12', 'notes' => 'Power pack failed. Quote open.',
                'lines' => [
                    ['type' => 'labor', 'description' => 'Power fault', 'price' => 1500],
                    ['type' => 'part', 'part' => 'Power supply 12V'],
                ],
                'paid' => 0,
            ],
        ]);
        $shop->finish();
    }
}
