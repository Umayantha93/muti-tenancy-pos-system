<?php

namespace Database\Seeders;

use App\Models\BillItem;
use App\Models\BillPayment;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\DeliveryDriverMonth;
use App\Models\DeliveryLorry;
use App\Models\DeliveryOrder;
use App\Models\Employee;
use App\Models\Tenant;
use App\Models\User;
use App\Services\BillCalculator;
use App\Support\BranchContext;
use App\Support\DeliveryMonthBills;
use App\Support\DeliveryMonthSheet;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

class IslandFreightPaymentsSeeder extends Seeder
{
    private const OWNER_EMAIL = 'owner@islandfreight.lk';

    private const YEAR = 2027;

    private const MONTH = 1;

    private const TRIPS_PER_COMPANY = 10;

    private const NOTE = 'PAYSEED-2027-01';

    public function run(): void
    {
        $tenant = Tenant::query()->where('owner_email', self::OWNER_EMAIL)->first();
        $owner = $tenant
            ? User::query()->where('tenant_id', $tenant->id)->where('role', 'business_owner')->first()
            : null;
        if (! $tenant || ! $owner) {
            return;
        }

        Auth::login($owner);
        BranchContext::set((int) Branch::defaultIdFor($tenant->id));

        try {
            $companies = Customer::query()->orderBy('id')->get();
            $lorries = DeliveryLorry::query()->orderBy('id')->get();
            $drivers = Employee::query()->where('position', 'Driver')->where('active', true)->orderBy('id')->get();
            $helpers = Employee::query()->where('position', 'Helper')->where('active', true)->orderBy('id')->get();
            if ($companies->isEmpty() || $lorries->isEmpty() || $drivers->isEmpty()) {
                return;
            }

            foreach ($drivers as $index => $driver) {
                DeliveryDriverMonth::query()->updateOrCreate(
                    [
                        'employee_id' => $driver->id,
                        'year' => self::YEAR,
                        'month' => self::MONTH,
                    ],
                    ['rate_per_km' => 18 + ($index % 3)]
                );
            }

            $routes = $this->routes();
            $meters = [];
            foreach ($lorries as $lorry) {
                $meters[$lorry->id] = 140000 + ((int) $lorry->id * 1700);
            }

            $next = $this->nextNumber();
            foreach ($companies as $companyIndex => $company) {
                $existing = $this->januaryTripCount($company);
                $needed = max(0, self::TRIPS_PER_COMPANY - $existing);
                for ($i = 0; $i < $needed; $i++) {
                    $lorry = $lorries[($companyIndex + $i) % $lorries->count()];
                    $driver = $drivers[($companyIndex + $i) % $drivers->count()];
                    $helper = $helpers->isEmpty() ? null : $helpers[($companyIndex + $i) % $helpers->count()];
                    $route = $routes[($companyIndex + $i) % count($routes)];
                    $day = 2 + (($i * 3 + $companyIndex) % 26);
                    $night = $i % 4 === 0;
                    $ot = $night || $i % 3 === 0;
                    $extra = $i % 3 === 1;
                    $km = (float) $route['km'] + ($i % 5);
                    $startMeter = $meters[$lorry->id];
                    $endMeter = $startMeter + $km;
                    $meters[$lorry->id] = $endMeter + 12;

                    $started = Carbon::parse(sprintf('%04d-%02d-%02d %s', self::YEAR, self::MONTH, $day, $night ? '18:10:00' : '07:20:00'), DeliveryOrder::START_TIMEZONE);
                    $stopped = $night
                        ? $started->copy()->addDay()->setTime(3, 40)
                        : $started->copy()->setTime($ot ? 18 : 14, $ot ? 35 : 10);
                    $hours = round($started->diffInMinutes($stopped) / 60, 2);
                    $otHours = round(max(0, $hours - 9), 2);
                    $driverRate = 18 + ($driver->id % 3);
                    $companyKmRate = 34 + ($companyIndex % 4);
                    $otherItems = [];
                    if ($extra) {
                        $otherItems[] = ['description' => 'Parking', 'amount' => 250];
                    }
                    if ($route['km'] > 80) {
                        $otherItems[] = ['description' => 'Highway toll', 'amount' => 400];
                    }
                    if ($i % 5 === 2) {
                        $otherItems[] = ['description' => 'Waiting at gate', 'amount' => 800];
                    }
                    $otherTotal = round((float) collect($otherItems)->sum('amount'), 2);

                    $order = DeliveryOrder::query()->create([
                        'number' => 'DLV-'.str_pad((string) $next, 4, '0', STR_PAD_LEFT),
                        'customer_id' => $company->id,
                        'status' => 'completed',
                        'scheduled_on' => $started->toDateString(),
                        'window_label' => $night ? 'Night' : 'Morning',
                        'pickup_name' => $route['pickup'],
                        'pickup_address' => $route['pickup_address'],
                        'drop_name' => $route['drop'],
                        'drop_address' => $route['drop_address'],
                        'distance_km' => $km,
                        'notes' => self::NOTE,
                        'created_by' => $owner->id,
                    ]);
                    $next++;

                    if (! empty($route['stop'])) {
                        $order->stops()->create(['sort' => 1, 'name' => $route['stop']]);
                    }
                    $order->cargo()->create([
                        'description' => $route['cargo'],
                        'pieces' => $route['pieces'],
                        'weight_ton' => $route['tons'],
                    ]);

                    $assignment = $order->assignments()->create([
                        'delivery_lorry_id' => $lorry->id,
                        'cargo_note' => $route['cargo'],
                        'actual_km' => $km,
                        'started_at' => $started,
                        'stopped_at' => $stopped,
                        'start_meter' => $startMeter,
                        'end_meter' => $endMeter,
                        'hours_worked' => $hours,
                        'ot_hourly_rate' => 250,
                        'night_shift' => $night,
                        'night_shift_pay' => $night ? 800 : 0,
                        'advance' => 500,
                        'bill_night_shift' => $night ? 2500 : 0,
                        'bill_driver_pay' => round($km * $companyKmRate, 2),
                        'bill_labor' => 1500,
                        'bill_ot' => $otHours > 0 ? round($otHours * 450, 2) : 0,
                        'bill_other' => $otherTotal,
                        'bill_other_note' => $otherItems[0]['description'] ?? null,
                        'bill_other_items' => $otherItems,
                    ]);
                    $assignment->crew()->create([
                        'employee_id' => $driver->id,
                        'role' => 'driver',
                        'charge_per_km' => $driverRate,
                        'charge' => round($km * $driverRate, 2),
                    ]);
                    if ($helper) {
                        $assignment->crew()->create([
                            'employee_id' => $helper->id,
                            'role' => 'helper',
                            'charge' => 900,
                        ]);
                    }
                }
            }

            $this->resetJanuaryBills();

            foreach ($companies as $companyIndex => $company) {
                if ($this->januaryTripCount($company) < 1) {
                    continue;
                }
                $bills = DeliveryMonthBills::openAll($company, self::YEAR, self::MONTH, (int) $owner->id);
                foreach ($bills as $lorryIndex => $bill) {
                    $this->settleSample($bill, $companyIndex + $lorryIndex, $owner);
                }
            }
        } finally {
            Auth::logout();
            BranchContext::clear();
        }
    }

    private function resetJanuaryBills(): void
    {
        $monthBills = \App\Models\DeliveryMonthBill::query()
            ->where('year', self::YEAR)
            ->where('month', self::MONTH)
            ->get();
        $billIds = $monthBills->pluck('bill_id')->filter();
        if ($billIds->isNotEmpty()) {
            \App\Models\BillPayment::query()->whereIn('bill_id', $billIds)->delete();
            \App\Models\BillItem::query()->whereIn('bill_id', $billIds)->where('type', 'discount')->delete();
            foreach ($billIds as $billId) {
                $bill = \App\Models\Bill::query()->find($billId);
                if ($bill) {
                    app(\App\Services\BillCalculator::class)->recalculate($bill);
                }
            }
        }

        [$start, $end] = DeliveryMonthSheet::range(self::YEAR, self::MONTH);
        $settledIds = DeliveryOrder::query()
            ->where('status', 'settled')
            ->whereHas('assignments', fn ($query) => DeliveryMonthSheet::inMonth($query, $start, $end))
            ->pluck('id');
        if ($settledIds->isNotEmpty()) {
            DeliveryOrder::query()->whereIn('id', $settledIds)->update(['status' => 'completed']);
        }
    }

    private function januaryTripCount(Customer $company): int
    {
        [$start, $end] = DeliveryMonthSheet::range(self::YEAR, self::MONTH);

        return DeliveryOrder::query()
            ->where('customer_id', $company->id)
            ->whereIn('status', ['completed', 'settled'])
            ->whereHas('assignments', fn ($query) => DeliveryMonthSheet::inMonth($query, $start, $end))
            ->count();
    }

    private function nextNumber(): int
    {
        $last = DeliveryOrder::query()->orderByDesc('id')->value('number');
        $n = 3000;
        if (is_string($last) && preg_match('/(\d+)$/', $last, $match)) {
            $n = max($n, (int) $match[1]);
        }

        return $n + 1;
    }

    private function settleSample(\App\Models\Bill $bill, int $companyIndex, User $owner): void
    {
        $bill = $bill->fresh();
        if ($companyIndex % 5 === 3 && ! $bill->items()->where('type', 'discount')->exists()) {
            BillItem::create([
                'bill_id' => $bill->id,
                'type' => 'discount',
                'description' => 'Month discount',
                'quantity' => 1,
                'unit_price' => 1500,
                'line_total' => 1500,
            ]);
            app(BillCalculator::class)->recalculate($bill->fresh());
            $bill = $bill->fresh();
        }

        $due = (float) $bill->balance_due;
        if ($due <= 0 || $bill->payments()->exists()) {
            return;
        }

        $paid = match ($companyIndex % 4) {
            0 => $due,
            1 => round($due / 2, 2),
            default => 0,
        };
        if ($paid <= 0) {
            return;
        }

        BillPayment::query()->create([
            'bill_id' => $bill->id,
            'amount' => $paid,
            'method' => $companyIndex % 2 === 0 ? 'bank_transfer' : 'cash',
            'reference' => 'PAY-JAN-'.$bill->bill_number,
            'paid_at' => '2027-01-28 16:00:00',
            'received_by' => $owner->id,
        ]);
        app(BillCalculator::class)->recalculate($bill->fresh());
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
}
