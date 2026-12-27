<?php

namespace Database\Seeders;

use App\Models\Bill;
use App\Models\BillItem;
use App\Models\BillPayment;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\Feature;
use App\Models\LaborCategory;
use App\Models\LaborItem;
use App\Models\Part;
use App\Models\ServiceAddon;
use App\Models\StockReceipt;
use App\Models\StockReceiptItem;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\BillCalculator;
use App\Support\BranchContext;
use App\Support\BusinessTypes;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class MrPaintSeeder extends Seeder
{
    private const OWNER_EMAIL = 'owner@paint.lk';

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
            $suppliers = $this->seedSuppliers();
            $parts = $this->seedPaintStock();
            $this->seedCreditInventory($owner, $suppliers, $parts);
            $this->seedEmployees();
            $customers = $this->seedCustomers();
            $vehicles = $this->seedVehicles($customers);
            $labor = $this->laborByName((int) $tenant->id);
            $this->seedJobs($owner, $customers, $vehicles, $parts, $labor);
            $this->seedShopExpenses($owner);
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
                'business_name' => 'One Stop Auto Mobile',
                'business_type' => BusinessTypes::PAINT,
                'owner_name' => 'Paint Owner',
                'owner_phone' => '0773004005',
                'owner_phones' => [['label' => 'Primary', 'number' => '0773004005']],
                'owner_email' => self::OWNER_EMAIL,
                'contact_email' => self::OWNER_EMAIL,
                'contact_phone' => '0773004005',
                'contact_phones' => [['label' => 'Business', 'number' => '0773004005']],
                'address' => 'No. 48, Baseline Road, Colombo 09',
                'status' => 'active',
                'plan' => 'paint-pro',
                'payment_plan' => 'monthly',
                'plan_amount' => 15000,
                'bank_name' => 'Commercial Bank',
                'bank_branch' => 'Borella',
                'bank_account_name' => 'One Stop Auto Mobile',
                'bank_account_number' => '8001234567',
                'show_bill_signatures' => true,
                'show_advance_payment' => true,
                'show_bank_details' => true,
                'advance_payment_percent' => 40,
            ]);
        } else {
            $tenant->update([
                'business_name' => 'One Stop Auto Mobile',
                'business_type' => BusinessTypes::PAINT,
                'status' => 'active',
                'plan' => 'paint-pro',
                'bank_name' => $tenant->bank_name ?: 'Commercial Bank',
                'bank_branch' => $tenant->bank_branch ?: 'Borella',
                'bank_account_name' => $tenant->bank_account_name ?: 'One Stop Auto Mobile',
                'bank_account_number' => $tenant->bank_account_number ?: '8001234567',
                'show_bill_signatures' => true,
                'show_advance_payment' => true,
                'show_bank_details' => true,
            ]);
        }

        $keys = BusinessTypes::featuresForType(BusinessTypes::PAINT);
        $tenant->features()->sync(
            Feature::query()->whereIn('key', $keys)->pluck('id')
                ->mapWithKeys(fn (int $id) => [$id => ['is_enabled' => true]])
                ->all()
        );

        $branch = Branch::ensureDefault($tenant);
        ServiceAddon::seedDefaultsFor((int) $tenant->id, BusinessTypes::PAINT);
        LaborCategory::seedDefaultsFor((int) $tenant->id, BusinessTypes::PAINT);

        User::query()->updateOrCreate(['email' => self::OWNER_EMAIL], [
            'tenant_id' => $tenant->id,
            'name' => 'Paint Owner',
            'password' => Hash::make('password'),
            'role' => 'business_owner',
            'status' => 'active',
            'home_branch_id' => $branch->id,
            'last_branch_id' => $branch->id,
        ]);

        return $tenant->fresh();
    }

    /**
     * @return array<string, Supplier>
     */
    private function seedSuppliers(): array
    {
        $houses = [
            ['Nippon Paint Lanka', '0112867700', 'Kelaniya', 'Base coats, primer, thinner, hardener'],
            ['Sikkens Colombo', '0112780450', 'Colombo 10', 'Clear coat and metallic colours'],
            ['3M Lanka', '0112694411', 'Colombo 09', 'Filler, bumper primer, booth consumables'],
        ];
        $suppliers = [];
        foreach ($houses as [$name, $phone, $address, $notes]) {
            $suppliers[$name] = Supplier::query()->updateOrCreate(
                ['name' => $name],
                [
                    'phone' => $phone,
                    'address' => $address,
                    'notes' => $notes,
                    'active' => true,
                ],
            );
        }

        return $suppliers;
    }

    /**
     * Paint is stocked in millilitres. Opening qty stays 0 until supplier credit receipts land.
     *
     * @return array<string, Part>
     */
    private function seedPaintStock(): array
    {
        $catalog = [
            ['name' => '2K primer grey', 'sku' => 'OSA-PRM', 'brand' => 'Nippon', 'type' => 'Primer', 'price' => 22, 'cost_price' => 12],
            ['name' => 'HS clear coat', 'sku' => 'OSA-CLR', 'brand' => 'Sikkens', 'type' => 'Clear', 'price' => 38, 'cost_price' => 20],
            ['name' => 'Thinner 2K', 'sku' => 'OSA-THN', 'brand' => 'Nippon', 'type' => 'Thinner', 'price' => 8, 'cost_price' => 4],
            ['name' => '2K hardener', 'sku' => 'OSA-HRD', 'brand' => 'Nippon', 'type' => 'Hardener', 'price' => 18, 'cost_price' => 10],
            ['name' => 'White 2K base', 'sku' => 'OSA-WHT', 'brand' => 'Nippon', 'type' => 'Base', 'price' => 28, 'cost_price' => 16],
            ['name' => 'Black 2K base', 'sku' => 'OSA-BLK', 'brand' => 'Nippon', 'type' => 'Base', 'price' => 26, 'cost_price' => 15],
            ['name' => 'Silver metallic', 'sku' => 'OSA-SLV', 'brand' => 'Sikkens', 'type' => 'Base', 'price' => 42, 'cost_price' => 24],
            ['name' => 'Candy red', 'sku' => 'OSA-RED', 'brand' => 'Sikkens', 'type' => 'Base', 'price' => 48, 'cost_price' => 28],
            ['name' => 'Pearl white', 'sku' => 'OSA-PRL', 'brand' => 'Sikkens', 'type' => 'Base', 'price' => 46, 'cost_price' => 26],
            ['name' => 'Body filler', 'sku' => 'OSA-FIL', 'brand' => '3M', 'type' => 'Filler', 'price' => 6, 'cost_price' => 3],
            ['name' => 'Plastic bumper primer', 'sku' => 'OSA-BMP', 'brand' => '3M', 'type' => 'Primer', 'price' => 20, 'cost_price' => 11],
            ['name' => 'Blue 2K base', 'sku' => 'OSA-BLU', 'brand' => 'Nippon', 'type' => 'Base', 'price' => 30, 'cost_price' => 17],
        ];

        $parts = [];
        foreach ($catalog as $row) {
            $part = Part::query()->firstOrCreate(
                ['name' => $row['name']],
                [
                    ...$row,
                    'stock_qty' => 0,
                    'stock_unit' => 'ml',
                    'description' => 'Stocked in millilitres',
                ],
            );
            if ($part->stock_unit !== 'ml') {
                $part->update(['stock_unit' => 'ml', 'description' => 'Stocked in millilitres']);
            }
            $parts[$row['name']] = $part->fresh();
        }

        return $parts;
    }

    /**
     * @param  array<string, Supplier>  $suppliers
     * @param  array<string, Part>  $parts
     */
    private function seedCreditInventory(User $owner, array $suppliers, array $parts): void
    {
        $purchases = [
            [
                'invoice' => 'OSA-GRN-1001',
                'supplier' => 'Nippon Paint Lanka',
                'date' => now()->subDays(18)->toDateString(),
                'due' => now()->addDays(12)->toDateString(),
                'lines' => [
                    ['2K primer grey', 25000, 12],
                    ['Thinner 2K', 40000, 4],
                    ['2K hardener', 18000, 10],
                    ['White 2K base', 22000, 16],
                    ['Black 2K base', 18000, 15],
                    ['Blue 2K base', 12000, 17],
                ],
            ],
            [
                'invoice' => 'OSA-GRN-1002',
                'supplier' => 'Sikkens Colombo',
                'date' => now()->subDays(14)->toDateString(),
                'due' => now()->addDays(16)->toDateString(),
                'lines' => [
                    ['HS clear coat', 30000, 20],
                    ['Silver metallic', 16000, 24],
                    ['Candy red', 12000, 28],
                    ['Pearl white', 12000, 26],
                ],
            ],
            [
                'invoice' => 'OSA-GRN-1003',
                'supplier' => '3M Lanka',
                'date' => now()->subDays(10)->toDateString(),
                'due' => now()->addDays(20)->toDateString(),
                'lines' => [
                    ['Body filler', 20000, 3],
                    ['Plastic bumper primer', 14000, 11],
                ],
            ],
        ];

        foreach ($purchases as $purchase) {
            if (StockReceipt::query()->where('invoice_number', $purchase['invoice'])->exists()) {
                continue;
            }

            $amount = 0.0;
            $received = [];
            foreach ($purchase['lines'] as [$name, $qty, $unitCost]) {
                $part = $parts[$name];
                $part->returnStock($qty);
                $amount += $qty * $unitCost;
                $received[] = [$part->fresh(), $qty, $unitCost];
            }

            $supplier = $suppliers[$purchase['supplier']];
            $expense = Expense::query()->create([
                'category' => 'inventory',
                'description' => 'Stock purchase on credit: '.$purchase['invoice'],
                'amount' => round($amount, 2),
                'amount_paid' => 0,
                'expense_date' => $purchase['date'],
                'payment_status' => Expense::STATUS_CREDIT,
                'due_date' => $purchase['due'],
                'settled_at' => null,
                'supplier_id' => $supplier->id,
                'created_by' => $owner->id,
            ]);

            $count = StockReceipt::query()->count() + 1;
            $receipt = StockReceipt::query()->create([
                'supplier_id' => $supplier->id,
                'expense_id' => $expense->id,
                'receipt_number' => 'GRN-'.str_pad((string) $count, 4, '0', STR_PAD_LEFT),
                'invoice_number' => $purchase['invoice'],
                'received_at' => $purchase['date'],
                'payment_status' => 'credit',
                'due_date' => $purchase['due'],
            ]);

            foreach ($received as [$part, $qty, $unitCost]) {
                StockReceiptItem::query()->create([
                    'stock_receipt_id' => $receipt->id,
                    'item_type' => 'part',
                    'part_id' => $part->id,
                    'quantity' => $qty,
                    'unit_cost' => $unitCost,
                ]);
            }

            $expense->update(['stock_receipt_id' => $receipt->id]);
        }
    }

    private function seedEmployees(): void
    {
        $staff = [
            ['Janaka Silva', '198930100145', '0773012001', 'Painter', 85000, 800, 'OSA-FP-01'],
            ['Roshan Peiris', '199530100246', '0773012002', 'Prep', 60000, 550, 'OSA-FP-02'],
            ['Dilshan Fernando', '199230100347', '0773012003', 'Polisher', 65000, 600, 'OSA-FP-03'],
        ];
        foreach ($staff as [$name, $nic, $phone, $position, $salary, $ot, $fingerprint]) {
            Employee::query()->firstOrCreate(
                ['nic' => $nic],
                [
                    'name' => $name,
                    'phone' => $phone,
                    'position' => $position,
                    'base_salary' => $salary,
                    'overtime_hourly_rate' => $ot,
                    'fingerprint_id' => $fingerprint,
                    'active' => true,
                ],
            );
        }
    }

    /**
     * @return array<string, Customer>
     */
    private function seedCustomers(): array
    {
        $people = [
            ['Harsha Wickramasinghe', '0773011001', 'Borella'],
            ['Nimali Jayasinghe', '0773011002', 'Rajagiriya'],
            ['Suresh Fernando', '0773011003', 'Dematagoda'],
            ['Amara Silva', '0773011004', 'Nugegoda'],
            ['Kasun Perera', '0773011005', 'Maharagama'],
            ['Ishara Jayasuriya', '0773011006', 'Kottawa'],
            ['Sanduni Fernando', '0773011007', 'Dehiwala'],
            ['Ruwan Jayawardena', '0773011008', 'Battaramulla'],
            ['Dilani Perera', '0773011009', 'Mount Lavinia'],
            ['Chaminda Rathnayake', '0773011010', 'Kaduwela'],
            ['Fathima Rizwan', '0773011011', 'Wellawatte'],
            ['Nuwan Dissanayake', '0773011012', 'Malabe'],
            ['Tharushi Gunasekara', '0773011013', 'Piliyandala'],
            ['Asanka Wijesinghe', '0773011014', 'Homagama'],
            ['Malsha Cooray', '0773011015', 'Moratuwa'],
            ['Pradeep Alwis', '0773011016', 'Kelaniya'],
            ['Hasini Mendis', '0773011017', 'Wattala'],
            ['Lahiru Bandara', '0773011018', 'Kadawatha'],
            ['Oshadi Peiris', '0773011019', 'Nawala'],
            ['Janith Abeysekara', '0773011020', 'Kohuwala'],
        ];

        $customers = [];
        foreach ($people as [$name, $phone, $address]) {
            $customers[$phone] = Customer::query()->firstOrCreate(
                ['phone' => $phone],
                ['name' => $name, 'address' => $address],
            );
        }

        return $customers;
    }

    /**
     * @param  array<string, Customer>  $customers
     * @return array<string, Vehicle>
     */
    private function seedVehicles(array $customers): array
    {
        $fleet = [
            ['0773011001', 'WP CAR-5520', 'OSA-CHS-5520', 'Toyota', 'Axio', 2016],
            ['0773011002', 'WP KB-7712', 'OSA-CHS-7712', 'Honda', 'Grace', 2017],
            ['0773011003', 'WP CAP-2291', 'OSA-CHS-2291', 'Suzuki', 'Swift', 2015],
            ['0773011004', 'CAA-4521', 'OSA-CHS-4521', 'Toyota', 'Aqua', 2018],
            ['0773011005', 'CAB-8832', 'OSA-CHS-8832', 'Honda', 'Vezel', 2019],
            ['0773011006', 'CAC-1109', 'OSA-CHS-1109', 'Suzuki', 'WagonR', 2020],
            ['0773011007', 'CAD-7744', 'OSA-CHS-7744', 'Nissan', 'Leaf', 2021],
            ['0773011008', 'CAE-2210', 'OSA-CHS-2210', 'Toyota', 'Premio', 2017],
            ['0773011009', 'CAF-9901', 'OSA-CHS-9901', 'BMW', '320i', 2016],
            ['0773011010', 'CAG-3344', 'OSA-CHS-3344', 'Toyota', 'Prius', 2015],
            ['0773011011', 'CAH-6677', 'OSA-CHS-6677', 'Honda', 'Fit', 2018],
            ['0773011012', 'CAI-1288', 'OSA-CHS-1288', 'Nissan', 'X-Trail', 2019],
            ['0773011013', 'CAJ-5402', 'OSA-CHS-5402', 'Suzuki', 'Alto', 2020],
            ['0773011014', 'CAK-7815', 'OSA-CHS-7815', 'Toyota', 'Allion', 2014],
            ['0773011015', 'CAL-9033', 'OSA-CHS-9033', 'Mazda', 'Axela', 2016],
            ['0773011016', 'CAM-2164', 'OSA-CHS-2164', 'Mitsubishi', 'Lancer', 2013],
            ['0773011017', 'CAN-4750', 'OSA-CHS-4750', 'Kia', 'Sportage', 2018],
            ['0773011018', 'CAO-6621', 'OSA-CHS-6621', 'Hyundai', 'Tucson', 2017],
            ['0773011019', 'CAP-8190', 'OSA-CHS-8190', 'Mercedes', 'C200', 2015],
            ['0773011020', 'CAQ-3478', 'OSA-CHS-3478', 'Toyota', 'CHR', 2020],
        ];

        $vehicles = [];
        foreach ($fleet as [$phone, $plate, $chassis, $make, $model, $year]) {
            $vehicles[$plate] = Vehicle::query()->updateOrCreate(
                ['chassis_number' => $chassis],
                [
                    'customer_id' => $customers[$phone]->id,
                    'number_plate' => $plate,
                    'make' => $make,
                    'model' => $model,
                    'year' => $year,
                ],
            );
        }

        return $vehicles;
    }

    /**
     * @return array<string, LaborItem>
     */
    private function laborByName(int $tenantId): array
    {
        return LaborItem::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->get()
            ->keyBy('name')
            ->all();
    }

    /**
     * @param  array<string, Customer>  $customers
     * @param  array<string, Vehicle>  $vehicles
     * @param  array<string, Part>  $parts
     * @param  array<string, LaborItem>  $labor
     */
    private function seedJobs(User $owner, array $customers, array $vehicles, array $parts, array $labor): void
    {
        $calculator = app(BillCalculator::class);
        $phones = array_keys($customers);
        $plates = array_keys($vehicles);
        $panels = ['Front bumper', 'Rear bumper', 'Bonnet', 'Driver door', 'Passenger door', 'Rear door', 'Front left wing', 'Rear quarter', 'Roof', 'Alloys'];
        $colours = [
            ['White 2K base', 'Aqua white'],
            ['Black 2K base', 'Solid black'],
            ['Silver metallic', 'Silver metallic'],
            ['Candy red', 'Candy red'],
            ['Pearl white', 'Pearl white'],
            ['Blue 2K base', 'Ocean blue'],
        ];
        $progress = ['received', 'preparing', 'painting', 'drying', 'finishing', 'complete'];
        $methods = ['cash', 'card', 'bank_transfer'];

        for ($i = 1; $i <= 40; $i++) {
            $suffix = str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            $number = 'JOB-OSA-'.$suffix;
            if (Bill::query()->where('bill_number', $number)->exists()) {
                continue;
            }

            $phone = $phones[($i - 1) % 20];
            $plate = $plates[($i - 1) % 20];
            [$base, $colourName] = $colours[($i - 1) % count($colours)];
            $panel = $panels[($i - 1) % count($panels)];
            $date = now()->subDays(41 - $i)->toDateString();
            $payMode = $i <= 16 ? 'full' : ($i <= 28 ? 0.4 : 0);
            $close = $i <= 12;
            $oweIn = $i > 32 ? now()->addDays($i - 30)->toDateString() : null;

            $this->paintJob($owner, $calculator, $parts, $labor, [
                'number' => $number,
                'date' => $date,
                'customer' => $customers[$phone],
                'vehicle' => $vehicles[$plate],
                'notes' => $panel.' respray — '.$colourName,
                'panel' => $panel,
                'base' => $base,
                'pay' => $payMode,
                'method' => $methods[$i % 3],
                'close' => $close,
                'owe_in' => $oweIn,
                'progress' => $close ? 'complete' : $progress[$i % 5],
                'metallic' => in_array($base, ['Silver metallic', 'Candy red', 'Pearl white'], true),
            ]);
        }
    }

    /**
     * @param  array<string, Part>  $parts
     * @param  array<string, LaborItem>  $labor
     * @param  array<string, mixed>  $job
     */
    private function paintJob(User $owner, BillCalculator $calculator, array $parts, array $labor, array $job): void
    {
        $bill = Bill::query()->create([
            'bill_number' => $job['number'],
            'customer_id' => $job['customer']->id,
            'vehicle_id' => $job['vehicle']->id,
            'admission_date' => $job['date'],
            'odometer' => 32000 + ((int) substr($job['number'], -2) * 860),
            'notes' => $job['notes'],
            'job_kind' => Bill::JOB_KIND_PAINT,
            'paint_mode' => Bill::PAINT_MODE_PANEL,
            'progress_step' => $job['progress'],
            'created_by' => $owner->id,
            'updated_by' => $owner->id,
        ]);

        $groupId = (string) Str::uuid();
        $laborLines = $job['metallic']
            ? [['Masking', 1.0], ['Primer spray', 1.0], ['Metallic / pearl', 2.0], ['Clear coat', 1.5], ['Polish', 1.0]]
            : [['Masking', 1.0], ['Primer spray', 1.0], ['Base coat', 1.5], ['Clear coat', 1.5], ['Quality check', 0.5]];

        foreach ($laborLines as [$name, $hours]) {
            $item = $labor[$name] ?? null;
            if (! $item) {
                continue;
            }
            $unit = (float) $item->hourly_rate;
            BillItem::query()->create([
                'bill_id' => $bill->id,
                'type' => 'labor',
                'labor_item_id' => $item->id,
                'panel_group_id' => $groupId,
                'panel_name' => $job['panel'],
                'description' => $item->name,
                'quantity' => $hours,
                'unit_price' => $unit,
                'line_total' => round($unit * $hours, 2),
            ]);
        }

        $materials = [
            [$job['panel'] === 'Front bumper' || $job['panel'] === 'Rear bumper' ? 'Plastic bumper primer' : '2K primer grey', 180],
            [$job['base'], 220],
            ['HS clear coat', 200],
            ['2K hardener', 80],
            ['Thinner 2K', 120],
        ];
        if (in_array($job['panel'], ['Bonnet', 'Roof', 'Driver door'], true)) {
            $materials[] = ['Body filler', 160];
        }

        foreach ($materials as [$name, $qty]) {
            $part = $parts[$name] ?? null;
            if (! $part) {
                continue;
            }
            $part->refresh();
            $part->takeStock((int) $qty, $bill->branch_id);
            $unit = (float) $part->price;
            BillItem::query()->create([
                'bill_id' => $bill->id,
                'type' => 'part',
                'part_id' => $part->id,
                'panel_group_id' => $groupId,
                'panel_name' => $job['panel'],
                'description' => $part->name,
                'quantity' => $qty,
                'unit_price' => $unit,
                'line_total' => round($unit * $qty, 2),
                'purchase_unit_cost' => $part->cost_price,
                'shop_use' => true,
            ]);
        }

        $bill = $calculator->recalculate($bill);
        $pay = $job['pay'];
        $amount = $pay === 'full'
            ? (float) $bill->subtotal
            : round((float) $bill->subtotal * (float) $pay, 2);

        if (! empty($job['owe_in'])) {
            $bill->update([
                'status' => 'owe_in',
                'owe_in_due_date' => $job['owe_in'],
                'updated_by' => $owner->id,
            ]);
            $bill = $bill->fresh();
        }

        if ($amount > 0) {
            BillPayment::query()->create([
                'bill_id' => $bill->id,
                'amount' => $amount,
                'method' => $job['method'],
                'paid_at' => now()->parse($job['date'])->setTime(15, 30),
                'received_by' => $owner->id,
            ]);
            $bill = $calculator->recalculate($bill->fresh());
        }

        if (! empty($job['close']) && (float) $bill->balance_due <= 0) {
            $bill->update([
                'status' => 'closed',
                'closed_at' => now()->parse($job['date'])->setTime(17, 0),
                'updated_by' => $owner->id,
            ]);
        }
    }

    private function seedShopExpenses(User $owner): void
    {
        $paid = [
            ['rent', 'Booth rent', 85000, now()->startOfMonth()->addDays(1)->toDateString()],
            ['utilities', 'Electricity — spray booth', 24600, now()->startOfMonth()->addDays(4)->toDateString()],
            ['maintenance', 'Compressor service', 18500, now()->startOfMonth()->addDays(8)->toDateString()],
        ];
        foreach ($paid as [$category, $description, $amount, $date]) {
            Expense::query()->updateOrCreate(
                ['description' => $description, 'expense_date' => $date],
                [
                    'category' => $category,
                    'amount' => $amount,
                    'amount_paid' => $amount,
                    'payment_status' => Expense::STATUS_PAID,
                    'settled_at' => $date,
                    'created_by' => $owner->id,
                ],
            );
        }
    }
}
