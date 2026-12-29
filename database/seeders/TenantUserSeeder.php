<?php

namespace Database\Seeders;

use App\Models\Feature;
use App\Models\LaborCategory;
use App\Models\ServiceAddon;
use App\Models\Tenant;
use App\Models\User;
use App\Support\BusinessTypes;
use App\Support\PaintStockDefaults;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class TenantUserSeeder extends Seeder
{
    public function run(): void
    {
        User::updateOrCreate(['email' => 'admin@iubits.cc'], [
            'tenant_id' => null,
            'name' => 'Platform Administrator',
            'password' => Hash::make('password'),
            'role' => 'super_admin',
            'status' => 'active',
        ]);

        foreach ($this->tenants() as $tenantData) {
            $tenant = Tenant::updateOrCreate(['owner_email' => $tenantData['owner_email']], [
                'business_name' => $tenantData['business_name'],
                'business_type' => $tenantData['business_type'],
                'owner_name' => $tenantData['owner_name'],
                'owner_phone' => $tenantData['owner_phone'],
                'owner_phones' => [['label' => 'Primary', 'number' => $tenantData['owner_phone']]],
                'contact_email' => $tenantData['owner_email'],
                'contact_phone' => $tenantData['owner_phone'],
                'contact_phones' => [['label' => 'Business', 'number' => $tenantData['owner_phone']]],
                'address' => $tenantData['address'],
                'status' => 'active',
                'plan' => $tenantData['plan'],
                'payment_plan' => $tenantData['payment_plan'],
                'plan_amount' => $tenantData['plan_amount'],
            ]);

            $tenant->features()->sync($this->featureMatrix($tenantData['business_type']));
            $branch = \App\Models\Branch::ensureDefault($tenant);

            if (BusinessTypes::usesVehicleJobs($tenantData['business_type'])) {
                ServiceAddon::seedDefaultsFor((int) $tenant->id, $tenantData['business_type']);
            }
            if (BusinessTypes::usesLaborCatalog($tenantData['business_type'])) {
                LaborCategory::seedDefaultsFor((int) $tenant->id, $tenantData['business_type']);
            }
            if ($tenantData['business_type'] === BusinessTypes::PAINT) {
                PaintStockDefaults::seedFor((int) $tenant->id);
            }

            User::updateOrCreate(['email' => $tenantData['owner_email']], [
                'tenant_id' => $tenant->id,
                'name' => $tenantData['owner_name'],
                'password' => Hash::make('password'),
                'role' => 'business_owner',
                'status' => 'active',
                'home_branch_id' => $branch->id,
                'last_branch_id' => $branch->id,
            ]);
        }
    }

    /**
     * @return array<int, array{business_name: string, business_type: string, owner_name: string, owner_phone: string, owner_email: string, plan: string, payment_plan: string, plan_amount: float}>
     */
    private function tenants(): array
    {
        return [
            ['business_name' => 'Sajee Auto Scanning', 'business_type' => BusinessTypes::GARAGE, 'owner_name' => 'MASL KUMARA', 'owner_phone' => '0773453909', 'owner_email' => 'chamalkahasintha123@gmail.com', 'plan' => 'garage-pro', 'payment_plan' => 'monthly', 'plan_amount' => 3500, 'address' => null],
            ['business_name' => 'Sunshine Auto Spa', 'business_type' => BusinessTypes::GARAGE, 'owner_name' => 'Lahiru Sanjeewa', 'owner_phone' => '0714593913', 'owner_email' => 'lsanjeewa403@gmail.com', 'plan' => 'garage-pro', 'payment_plan' => 'monthly', 'plan_amount' => 3500, 'address' => 'No 23, Balagolla, Kengalla'],
            ['business_name' => 'Ajith Mobile and Video', 'business_type' => BusinessTypes::MOBILE_SHOP, 'owner_name' => 'Tharindu Avishka', 'owner_phone' => '0772669435', 'owner_email' => 'ajithvideo5600@gmail.com', 'plan' => 'mobile-pro', 'payment_plan' => 'monthly', 'plan_amount' => 3500, 'address' => 'no: 20, upstairs new shopping complex, Nittambuwa'],
            ['business_name' => 'Bobby Lanka Auto Mart and Services', 'business_type' => BusinessTypes::GARAGE, 'owner_name' => 'WASL WIJERATHNE', 'owner_phone' => '0773723833', 'owner_email' => 'bobbylankaautomart@gmail.com', 'plan' => 'garage-pro', 'payment_plan' => 'monthly', 'plan_amount' => 4000, 'address' => '673/3, Aththanagalle Road, Nittambuwa.'],
            ['business_name' => 'RUSIRU MOTORS & TVS', 'business_type' => BusinessTypes::GARAGE, 'owner_name' => 'Rusiru Udayanga', 'owner_phone' => '+94771958007', 'owner_email' => 'rusiruudayanga1984@gmail.com', 'plan' => 'garage-pro', 'payment_plan' => 'monthly', 'plan_amount' => 3500, 'address' => 'No 121/1, Veyangoda Road, Minuwangoda.'],
            ['business_name' => 'Casual Club', 'business_type' => BusinessTypes::CLOTHING, 'owner_name' => 'Boutique Owner', 'owner_phone' => '0777654321', 'owner_email' => 'owner@clothing.lk', 'plan' => 'retail-pro', 'payment_plan' => 'yearly', 'plan_amount' => 120000, 'address' => '12 Galle Road, Colombo 03'],
            ['business_name' => 'One Stop Auto Mobile', 'business_type' => BusinessTypes::PAINT, 'owner_name' => 'Paint Owner', 'owner_phone' => '0773004005', 'owner_email' => 'owner@paint.lk', 'plan' => 'paint-pro', 'payment_plan' => 'monthly', 'plan_amount' => 15000, 'address' => 'No. 48, Baseline Road, Colombo 09'],
            ['business_name' => 'Cool Air Services', 'business_type' => BusinessTypes::AC_SERVICE, 'owner_name' => 'Nuwan Perera', 'owner_phone' => '0774102200', 'owner_email' => 'owner@ac.lk', 'plan' => 'ac-pro', 'payment_plan' => 'monthly', 'plan_amount' => 15000, 'address' => 'No. 12, High Level Road, Nugegoda'],
            ['business_name' => 'ClearView CCTV', 'business_type' => BusinessTypes::CCTV, 'owner_name' => 'CCTV Owner', 'owner_phone' => '0774103300', 'owner_email' => 'owner@cctv.lk', 'plan' => 'cctv-pro', 'payment_plan' => 'monthly', 'plan_amount' => 15000, 'address' => 'No. 48, Galle Road, Colombo 03'],
            ['business_name' => 'Global client', 'business_type' => BusinessTypes::CCTV, 'owner_name' => 'bandara', 'owner_phone' => '0752166622', 'owner_email' => 'umayantha93@gmail.com', 'plan' => 'cctv-pro', 'payment_plan' => 'monthly', 'plan_amount' => 2000, 'address' => 'gadaladeniya road'],
            ['business_name' => 'Ceylon Haul', 'business_type' => BusinessTypes::DELIVERY, 'owner_name' => 'Ceylon Haul Owner', 'owner_phone' => '0775550101', 'owner_email' => 'owner@ceylonhaul.lk', 'plan' => 'haul-pro', 'payment_plan' => 'monthly', 'plan_amount' => 18000, 'address' => null],
            ['business_name' => 'Island Freight', 'business_type' => BusinessTypes::DELIVERY, 'owner_name' => 'Freight Owner', 'owner_phone' => '0774502100', 'owner_email' => 'owner@islandfreight.lk', 'plan' => 'haul-pro', 'payment_plan' => 'monthly', 'plan_amount' => 18000, 'address' => 'No. 18, Orugodawatta Road, Colombo 14'],
        ];
    }

    /**
     * @return array<int, array{is_enabled: bool}>
     */
    private function featureMatrix(string $businessType): array
    {
        $keys = in_array($businessType, [BusinessTypes::PAINT, BusinessTypes::DELIVERY], true)
            ? BusinessTypes::featuresForType($businessType)
            : BusinessTypes::defaults($businessType);
        if ($businessType === BusinessTypes::STORE) {
            $keys[] = 'warranties';
        }

        return Feature::whereIn('key', $keys)
            ->pluck('id')
            ->mapWithKeys(fn (int $id) => [$id => ['is_enabled' => true]])
            ->all();
    }
}
