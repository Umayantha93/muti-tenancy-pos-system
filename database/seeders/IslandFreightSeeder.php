<?php

namespace Database\Seeders;

use App\Models\BillPayment;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\DeliveryDriverMonth;
use App\Models\DeliveryLorry;
use App\Models\DeliveryOrder;
use App\Models\DeliveryRateBand;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\Feature;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Services\BillCalculator;
use App\Support\BranchContext;
use App\Support\BusinessTypes;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

class IslandFreightSeeder extends Seeder
{
    private const OWNER_EMAIL = 'owner@islandfreight.lk';

    public function run(): void
    {
        $tenant = $this->ensureTenant();
        $owner = User::query()
            ->where('tenant_id', $tenant->id)
            ->where('role', 'business_owner')
            ->first();
        if (! $owner) {
            return;
        }

        Auth::login($owner);
        BranchContext::set((int) Branch::defaultIdFor($tenant->id));

        try {
            DeliveryRateBand::seedDefaultsFor((int) $tenant->id);
            $this->seedSuppliers();
            $companies = $this->seedCompanies();
            $crew = $this->seedCrew();
            $lorries = $this->seedLorries();
            $this->seedDriverRates($crew);
            $this->seedOrders($owner, $companies, $crew, $lorries);
            $this->seedExpenses($owner);
            $this->call(IslandFreightPaymentsSeeder::class);
        } finally {
            Auth::logout();
            BranchContext::clear();
        }
    }

    private function ensureTenant(): Tenant
    {
        if (Feature::query()->doesntExist()) {
            $this->call(FeatureSeeder::class);
        }

        $tenant = Tenant::query()->where('owner_email', self::OWNER_EMAIL)->first();
        if (! $tenant) {
            $tenant = Tenant::query()->create([
                'business_name' => 'Island Freight',
                'business_type' => BusinessTypes::DELIVERY,
                'owner_name' => 'Freight Owner',
                'owner_phone' => '0774502100',
                'owner_phones' => [['label' => 'Primary', 'number' => '0774502100']],
                'owner_email' => self::OWNER_EMAIL,
                'contact_email' => self::OWNER_EMAIL,
                'contact_phone' => '0774502100',
                'contact_phones' => [['label' => 'Yard', 'number' => '0112502100']],
                'address' => 'No. 18, Orugodawatta Road, Colombo 14',
                'status' => 'active',
                'plan' => 'haul-pro',
                'payment_plan' => 'monthly',
                'plan_amount' => 18000,
                'bank_name' => 'Hatton National Bank',
                'bank_branch' => 'Peliyagoda',
                'bank_account_name' => 'Island Freight',
                'bank_account_number' => '003010245678',
                'show_bill_signatures' => true,
                'show_advance_payment' => true,
                'show_bank_details' => true,
                'advance_payment_percent' => 30,
            ]);
        } else {
            $tenant->update([
                'business_name' => 'Island Freight',
                'business_type' => BusinessTypes::DELIVERY,
                'status' => 'active',
                'plan' => 'haul-pro',
                'bank_name' => $tenant->bank_name ?: 'Hatton National Bank',
                'bank_branch' => $tenant->bank_branch ?: 'Peliyagoda',
                'bank_account_name' => $tenant->bank_account_name ?: 'Island Freight',
                'bank_account_number' => $tenant->bank_account_number ?: '003010245678',
                'show_bill_signatures' => true,
                'show_advance_payment' => true,
                'show_bank_details' => true,
            ]);
        }

        $keys = BusinessTypes::defaults(BusinessTypes::DELIVERY);
        $tenant->features()->sync(
            Feature::query()->whereIn('key', $keys)->pluck('id')
                ->mapWithKeys(fn (int $id) => [$id => ['is_enabled' => true]])
                ->all()
        );

        $branch = Branch::ensureDefault($tenant);
        User::query()->updateOrCreate(['email' => self::OWNER_EMAIL], [
            'tenant_id' => $tenant->id,
            'name' => 'Freight Owner',
            'password' => Hash::make('password'),
            'role' => 'business_owner',
            'status' => 'active',
            'home_branch_id' => $branch->id,
            'last_branch_id' => $branch->id,
        ]);

        return $tenant->fresh();
    }

    private function seedSuppliers(): void
    {
        $rows = [
            ['name' => 'Ceylon Petroleum', 'phone' => '0115455555', 'address' => 'Kolonnawa', 'notes' => 'Diesel'],
            ['name' => 'Peliyagoda Tyre House', 'phone' => '0112914400', 'address' => 'Peliyagoda', 'notes' => 'Lorry tyres'],
            ['name' => 'Orugodawatta Spares', 'phone' => '0112331188', 'address' => 'Colombo 14', 'notes' => 'Filters and batteries'],
        ];
        foreach ($rows as $row) {
            Supplier::query()->firstOrCreate(['phone' => $row['phone']], $row + ['active' => true]);
        }
    }

    /**
     * @return array<string, Customer>
     */
    private function seedCompanies(): array
    {
        $rows = [
            ['name' => 'Pettah Wholesale', 'phone' => '0776101001', 'address' => 'Main Street, Colombo 11'],
            ['name' => 'Kandy Hill Stores', 'phone' => '0776101002', 'address' => 'Dalada Veediya, Kandy'],
            ['name' => 'Galle Harbour Mills', 'phone' => '0776101003', 'address' => 'Harbour Road, Galle'],
            ['name' => 'Jaffna Traders', 'phone' => '0776101004', 'address' => 'Hospital Road, Jaffna'],
            ['name' => 'Negombo Fish Mart', 'phone' => '0776101005', 'address' => 'Lewis Place, Negombo'],
            ['name' => 'Kurunegala Agro', 'phone' => '0776101006', 'address' => 'Dambulla Road, Kurunegala'],
            ['name' => 'Matara Coir Works', 'phone' => '0776101007', 'address' => 'Beach Road, Matara'],
            ['name' => 'Anuradhapura Rice', 'phone' => '0776101008', 'address' => 'Maithripala Senanayake Mawatha'],
            ['name' => 'Batticaloa Stores', 'phone' => '0776101009', 'address' => 'Bar Road, Batticaloa'],
            ['name' => 'Ratnapura Gems Pack', 'phone' => '0776101010', 'address' => 'Main Street, Ratnapura'],
            ['name' => 'Kelaniya Hardware', 'phone' => '0776101011', 'address' => 'Kandy Road, Kelaniya'],
            ['name' => 'Wattala Cold Store', 'phone' => '0776101012', 'address' => 'Negombo Road, Wattala'],
            ['name' => 'Nuwara Eliya Tea', 'phone' => '0776101013', 'address' => 'Park Road, Nuwara Eliya'],
            ['name' => 'Trinco Cement Depot', 'phone' => '0776101014', 'address' => 'Dockyard Road, Trincomalee'],
            ['name' => 'Kalutara Rubber', 'phone' => '0776101015', 'address' => 'Galle Road, Kalutara'],
            ['name' => 'Dambulla Market', 'phone' => '0776101016', 'address' => 'Economic Centre, Dambulla'],
        ];

        $companies = [];
        foreach ($rows as $row) {
            $companies[$row['phone']] = Customer::query()->updateOrCreate(
                ['phone' => $row['phone']],
                ['name' => $row['name'], 'address' => $row['address']]
            );
        }

        return $companies;
    }

    /**
     * @return array<string, Employee>
     */
    private function seedCrew(): array
    {
        $rows = [
            ['name' => 'Nimal Perera', 'nic' => '198412301111', 'phone' => '0776202001', 'position' => 'Driver', 'salary' => 0, 'ot' => 250, 'fingerprint' => 'IF-FP-01'],
            ['name' => 'Suresh Fernando', 'nic' => '198812301112', 'phone' => '0776202002', 'position' => 'Driver', 'salary' => 0, 'ot' => 250, 'fingerprint' => 'IF-FP-02'],
            ['name' => 'Kamal Silva', 'nic' => '199012301113', 'phone' => '0776202003', 'position' => 'Driver', 'salary' => 0, 'ot' => 250, 'fingerprint' => 'IF-FP-03'],
            ['name' => 'Ruwan Jayasuriya', 'nic' => '199212301114', 'phone' => '0776202004', 'position' => 'Driver', 'salary' => 0, 'ot' => 250, 'fingerprint' => 'IF-FP-04'],
            ['name' => 'Fazil Rahman', 'nic' => '198712301115', 'phone' => '0776202005', 'position' => 'Driver', 'salary' => 0, 'ot' => 250, 'fingerprint' => 'IF-FP-05'],
            ['name' => 'Dinesh Kumar', 'nic' => '199412301116', 'phone' => '0776202006', 'position' => 'Driver', 'salary' => 0, 'ot' => 250, 'fingerprint' => 'IF-FP-06'],
            ['name' => 'Ajith Bandara', 'nic' => '199512301117', 'phone' => '0776202007', 'position' => 'Helper', 'salary' => 0, 'ot' => 180, 'fingerprint' => 'IF-FP-07'],
            ['name' => 'Pradeep Kumara', 'nic' => '199612301118', 'phone' => '0776202008', 'position' => 'Helper', 'salary' => 0, 'ot' => 180, 'fingerprint' => 'IF-FP-08'],
            ['name' => 'Samanthi Perera', 'nic' => '199712301119', 'phone' => '0776202009', 'position' => 'Helper', 'salary' => 0, 'ot' => 180, 'fingerprint' => 'IF-FP-09'],
            ['name' => 'Lahiru Madushan', 'nic' => '199812301120', 'phone' => '0776202010', 'position' => 'Helper', 'salary' => 0, 'ot' => 180, 'fingerprint' => 'IF-FP-10'],
        ];

        $crew = [];
        foreach ($rows as $row) {
            $crew[$row['name']] = Employee::query()->updateOrCreate(
                ['nic' => $row['nic']],
                [
                    'name' => $row['name'],
                    'phone' => $row['phone'],
                    'address' => 'Orugodawatta, Colombo 14',
                    'position' => $row['position'],
                    'base_salary' => 0,
                    'overtime_hourly_rate' => $row['ot'],
                    'fingerprint_id' => $row['fingerprint'],
                    'active' => true,
                ]
            );
        }

        return $crew;
    }

    /**
     * @return array<string, DeliveryLorry>
     */
    private function seedLorries(): array
    {
        $rows = [
            ['plate' => 'WP CAD-2101', 'body' => 'city', 'trunk' => '10.5', 'tons' => 1.5, 'km_per_litre' => 9, 'rate' => 550],
            ['plate' => 'WP CAE-3340', 'body' => 'box', 'trunk' => '14.5', 'tons' => 3.5, 'km_per_litre' => 7, 'rate' => 420],
            ['plate' => 'WP CAF-4482', 'body' => 'box', 'trunk' => '16.5', 'tons' => 5, 'km_per_litre' => 6, 'rate' => 420],
            ['plate' => 'WP LB-5518', 'body' => 'open', 'trunk' => '12.5', 'tons' => 2.5, 'km_per_litre' => 8, 'rate' => 380],
            ['plate' => 'WP LC-6624', 'body' => 'open', 'trunk' => '17.5', 'tons' => 6, 'km_per_litre' => 5.5, 'rate' => 380],
            ['plate' => 'WP CAT-7788', 'body' => 'heavy', 'trunk' => '20.5', 'tons' => 10, 'km_per_litre' => 4, 'rate' => 360],
        ];

        $lorries = [];
        foreach ($rows as $row) {
            $lorries[$row['plate']] = DeliveryLorry::query()->updateOrCreate(
                ['plate' => $row['plate']],
                [
                    'body' => $row['body'],
                    'trunk_ft' => $row['trunk'],
                    'capacity_ton' => $row['tons'],
                    'km_per_litre' => $row['km_per_litre'],
                    'rate_per_km' => $row['rate'],
                    'status' => 'available',
                    'revenue_license_on' => '2027-03-31',
                    'insurance_on' => '2027-06-30',
                ]
            );
        }

        return $lorries;
    }

    /**
     * @param  array<string, Employee>  $crew
     */
    private function seedDriverRates(array $crew): void
    {
        $drivers = array_values(array_filter($crew, fn (Employee $employee) => $employee->position === 'Driver'));
        foreach ([10, 11, 12] as $month) {
            foreach ($drivers as $index => $driver) {
                DeliveryDriverMonth::query()->updateOrCreate(
                    [
                        'employee_id' => $driver->id,
                        'year' => 2026,
                        'month' => $month,
                    ],
                    ['rate_per_km' => 18 + ($index % 3)]
                );
            }
        }
    }

    /**
     * @param  array<string, Customer>  $companies
     * @param  array<string, Employee>  $crew
     * @param  array<string, DeliveryLorry>  $lorries
     */
    private function seedOrders(User $owner, array $companies, array $crew, array $lorries): void
    {
        $phones = array_keys($companies);
        $plates = array_keys($lorries);
        $drivers = ['Nimal Perera', 'Suresh Fernando', 'Kamal Silva', 'Ruwan Jayasuriya', 'Fazil Rahman', 'Dinesh Kumar'];
        $helpers = ['Ajith Bandara', 'Pradeep Kumara', 'Samanthi Perera', 'Lahiru Madushan'];
        $routes = $this->routes();
        $start = Carbon::parse('2026-10-29');
        $methods = ['cash', 'bank_transfer', 'card', 'cash'];

        for ($i = 1; $i <= 36; $i++) {
            $route = $routes[($i - 1) % count($routes)];
            $date = $start->copy()->addDays((int) floor(($i - 1) * 59 / 35))->toDateString();
            $status = $i <= 24 ? 'settled' : ($i <= 32 ? 'completed' : 'completed');
            $paid = $i <= 24 ? 'full' : ($i <= 32 ? 0 : 'half');
            $this->writeOrder($owner, [
                'number' => 'DLV-'.str_pad((string) (2000 + $i), 4, '0', STR_PAD_LEFT),
                'company' => $phones[($i - 1) % count($phones)],
                'status' => $status,
                'date' => $date,
                'window' => $i % 2 === 0 ? 'Morning' : 'By evening',
                'route' => $route,
                'lorry' => $plates[($i - 1) % count($plates)],
                'driver' => $drivers[($i - 1) % count($drivers)],
                'helper' => $helpers[($i - 1) % count($helpers)],
                'paid' => $paid,
                'method' => $methods[($i - 1) % count($methods)],
                'loading' => $i % 5 === 0 ? 1500 : 0,
                'unloading' => $i % 5 === 0 ? 1500 : 0,
            ], $companies, $crew, $lorries);
        }

        $open = [
            ['number' => 'DLV-2037', 'status' => 'ongoing', 'date' => '2026-12-29', 'company' => $phones[0], 'lorry' => $plates[0], 'driver' => $drivers[0], 'helper' => $helpers[0], 'route' => $routes[0], 'paid' => 0],
            ['number' => 'DLV-2038', 'status' => 'ongoing', 'date' => '2026-12-29', 'company' => $phones[1], 'lorry' => $plates[1], 'driver' => $drivers[1], 'helper' => $helpers[1], 'route' => $routes[1], 'paid' => 0],
            ['number' => 'DLV-2039', 'status' => 'accepted', 'date' => '2026-12-30', 'company' => $phones[2], 'lorry' => $plates[2], 'driver' => $drivers[2], 'helper' => $helpers[2], 'route' => $routes[2], 'paid' => 0],
            ['number' => 'DLV-2040', 'status' => 'accepted', 'date' => '2026-12-31', 'company' => $phones[3], 'lorry' => $plates[3], 'driver' => $drivers[3], 'helper' => $helpers[3], 'route' => $routes[3], 'paid' => 0],
            ['number' => 'DLV-2041', 'status' => 'accepted', 'date' => '2027-01-02', 'company' => $phones[4], 'lorry' => $plates[4], 'driver' => $drivers[4], 'helper' => $helpers[0], 'route' => $routes[4], 'paid' => 0],
            ['number' => 'DLV-2042', 'status' => 'pending', 'date' => '2026-12-30', 'company' => $phones[5], 'route' => $routes[5], 'paid' => 0],
            ['number' => 'DLV-2043', 'status' => 'pending', 'date' => '2027-01-03', 'company' => $phones[6], 'route' => $routes[6], 'paid' => 0],
            ['number' => 'DLV-2044', 'status' => 'cancelled', 'date' => '2026-12-18', 'company' => $phones[7], 'route' => $routes[7], 'paid' => 0],
        ];

        foreach ($open as $row) {
            $this->writeOrder($owner, $row + ['window' => 'Morning', 'method' => 'cash', 'loading' => 0, 'unloading' => 0], $companies, $crew, $lorries);
        }
    }

    /**
     * @return list<array{pickup: string, pickup_address: string, drop: string, drop_address: string, km: float, cargo: string, pieces: int, tons: float, stop?: string}>
     */
    private function routes(): array
    {
        return [
            ['pickup' => 'Island Freight yard', 'pickup_address' => 'Orugodawatta, Colombo 14', 'drop' => 'Pettah', 'drop_address' => 'Main Street, Colombo 11', 'km' => 8, 'cargo' => 'Cartons', 'pieces' => 40, 'tons' => 0.8],
            ['pickup' => 'Island Freight yard', 'pickup_address' => 'Orugodawatta, Colombo 14', 'drop' => 'Negombo', 'drop_address' => 'Lewis Place, Negombo', 'km' => 38, 'cargo' => 'Ice boxes', 'pieces' => 24, 'tons' => 1.2],
            ['pickup' => 'Island Freight yard', 'pickup_address' => 'Orugodawatta, Colombo 14', 'drop' => 'Kandy', 'drop_address' => 'Goods Shed, Kandy', 'km' => 116, 'cargo' => 'Hardware', 'pieces' => 60, 'tons' => 2.4, 'stop' => 'Kadugannawa'],
            ['pickup' => 'Island Freight yard', 'pickup_address' => 'Orugodawatta, Colombo 14', 'drop' => 'Galle', 'drop_address' => 'Harbour Road, Galle', 'km' => 126, 'cargo' => 'Flour bags', 'pieces' => 80, 'tons' => 3.2],
            ['pickup' => 'Island Freight yard', 'pickup_address' => 'Orugodawatta, Colombo 14', 'drop' => 'Jaffna', 'drop_address' => 'Hospital Road, Jaffna', 'km' => 396, 'cargo' => 'Tea chests', 'pieces' => 50, 'tons' => 2.0, 'stop' => 'Anuradhapura'],
            ['pickup' => 'Island Freight yard', 'pickup_address' => 'Orugodawatta, Colombo 14', 'drop' => 'Kurunegala', 'drop_address' => 'Dambulla Road, Kurunegala', 'km' => 94, 'cargo' => 'Fertilizer', 'pieces' => 70, 'tons' => 3.5],
            ['pickup' => 'Island Freight yard', 'pickup_address' => 'Orugodawatta, Colombo 14', 'drop' => 'Matara', 'drop_address' => 'Beach Road, Matara', 'km' => 160, 'cargo' => 'Coir bales', 'pieces' => 36, 'tons' => 2.8],
            ['pickup' => 'Island Freight yard', 'pickup_address' => 'Orugodawatta, Colombo 14', 'drop' => 'Anuradhapura', 'drop_address' => 'New Town, Anuradhapura', 'km' => 205, 'cargo' => 'Rice bags', 'pieces' => 90, 'tons' => 4.5],
            ['pickup' => 'Island Freight yard', 'pickup_address' => 'Orugodawatta, Colombo 14', 'drop' => 'Batticaloa', 'drop_address' => 'Bar Road, Batticaloa', 'km' => 314, 'cargo' => 'Cement', 'pieces' => 120, 'tons' => 6.0],
            ['pickup' => 'Island Freight yard', 'pickup_address' => 'Orugodawatta, Colombo 14', 'drop' => 'Ratnapura', 'drop_address' => 'Main Street, Ratnapura', 'km' => 101, 'cargo' => 'Packing cases', 'pieces' => 18, 'tons' => 1.1],
            ['pickup' => 'Island Freight yard', 'pickup_address' => 'Orugodawatta, Colombo 14', 'drop' => 'Nuwara Eliya', 'drop_address' => 'Park Road, Nuwara Eliya', 'km' => 178, 'cargo' => 'Tea chests', 'pieces' => 44, 'tons' => 1.8, 'stop' => 'Nanu Oya'],
            ['pickup' => 'Island Freight yard', 'pickup_address' => 'Orugodawatta, Colombo 14', 'drop' => 'Dambulla', 'drop_address' => 'Economic Centre, Dambulla', 'km' => 148, 'cargo' => 'Vegetables', 'pieces' => 55, 'tons' => 2.2],
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, Customer>  $companies
     * @param  array<string, Employee>  $crew
     * @param  array<string, DeliveryLorry>  $lorries
     */
    private function writeOrder(User $owner, array $row, array $companies, array $crew, array $lorries): void
    {
        if (DeliveryOrder::query()->where('number', $row['number'])->exists()) {
            return;
        }

        $route = $row['route'];
        $band = $this->bandFor((float) $route['km']);
        $lorry = isset($row['lorry']) ? $lorries[$row['lorry']] : null;
        $driven = in_array($row['status'], ['ongoing', 'completed', 'settled'], true);

        $order = DeliveryOrder::query()->create([
            'number' => $row['number'],
            'customer_id' => $companies[$row['company']]->id,
            'status' => $row['status'],
            'scheduled_on' => $row['date'],
            'window_label' => $row['window'] ?? null,
            'pickup_name' => $route['pickup'],
            'pickup_address' => $route['pickup_address'],
            'drop_name' => $route['drop'],
            'drop_address' => $route['drop_address'],
            'distance_km' => $route['km'],
            'rate_per_km' => $band['rate'],
            'band_key' => $band['key'],
            'loading_charge' => $row['loading'] ?? 0,
            'unloading_charge' => $row['unloading'] ?? 0,
            'notes' => $route['cargo'].' to '.$route['drop'],
            'created_by' => $owner->id,
        ]);

        if (! empty($route['stop'])) {
            $order->stops()->create(['sort' => 1, 'name' => $route['stop']]);
        }
        $order->cargo()->create([
            'description' => $route['cargo'],
            'pieces' => $route['pieces'],
            'weight_ton' => $route['tons'],
        ]);

        if ($lorry) {
            $km = $driven ? (float) $route['km'] : 0;
            $assignment = $order->assignments()->create([
                'delivery_lorry_id' => $lorry->id,
                'cargo_note' => $route['cargo'],
                'actual_km' => $km,
                'batta' => $driven ? 1500 : 0,
                'company_pays_batta' => $driven && ((int) substr((string) $row['number'], -1) % 2 === 0),
                'advance' => $driven ? 500 : 0,
                'fuel_amount' => $driven ? round($km / max(1, (float) $lorry->km_per_litre) * 340, 2) : 0,
                'fuel_is_lump' => true,
                'company_pays_fuel' => false,
                'hours_worked' => $driven ? min(14, 4 + ($route['km'] / 40)) : null,
                'ot_hourly_rate' => 250,
                'toll' => $route['km'] > 80 ? 400 : 0,
            ]);
            $driverRate = 18 + (array_search($row['driver'], ['Nimal Perera', 'Suresh Fernando', 'Kamal Silva', 'Ruwan Jayasuriya', 'Fazil Rahman', 'Dinesh Kumar'], true) % 3);
            $assignment->crew()->create([
                'employee_id' => $crew[$row['driver']]->id,
                'role' => 'driver',
                'charge_per_km' => $driven ? $driverRate : 0,
                'charge' => $driven ? round($km * $driverRate, 2) : 0,
            ]);
            if (! empty($row['helper'])) {
                $assignment->crew()->create([
                    'employee_id' => $crew[$row['helper']]->id,
                    'role' => 'helper',
                    'charge' => 1200,
                ]);
            }
        }

        if (in_array($row['status'], ['pending', 'draft', 'cancelled'], true)) {
            return;
        }

        $order->syncBill();
        $bill = $order->fresh()->bill;
        if (! $bill) {
            return;
        }

        $due = (float) $bill->balance_due;
        $paid = $row['paid'] ?? 0;
        if ($paid === 'full') {
            $paid = $due;
        } elseif ($paid === 'half') {
            $paid = round($due / 2, 2);
        }
        if ((float) $paid > 0) {
            BillPayment::query()->create([
                'bill_id' => $bill->id,
                'amount' => $paid,
                'method' => $row['method'] ?? 'cash',
                'reference' => 'PAY-'.$row['number'],
                'paid_at' => $row['date'].' 17:30:00',
                'received_by' => $owner->id,
            ]);
            app(BillCalculator::class)->recalculate($bill->fresh());
        }
    }

    /**
     * @return array{key: string, rate: float}
     */
    private function bandFor(float $km): array
    {
        return match (true) {
            $km <= 20 => ['key' => 'city', 'rate' => 550],
            $km <= 80 => ['key' => 'regional', 'rate' => 380],
            $km <= 200 => ['key' => 'outstation', 'rate' => 420],
            default => ['key' => 'long_haul', 'rate' => 360],
        };
    }

    private function seedExpenses(User $owner): void
    {
        $rows = [
            ['category' => 'Yard', 'description' => 'October yard rent', 'amount' => 75000, 'date' => '2026-10-31'],
            ['category' => 'Yard', 'description' => 'November yard rent', 'amount' => 75000, 'date' => '2026-11-30'],
            ['category' => 'Yard', 'description' => 'December yard rent', 'amount' => 75000, 'date' => '2026-12-28'],
            ['category' => 'Fuel', 'description' => 'October diesel fill', 'amount' => 186000, 'date' => '2026-11-02'],
            ['category' => 'Fuel', 'description' => 'November diesel fill', 'amount' => 204500, 'date' => '2026-12-01'],
            ['category' => 'Fuel', 'description' => 'December diesel fill', 'amount' => 168000, 'date' => '2026-12-22'],
            ['category' => 'Maintenance', 'description' => 'WP CAT-7788 tyre set', 'amount' => 92000, 'date' => '2026-11-14'],
            ['category' => 'Maintenance', 'description' => 'WP CAE-3340 service', 'amount' => 28500, 'date' => '2026-12-09'],
            ['category' => 'Utilities', 'description' => 'November yard electricity', 'amount' => 14200, 'date' => '2026-11-18'],
            ['category' => 'Utilities', 'description' => 'December yard electricity', 'amount' => 13800, 'date' => '2026-12-18'],
            ['category' => 'Insurance', 'description' => 'Fleet insurance instalment', 'amount' => 64000, 'date' => '2026-11-07'],
        ];

        foreach ($rows as $row) {
            Expense::query()->firstOrCreate(
                ['description' => $row['description'], 'expense_date' => $row['date']],
                [
                    'category' => $row['category'],
                    'amount' => $row['amount'],
                    'created_by' => $owner->id,
                    'updated_by' => $owner->id,
                ]
            );
        }
    }
}
