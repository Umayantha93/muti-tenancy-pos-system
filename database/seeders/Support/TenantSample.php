<?php

namespace Database\Seeders\Support;

use App\Models\Bill;
use App\Models\BillItem;
use App\Models\BillPayment;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\DeliveryLorry;
use App\Models\DeliveryOrder;
use App\Models\DeliveryRateBand;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\Part;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\BillCalculator;
use App\Support\BranchContext;
use Illuminate\Support\Facades\Auth;

/**
 * Writes the operating records for one already-created tenant.
 * Callers own the sample rows. This class only persists them.
 */
class TenantSample
{
    /** @var array<string, Customer> */
    private array $customers = [];

    /** @var array<string, Vehicle> */
    private array $vehicles = [];

    /** @var array<string, Part> */
    private array $parts = [];

    /** @var array<string, Product> */
    private array $products = [];

    /** @var array<string, Employee> */
    private array $employees = [];

    public function __construct(private User $owner, private Tenant $tenant) {}

    public static function forOwner(string $email): self
    {
        $owner = User::query()->where('email', $email)->firstOrFail();
        Auth::login($owner);
        BranchContext::set((int) Branch::defaultIdFor((int) $owner->tenant_id));

        return new self($owner, $owner->tenant);
    }

    public function finish(): void
    {
        Auth::logout();
        BranchContext::clear();
    }

    /**
     * @param  list<array{name: string, phone: string, address?: string, contact?: string, notes?: string}>  $rows
     */
    public function suppliers(array $rows): void
    {
        foreach ($rows as $row) {
            Supplier::query()->create([
                'name' => $row['name'],
                'phone' => $row['phone'],
                'address' => $row['address'] ?? null,
                'contact_person' => $row['contact'] ?? null,
                'notes' => $row['notes'] ?? null,
                'active' => true,
            ]);
        }
    }

    /**
     * @param  list<array{name: string, phone: string, address?: string}>  $rows
     */
    public function customers(array $rows): void
    {
        foreach ($rows as $row) {
            $this->customers[$row['phone']] = Customer::query()->create([
                'name' => $row['name'],
                'phone' => $row['phone'],
                'address' => $row['address'] ?? null,
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    public function vehicles(array $rows): void
    {
        foreach ($rows as $row) {
            $customer = $this->customers[$row['phone']];
            $this->vehicles[$row['plate']] = Vehicle::query()->create([
                'customer_id' => $customer->id,
                'asset_kind' => $row['asset_kind'] ?? 'vehicle',
                'appliance_type' => $row['appliance_type'] ?? null,
                'site_type' => $row['site_type'] ?? null,
                'number_plate' => $row['plate'],
                'chassis_number' => $row['chassis'],
                'make' => $row['make'] ?? null,
                'model' => $row['model'] ?? null,
                'year' => $row['year'] ?? null,
                'fault_description' => $row['fault'] ?? null,
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    public function parts(array $rows): void
    {
        foreach ($rows as $row) {
            $this->parts[$row['name']] = Part::query()->create([
                'name' => $row['name'],
                'sku' => $row['sku'],
                'brand' => $row['brand'] ?? null,
                'type' => $row['type'] ?? null,
                'price' => $row['price'],
                'cost_price' => $row['cost'],
                'stock_qty' => $row['qty'],
                'stock_unit' => 'qty',
                'description' => $row['note'] ?? null,
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    public function products(array $rows): void
    {
        foreach ($rows as $row) {
            $this->products[$row['sku']] = Product::query()->create([
                'name' => $row['name'],
                'sku' => $row['sku'],
                'category' => $row['category'],
                'size' => $row['size'] ?? null,
                'color' => $row['color'] ?? null,
                'price' => $row['price'],
                'cost_price' => $row['cost'],
                'stock_qty' => $row['qty'],
                'active' => true,
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    public function employees(array $rows): void
    {
        foreach ($rows as $row) {
            $this->employees[$row['name']] = Employee::query()->create([
                'name' => $row['name'],
                'nic' => $row['nic'],
                'phone' => $row['phone'],
                'position' => $row['position'],
                'base_salary' => $row['salary'],
                'overtime_hourly_rate' => $row['ot'] ?? 0,
                'fingerprint_id' => $row['fingerprint'],
                'active' => true,
            ]);
        }
    }

    /**
     * @param  list<array{category: string, description: string, amount: float|int, date: string}>  $rows
     */
    public function expenses(array $rows): void
    {
        foreach ($rows as $row) {
            Expense::query()->create([
                'category' => $row['category'],
                'description' => $row['description'],
                'amount' => $row['amount'],
                'expense_date' => $row['date'],
                'created_by' => $this->owner->id,
                'updated_by' => $this->owner->id,
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    public function jobs(array $rows): void
    {
        $calculator = app(BillCalculator::class);
        foreach ($rows as $row) {
            $customer = $this->customers[$row['customer']];
            $vehicle = isset($row['vehicle']) ? $this->vehicles[$row['vehicle']] : null;
            $bill = Bill::query()->create([
                'bill_number' => $row['number'],
                'customer_id' => $customer->id,
                'vehicle_id' => $vehicle?->id,
                'admission_date' => $row['date'],
                'odometer' => $row['odometer'] ?? null,
                'notes' => $row['notes'] ?? null,
                'job_kind' => $row['kind'],
                'status' => 'open',
                'created_by' => $this->owner->id,
                'updated_by' => $this->owner->id,
            ]);

            foreach ($row['lines'] as $line) {
                $part = isset($line['part']) ? $this->parts[$line['part']] : null;
                $product = isset($line['product']) ? $this->products[$line['product']] : null;
                $price = (float) ($line['price'] ?? $part?->price ?? $product?->price ?? 0);
                $qty = (float) ($line['qty'] ?? 1);
                BillItem::query()->create([
                    'bill_id' => $bill->id,
                    'part_id' => $part?->id,
                    'type' => $line['type'],
                    'description' => $line['description'] ?? $part?->name ?? $product?->name,
                    'quantity' => $qty,
                    'unit_price' => $price,
                    'line_total' => round($qty * $price, 2),
                ]);
            }

            $calculator->recalculate($bill->fresh());
            $bill->refresh();
            $paid = $row['paid'] ?? 0;
            if ($paid === 'full') {
                $paid = (float) $bill->balance_due;
            }
            if ((float) $paid > 0) {
                BillPayment::query()->create([
                    'bill_id' => $bill->id,
                    'amount' => $paid,
                    'method' => $row['method'] ?? 'cash',
                    'reference' => 'PAY-'.$row['number'],
                    'paid_at' => $row['date'].' 16:00:00',
                    'received_by' => $this->owner->id,
                ]);
                $calculator->recalculate($bill->fresh());
            }
        }
    }

    /**
     * @param  array{lorries: list<array<string, mixed>>, drivers: list<array<string, mixed>>, companies: list<array<string, mixed>>, orders: list<array<string, mixed>>}  $data
     */
    public function haulage(array $data): void
    {
        DeliveryRateBand::seedDefaultsFor((int) $this->tenant->id);
        $this->customers($data['companies']);
        $this->employees($data['drivers']);

        $lorries = [];
        foreach ($data['lorries'] as $row) {
            $lorries[$row['plate']] = DeliveryLorry::query()->create([
                'plate' => $row['plate'],
                'body' => $row['body'],
                'trunk_ft' => $row['trunk'],
                'capacity_ton' => $row['tons'],
                'km_per_litre' => $row['km_per_litre'],
                'rate_per_km' => $row['rate'],
                'status' => 'available',
            ]);
        }

        foreach ($data['orders'] as $row) {
            $order = DeliveryOrder::query()->create([
                'number' => $row['number'],
                'customer_id' => $this->customers[$row['company']]->id,
                'status' => $row['status'],
                'scheduled_on' => $row['date'],
                'window_label' => $row['window'] ?? null,
                'pickup_name' => $row['pickup'],
                'pickup_address' => $row['pickup_address'] ?? null,
                'drop_name' => $row['drop'],
                'drop_address' => $row['drop_address'] ?? null,
                'distance_km' => $row['distance'] ?? 0,
                'notes' => $row['notes'] ?? null,
                'created_by' => $this->owner->id,
            ]);

            if (! empty($row['stop'])) {
                $order->stops()->create([
                    'sort' => 1,
                    'name' => $row['stop'],
                ]);
            }
            if (! empty($row['cargo'])) {
                $order->cargo()->create([
                    'description' => $row['cargo'],
                    'pieces' => $row['pieces'] ?? null,
                    'weight_ton' => $row['tons'] ?? null,
                ]);
            }
            if (! empty($row['lorry'])) {
                $assignment = $order->assignments()->create([
                    'delivery_lorry_id' => $lorries[$row['lorry']]->id,
                    'cargo_note' => $row['cargo'] ?? null,
                    'actual_km' => $row['km'] ?? 0,
                    'batta' => $row['batta'] ?? 0,
                    'company_pays_batta' => (bool) ($row['company_batta'] ?? false),
                    'advance' => $row['advance'] ?? 0,
                    'fuel_amount' => $row['fuel'] ?? 0,
                    'fuel_is_lump' => true,
                    'company_pays_fuel' => (bool) ($row['company_fuel'] ?? false),
                    'hours_worked' => $row['hours'] ?? null,
                    'ot_hourly_rate' => $row['ot_rate'] ?? 0,
                ]);
                if (! empty($row['driver'])) {
                    $assignment->crew()->create([
                        'employee_id' => $this->employees[$row['driver']]->id,
                        'role' => 'driver',
                        'charge' => 0,
                    ]);
                }
            }

            if (! empty($row['paid'])) {
                $order->syncBill();
                $bill = $order->fresh()->bill;
                BillPayment::query()->create([
                    'bill_id' => $bill->id,
                    'amount' => $row['paid'],
                    'method' => 'cash',
                    'reference' => 'PAY-'.$row['number'],
                    'paid_at' => $row['date'].' 18:00:00',
                    'received_by' => $this->owner->id,
                ]);
                app(BillCalculator::class)->recalculate($bill->fresh());
            }
        }
    }
}
