<?php

namespace Database\Seeders;

use Database\Seeders\Support\TenantSample;
use Illuminate\Database\Seeder;

class CeylonHaulSeeder extends Seeder
{
    public function run(): void
    {
        $shop = TenantSample::forOwner('owner@ceylonhaul.lk');
        $shop->suppliers([
            ['name' => 'Ceylon Petroleum', 'phone' => '0115455555', 'address' => 'Colombo', 'notes' => 'Diesel'],
            ['name' => 'Pettah Tyre House', 'phone' => '0112421100', 'address' => 'Pettah', 'notes' => 'Lorry tyres'],
        ]);
        $shop->expenses([
            ['category' => 'Yard', 'description' => 'Yard rent', 'amount' => 60000, 'date' => '2026-12-01'],
            ['category' => 'Utilities', 'description' => 'Yard electricity', 'amount' => 8400, 'date' => '2026-12-04'],
        ]);
        $shop->haulage([
            'companies' => [
                ['name' => 'Jaffna Traders', 'phone' => '0772001004', 'address' => 'Hospital Road, Jaffna'],
                ['name' => 'Pettah Traders', 'phone' => '0771112233', 'address' => 'Main Street, Colombo 11'],
                ['name' => 'Kandy Stores', 'phone' => '0772001006', 'address' => 'Kandy'],
                ['name' => 'Galle Mills', 'phone' => '0772001005', 'address' => 'Galle'],
            ],
            'drivers' => [
                ['name' => 'Sunil', 'nic' => '198555010145', 'phone' => '0775550201', 'position' => 'Driver', 'salary' => 0, 'fingerprint' => 'HAUL-FP-01'],
                ['name' => 'Ajith', 'nic' => '199055010246', 'phone' => '0775550202', 'position' => 'Driver', 'salary' => 0, 'fingerprint' => 'HAUL-FP-02'],
                ['name' => 'Ravi', 'nic' => '199255010347', 'phone' => '0775550203', 'position' => 'Driver', 'salary' => 0, 'fingerprint' => 'HAUL-FP-03'],
            ],
            'lorries' => [
                ['plate' => 'WP CA-4821', 'body' => 'box', 'trunk' => '14.5', 'tons' => 3.5, 'km_per_litre' => 7, 'rate' => 80],
                ['plate' => 'WP CAT-1184', 'body' => 'heavy', 'trunk' => '20.5', 'tons' => 10, 'km_per_litre' => 4, 'rate' => 120],
                ['plate' => 'WP LB-2290', 'body' => 'open', 'trunk' => '12.5', 'tons' => 2.5, 'km_per_litre' => 8, 'rate' => 70],
                ['plate' => 'WP LL-7740', 'body' => 'city', 'trunk' => '10.5', 'tons' => 1.5, 'km_per_litre' => 9, 'rate' => 60],
            ],
            'orders' => [
                [
                    'number' => 'DLV-1001', 'company' => '0772001004', 'status' => 'pending',
                    'date' => '2026-12-14', 'window' => 'By noon',
                    'pickup' => 'Jaffna Market', 'pickup_address' => 'Hospital Road, Jaffna',
                    'drop' => 'Pettah', 'drop_address' => 'Main Street, Colombo 11',
                    'stop' => 'Anuradhapura', 'cargo' => 'Tea chests', 'pieces' => 40, 'tons' => 2,
                    'notes' => 'Waiting for a free lorry.',
                ],
                [
                    'number' => 'DLV-1002', 'company' => '0772001006', 'status' => 'accepted',
                    'date' => '2026-12-12', 'window' => 'Morning',
                    'pickup' => 'Kandy', 'pickup_address' => 'Kandy Goods Shed',
                    'drop' => 'Galle', 'drop_address' => 'Galle Mills yard',
                    'cargo' => 'Rice bags', 'pieces' => 80, 'tons' => 3,
                    'lorry' => 'WP CAT-1184', 'driver' => 'Ajith',
                    'notes' => 'Lorry assigned. Kilometres still to enter.',
                ],
                [
                    'number' => 'DLV-1003', 'company' => '0771112233', 'status' => 'completed',
                    'date' => '2026-12-08', 'window' => 'By evening',
                    'pickup' => 'Pettah', 'pickup_address' => 'Main Street, Colombo 11',
                    'drop' => 'Kandy', 'drop_address' => 'Kandy Stores',
                    'cargo' => 'Hardware', 'pieces' => 20, 'tons' => 1.5,
                    'lorry' => 'WP CA-4821', 'driver' => 'Sunil',
                    'km' => 116, 'batta' => 1500, 'company_batta' => true, 'advance' => 500,
                    'fuel' => 8000, 'hours' => 8, 'ot_rate' => 200,
                    'paid' => 10780,
                    'notes' => '116 km at Rs 80, plus company-paid batta. Settled in cash.',
                ],
            ],
        ]);
        $shop->finish();
    }
}
