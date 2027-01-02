<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\DeliveryLorry;
use App\Models\DeliveryMonthBill;
use App\Models\DeliveryOrder;
use App\Support\DeliveryMonthBills;
use App\Support\DeliveryMonthSheet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DeliveryBillingController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $year = $request->integer('year') ?: (int) now(DeliveryOrder::START_TIMEZONE)->year;
        $month = $request->integer('month') ?: (int) now(DeliveryOrder::START_TIMEZONE)->month;
        [$start, $end] = DeliveryMonthSheet::range($year, $month);

        $customerIds = DeliveryOrder::query()
            ->whereIn('status', ['completed', 'settled'])
            ->whereHas('assignments', fn ($query) => DeliveryMonthSheet::inMonth($query, $start, $end))
            ->pluck('customer_id')
            ->unique()
            ->filter()
            ->values();

        $monthBills = DeliveryMonthBill::query()
            ->with('bill:id,bill_number,status,amount_paid,balance_due,subtotal')
            ->where('year', $year)
            ->where('month', $month)
            ->get();

        $customers = Customer::query()
            ->whereIn('id', $customerIds->merge($monthBills->pluck('customer_id'))->unique())
            ->orderBy('name')
            ->get(['id', 'name', 'phone', 'address']);

        $data = $customers->map(function (Customer $customer) use ($year, $month, $monthBills) {
            $sheet = DeliveryMonthSheet::forCustomer($customer, $year, $month);
            $companyBills = $monthBills->where('customer_id', $customer->id);
            $due = round((float) $companyBills->sum(fn (DeliveryMonthBill $row) => (float) ($row->bill?->balance_due ?? 0)), 2);
            $opened = $companyBills->filter(fn (DeliveryMonthBill $row) => $row->bill)->count();

            return [
                'id' => $customer->id,
                'name' => $customer->name,
                'phone' => $customer->phone,
                'trips' => $sheet['totals']['trips'],
                'vehicles' => count($sheet['vehicles']),
                'total' => $sheet['totals']['amount'],
                'due' => $due,
                'bills' => $opened,
            ];
        })->values();

        return response()->json([
            'year' => $year,
            'month' => $month,
            'data' => $data,
        ]);
    }

    public function show(Request $request, Customer $customer): JsonResponse
    {
        $year = $request->integer('year') ?: (int) now(DeliveryOrder::START_TIMEZONE)->year;
        $month = $request->integer('month') ?: (int) now(DeliveryOrder::START_TIMEZONE)->month;
        $sheet = DeliveryMonthSheet::forCustomer($customer, $year, $month);
        $monthBills = DeliveryMonthBill::query()
            ->with(['bill:id,bill_number,status,amount_paid,balance_due,subtotal'])
            ->where('customer_id', $customer->id)
            ->where('year', $year)
            ->where('month', $month)
            ->get()
            ->keyBy('delivery_lorry_id');

        $vehicles = collect($sheet['vehicles'])->map(function (array $vehicle) use ($monthBills) {
            $vehicle['bill'] = $monthBills->get($vehicle['lorry_id'])?->bill;

            return $vehicle;
        })->values();

        return response()->json([
            ...$sheet,
            'vehicles' => $vehicles,
        ]);
    }

    public function store(Request $request, Customer $customer): JsonResponse
    {
        $year = $request->integer('year') ?: (int) now(DeliveryOrder::START_TIMEZONE)->year;
        $month = $request->integer('month') ?: (int) now(DeliveryOrder::START_TIMEZONE)->month;
        $bills = DeliveryMonthBills::openAll($customer, $year, $month, (int) $request->user()->id);

        return response()->json([
            'bills' => $bills->map->load(['items', 'payments'])->values(),
            'year' => $year,
            'month' => $month,
        ]);
    }

    public function showLorry(Request $request, Customer $customer, DeliveryLorry $lorry): JsonResponse
    {
        $year = $request->integer('year') ?: (int) now(DeliveryOrder::START_TIMEZONE)->year;
        $month = $request->integer('month') ?: (int) now(DeliveryOrder::START_TIMEZONE)->month;
        $sheet = DeliveryMonthSheet::forCustomer($customer, $year, $month, false, (int) $lorry->id);
        $monthBill = DeliveryMonthBill::query()
            ->with(['bill.items', 'bill.payments'])
            ->where('customer_id', $customer->id)
            ->where('delivery_lorry_id', $lorry->id)
            ->where('year', $year)
            ->where('month', $month)
            ->first();

        $bill = $monthBill?->bill;
        if ($bill) {
            $bill->ensureShareToken();
        }

        $vehicle = collect($sheet['vehicles'])->firstWhere('lorry_id', (int) $lorry->id);

        return response()->json([
            ...$sheet,
            'lorry' => [
                'id' => $lorry->id,
                'plate' => $lorry->plate,
                'body' => $lorry->body,
            ],
            'header' => DeliveryMonthSheet::header(
                $request->user()->tenant,
                $customer,
                $year,
                $month,
                $lorry,
                $bill?->bill_number,
                $vehicle['drivers'] ?? [],
            ),
            'bill' => $bill,
        ]);
    }

    public function storeLorry(Request $request, Customer $customer, DeliveryLorry $lorry): JsonResponse
    {
        $year = $request->integer('year') ?: (int) now(DeliveryOrder::START_TIMEZONE)->year;
        $month = $request->integer('month') ?: (int) now(DeliveryOrder::START_TIMEZONE)->month;
        $bill = DeliveryMonthBills::open($customer, (int) $lorry->id, $year, $month, (int) $request->user()->id);

        return response()->json([
            'bill' => $bill->load(['items', 'payments']),
            'year' => $year,
            'month' => $month,
        ]);
    }
}
