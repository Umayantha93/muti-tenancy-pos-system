<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Feature;
use App\Models\LaborCategory;
use App\Models\Part;
use App\Models\Tenant;
use App\Models\User;
use App\Support\BusinessTypes;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class CctvDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (Feature::query()->where('key', 'admit_site')->doesntExist()) {
            $this->call(FeatureSeeder::class);
        }

        $tenant = Tenant::query()->firstOrNew(['owner_email' => 'owner@cctv.lk']);
        $tenant->fill([
            'business_name' => 'ClearView CCTV',
            'business_type' => BusinessTypes::CCTV,
            'owner_name' => 'CCTV Owner',
            'owner_phone' => '0774103300',
            'owner_phones' => [['label' => 'Primary', 'number' => '0774103300']],
            'contact_email' => 'owner@cctv.lk',
            'contact_phone' => '0774103300',
            'contact_phones' => [['label' => 'Shop', 'number' => '0774103300']],
            'address' => 'No. 48, Galle Road, Colombo 03',
            'status' => 'active',
            'plan' => 'cctv-pro',
            'payment_plan' => 'monthly',
            'plan_amount' => 15000,
        ]);
        $tenant->save();

        $keys = BusinessTypes::defaults(BusinessTypes::CCTV);
        $tenant->features()->sync(
            Feature::query()->whereIn('key', $keys)->pluck('id')
                ->mapWithKeys(fn (int $id) => [$id => ['is_enabled' => true]])
                ->all()
        );

        $branch = Branch::ensureDefault($tenant);
        LaborCategory::seedDefaultsFor((int) $tenant->id, BusinessTypes::CCTV);

        $user = User::query()->firstOrNew(['email' => 'owner@cctv.lk']);
        if (! $user->exists) {
            $user->password = Hash::make('password');
        }
        $user->fill([
            'tenant_id' => $tenant->id,
            'name' => 'CCTV Owner',
            'role' => 'business_owner',
            'status' => 'active',
            'home_branch_id' => $branch->id,
            'last_branch_id' => $branch->id,
        ]);
        $user->save();

        foreach ([
            ['name' => 'Bullet camera 2MP', 'brand' => 'Hikvision', 'type' => 'Camera', 'price' => 8500, 'cost_price' => 6200, 'stock_qty' => 24],
            ['name' => '4 channel DVR', 'brand' => 'Hikvision', 'type' => 'Recorder', 'price' => 18500, 'cost_price' => 14200, 'stock_qty' => 8],
            ['name' => 'CCTV cable', 'brand' => 'Shop stock', 'type' => 'Cable', 'price' => 120, 'cost_price' => 70, 'stock_qty' => 200],
            ['name' => '1TB surveillance disk', 'brand' => 'Seagate', 'type' => 'Storage', 'price' => 14500, 'cost_price' => 11200, 'stock_qty' => 10],
        ] as $row) {
            Part::withoutGlobalScopes()->updateOrCreate(
                ['tenant_id' => $tenant->id, 'name' => $row['name']],
                ['tenant_id' => $tenant->id, 'stock_unit' => 'qty', ...$row],
            );
        }
    }
}
