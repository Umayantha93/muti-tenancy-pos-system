<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\DeliveryAssignment;
use App\Models\DeliveryLorry;
use App\Models\DeliveryOrder;
use App\Models\DeliveryRateBand;
use App\Models\Employee;
use App\Services\BillCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DeliveryOrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $with = [
            'customer:id,name,phone',
            'bill:id,bill_number,status,amount_paid,balance_due',
            'assignments.lorry:id,plate,body',
            'assignments.crew',
        ];

        $matched = DeliveryOrder::query()->with($with);
        if ($request->filled('search')) {
            $term = '%'.addcslashes($request->string('search')->trim()->toString(), '%_\\').'%';
            $matched->where(function ($query) use ($term) {
                $query->where('number', 'like', $term)
                    ->orWhere('pickup_name', 'like', $term)
                    ->orWhere('drop_name', 'like', $term)
                    ->orWhereHas('customer', function ($customer) use ($term) {
                        $customer->where('name', 'like', $term)->orWhere('phone', 'like', $term);
                    })
                    ->orWhereHas('assignments.lorry', fn ($lorry) => $lorry->where('plate', 'like', $term));
            });
        }
        if ($request->filled('on') && $request->date('on')) {
            $matched->whereDate('scheduled_on', $request->date('on')->toDateString());
        }

        $counts = (clone $matched)
            ->reorder()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $status = $request->string('status')->toString();
        if (in_array($status, DeliveryOrder::STATUSES, true)) {
            $matched->where('status', $status)->latest('id');
        } else {
            $matched->reorder()
                ->orderByRaw("case status when 'draft' then 0 when 'completed' then 1 when 'accepted' then 2 when 'ongoing' then 3 when 'settled' then 4 when 'cancelled' then 5 else 6 end")
                ->latest('id');
        }

        $page = $matched->paginate(min(50, max(1, $request->integer('per_page', 15))));
        $todayAccepted = DeliveryOrder::query()
            ->where('status', 'accepted')
            ->whereDate('scheduled_on', now()->toDateString())
            ->orderByDesc('id')
            ->get(['id', 'number', 'pickup_name', 'drop_name']);

        return response()->json([
            'data' => collect($page->items())->map(fn (DeliveryOrder $order) => $order->present())->values(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
            'counts' => $counts,
            'start_ongoing' => $todayAccepted->map(fn (DeliveryOrder $order) => [
                'id' => $order->id,
                'number' => $order->number,
                'pickup_name' => $order->pickup_name,
                'drop_name' => $order->drop_name,
            ])->values(),
        ]);
    }

    public function today(): JsonResponse
    {
        $today = now()->toDateString();
        $open = DeliveryOrder::query()
            ->with([
                'customer:id,name,phone',
                'bill:id,amount_paid,balance_due,bill_number,status',
                'assignments.lorry:id,plate,body',
                'assignments.crew',
            ])
            ->where(function ($query) use ($today) {
                $query->whereDate('scheduled_on', $today)
                    ->orWhere('status', 'ongoing');
            })
            ->whereNotIn('status', ['cancelled'])
            ->latest('id')
            ->get();

        $holding = DeliveryOrder::query()
            ->with(['assignments.crew', 'bill:id,amount_paid'])
            ->whereIn('status', DeliveryOrder::HOLDING)
            ->get();

        $lorries = DeliveryLorry::query()->orderBy('plate')->get();
        $busy = $this->busyMap($today);

        return response()->json([
            'date' => $today,
            'ongoing' => $open->where('status', 'ongoing')->count(),
            'accepted' => $open->where('status', 'accepted')->count(),
            'free_lorries' => $lorries->filter(fn (DeliveryLorry $lorry) => $lorry->status !== 'maintenance' && ! isset($busy[$lorry->id]))->count(),
            'open_margin' => round((float) $holding->sum(fn (DeliveryOrder $order) => $order->customerTotal() - $order->tripCost()), 2),
            'orders' => $open->map(fn (DeliveryOrder $order) => $order->present())->values(),
            'lorries' => $lorries->map(fn (DeliveryLorry $lorry) => $this->lorryPayload($lorry, $busy))->values(),
        ]);
    }

    public function show(DeliveryOrder $order): JsonResponse
    {
        return response()->json($order->present());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $order = DB::transaction(function () use ($data, $request) {
            $customer = $this->customerFrom($data);
            $order = DeliveryOrder::create([
                ...$this->orderAttributes($data),
                'number' => DeliveryOrder::nextNumber(),
                'customer_id' => $customer->id,
                'created_by' => $request->user()->id,
            ]);
            $this->writeChildren($order, $data);
            $order->refresh();
            $this->assertReady($order);
            $order->syncBill();

            return $order;
        });

        return response()->json($order->fresh()->present(), 201);
    }

    public function update(Request $request, DeliveryOrder $order): JsonResponse
    {
        $data = $this->validated($request, $order);
        DB::transaction(function () use ($data, $order) {
            $from = $order->status;
            if ($data['status'] !== $from) {
                $this->assertTransition($order, $data['status']);
            }
            $customer = $this->customerFrom($data);
            $order->update([
                ...$this->orderAttributes($data),
                'customer_id' => $customer->id,
            ]);
            $order->stops()->delete();
            $order->cargo()->delete();
            $order->assignments()->delete();
            $this->writeChildren($order, $data);
            $order->refresh();
            $this->assertReady($order);
            $order->syncBill();
        });

        return response()->json($order->fresh()->present());
    }

    public function status(Request $request, DeliveryOrder $order): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(DeliveryOrder::STATUSES)],
            'receiver_name' => ['nullable', 'string', 'max:255'],
            'receiver_note' => ['nullable', 'string'],
        ]);
        $next = $data['status'];
        $this->assertTransition($order, $next);

        if (in_array($next, DeliveryOrder::HOLDING, true)) {
            if (! $order->scheduled_on) {
                $order->scheduled_on = now()->toDateString();
            }
            $order->load('assignments');
            $this->assertLorriesFree([
                'scheduled_on' => $order->serviceDate(),
                'assignments' => $order->assignments->map(fn (DeliveryAssignment $assignment) => [
                    'lorry_id' => $assignment->delivery_lorry_id,
                ])->all(),
            ], $order);
        }

        if ($next === 'ongoing') {
            $date = $order->scheduled_on?->toDateString();
            if ($date && $date !== now()->toDateString()) {
                throw ValidationException::withMessages([
                    'status' => ['An ongoing trip starts on its delivery date.'],
                ]);
            }
            $this->assertReady($order->fill(['status' => $next]));
        }

        if ($next === 'settled') {
            $order->load('bill');
            $due = $order->bill ? (float) $order->bill->balance_due : $order->customerTotal();
            if ($due > 0.009) {
                throw ValidationException::withMessages([
                    'status' => ['Settle the order once the customer balance is clear.'],
                ]);
            }
        }

        $order->update([
            'status' => $next,
            'receiver_name' => $data['receiver_name'] ?? $order->receiver_name,
            'receiver_note' => $data['receiver_note'] ?? $order->receiver_note,
        ]);
        $order->refresh();
        $order->syncBill();

        return response()->json($order->fresh()->present());
    }

    public function pay(Request $request, DeliveryOrder $order, BillCalculator $calculator): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'method' => ['required', Rule::in(['cash', 'card', 'bank_transfer', 'cheque', 'other'])],
            'reference' => ['nullable', 'string', 'max:100'],
        ]);
        if (in_array($order->status, ['draft', 'cancelled'], true)) {
            throw ValidationException::withMessages([
                'amount' => ['Assign a lorry before taking a payment.'],
            ]);
        }

        DB::transaction(function () use ($order, $data, $request, $calculator) {
            $order->syncBill();
            $bill = $order->fresh()->bill;
            $bill->payments()->create([
                'amount' => $data['amount'],
                'method' => $data['method'],
                'reference' => $data['reference'] ?? null,
                'paid_at' => now(),
                'received_by' => $request->user()->id,
            ]);
            $calculator->recalculate($bill);
            $bill->refresh();
            if ((float) $bill->balance_due <= 0.009 && $order->status === 'completed') {
                $order->update(['status' => 'settled']);
            }
        });

        return response()->json($order->fresh()->present());
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?DeliveryOrder $existing = null): array
    {
        $tenantId = $request->user()->tenant_id;
        $data = $request->validate([
            'customer_name' => ['required', 'string', 'max:255'],
            'customer_phone' => ['required', 'regex:/^[0-9+() -]{7,20}$/'],
            'customer_address' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(DeliveryOrder::STATUSES)],
            'scheduled_on' => ['nullable', 'date'],
            'window_label' => ['nullable', 'string', 'max:255'],
            'pickup_name' => ['required', 'string', 'max:255'],
            'pickup_address' => ['nullable', 'string', 'max:255'],
            'pickup_contact' => ['nullable', 'string', 'max:255'],
            'drop_name' => ['required', 'string', 'max:255'],
            'drop_address' => ['nullable', 'string', 'max:255'],
            'drop_contact' => ['nullable', 'string', 'max:255'],
            'distance_km' => ['nullable', 'numeric', 'min:0', 'max:2000'],
            'rate_per_km' => ['nullable', 'numeric', 'min:0'],
            'band_key' => ['nullable', 'string', 'max:30'],
            'bill_return' => ['sometimes', 'boolean'],
            'count_return_fuel' => ['sometimes', 'boolean'],
            'loading_charge' => ['nullable', 'numeric', 'min:0'],
            'unloading_charge' => ['nullable', 'numeric', 'min:0'],
            'waiting_charge' => ['nullable', 'numeric', 'min:0'],
            'extra_lorry_charge' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string'],
            'stops' => ['nullable', 'array'],
            'stops.*.name' => ['required_with:stops', 'string', 'max:255'],
            'stops.*.address' => ['nullable', 'string', 'max:255'],
            'cargo' => ['nullable', 'array'],
            'cargo.*.description' => ['required_with:cargo', 'string', 'max:255'],
            'cargo.*.pieces' => ['nullable', 'integer', 'min:0'],
            'cargo.*.weight_ton' => ['nullable', 'numeric', 'min:0'],
            'assignments' => ['nullable', 'array'],
            'assignments.*.lorry_id' => ['required', 'integer', Rule::exists('delivery_lorries', 'id')->where('tenant_id', $tenantId)],
            'assignments.*.cargo_note' => ['nullable', 'string', 'max:255'],
            'assignments.*.fuel_litres' => ['nullable', 'numeric', 'min:0'],
            'assignments.*.fuel_price' => ['nullable', 'numeric', 'min:0'],
            'assignments.*.fuel_amount' => ['nullable', 'numeric', 'min:0'],
            'assignments.*.fuel_is_lump' => ['sometimes', 'boolean'],
            'assignments.*.toll' => ['nullable', 'numeric', 'min:0'],
            'assignments.*.other_cost' => ['nullable', 'numeric', 'min:0'],
            'assignments.*.other_label' => ['nullable', 'string', 'max:255'],
            'assignments.*.crew' => ['nullable', 'array'],
            'assignments.*.crew.*.employee_id' => ['required', 'integer', Rule::exists('employees', 'id')->where('tenant_id', $tenantId)],
            'assignments.*.crew.*.role' => ['required', Rule::in(['driver', 'helper'])],
            'assignments.*.crew.*.charge' => ['nullable', 'numeric', 'min:0'],
        ]);

        $status = $data['status'] ?? $existing?->status ?? 'draft';
        $hasLorry = collect($data['assignments'] ?? [])->contains(fn ($row) => ! empty($row['lorry_id']));
        if (in_array($status, ['draft', 'accepted'], true)) {
            $status = $hasLorry ? 'accepted' : 'draft';
        }
        $data['status'] = $status;
        $ids = collect($data['assignments'] ?? [])->pluck('lorry_id');
        if ($ids->count() !== $ids->unique()->count()) {
            throw ValidationException::withMessages([
                'assignments' => ['The same lorry is on this order twice.'],
            ]);
        }
        foreach ($data['assignments'] ?? [] as $index => $assignment) {
            $drivers = collect($assignment['crew'] ?? [])->where('role', 'driver');
            if ($drivers->count() > 1) {
                throw ValidationException::withMessages([
                    "assignments.$index.crew" => ['A lorry has one driver.'],
                ]);
            }
        }

        if (in_array($status, DeliveryOrder::HOLDING, true) && empty($data['scheduled_on'])) {
            $data['scheduled_on'] = now()->toDateString();
        }
        if (! empty($data['assignments'])) {
            $this->assertLorriesFree($data, $existing);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertLorriesFree(array $data, ?DeliveryOrder $existing): void
    {
        $date = $data['scheduled_on'] ?? $existing?->serviceDate() ?? now()->toDateString();
        foreach ($data['assignments'] ?? [] as $assignment) {
            $lorry = DeliveryLorry::query()->find($assignment['lorry_id']);
            if (! $lorry || $lorry->status === 'maintenance') {
                throw ValidationException::withMessages([
                    'assignments' => ['That lorry is in maintenance.'],
                ]);
            }
            $held = DeliveryOrder::query()
                ->whereIn('status', DeliveryOrder::HOLDING)
                ->whereDate('scheduled_on', $date)
                ->when($existing, fn ($query) => $query->where('id', '!=', $existing->id))
                ->whereHas('assignments', fn ($query) => $query->where('delivery_lorry_id', $lorry->id))
                ->first();
            if ($held) {
                throw ValidationException::withMessages([
                    'assignments' => ["{$lorry->plate} is already on {$held->number} for that day."],
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function orderAttributes(array $data): array
    {
        return [
            'status' => $data['status'],
            'scheduled_on' => $data['scheduled_on'] ?? null,
            'window_label' => $data['window_label'] ?? null,
            'pickup_name' => $data['pickup_name'],
            'pickup_address' => $data['pickup_address'] ?? null,
            'pickup_contact' => $data['pickup_contact'] ?? null,
            'drop_name' => $data['drop_name'],
            'drop_address' => $data['drop_address'] ?? null,
            'drop_contact' => $data['drop_contact'] ?? null,
            'distance_km' => $data['distance_km'] ?? 0,
            'rate_per_km' => $data['rate_per_km'] ?? 0,
            'band_key' => $data['band_key'] ?? null,
            'bill_return' => (bool) ($data['bill_return'] ?? false),
            'count_return_fuel' => (bool) ($data['count_return_fuel'] ?? true),
            'loading_charge' => $data['loading_charge'] ?? 0,
            'unloading_charge' => $data['unloading_charge'] ?? 0,
            'waiting_charge' => $data['waiting_charge'] ?? 0,
            'extra_lorry_charge' => $data['extra_lorry_charge'] ?? 0,
            'notes' => $data['notes'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function customerFrom(array $data): Customer
    {
        $customer = Customer::firstOrCreate(
            ['phone' => $data['customer_phone']],
            ['name' => $data['customer_name'], 'address' => $data['customer_address'] ?? null],
        );
        $customer->update([
            'name' => $data['customer_name'],
            'address' => $data['customer_address'] ?? $customer->address,
        ]);

        return $customer;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function writeChildren(DeliveryOrder $order, array $data): void
    {
        foreach (array_values($data['stops'] ?? []) as $index => $stop) {
            $order->stops()->create([
                'sort' => $index,
                'name' => $stop['name'],
                'address' => $stop['address'] ?? null,
            ]);
        }
        foreach ($data['cargo'] ?? [] as $line) {
            $order->cargo()->create([
                'description' => $line['description'],
                'pieces' => $line['pieces'] ?? 0,
                'weight_ton' => $line['weight_ton'] ?? 0,
            ]);
        }
        foreach ($data['assignments'] ?? [] as $row) {
            $lump = (bool) ($row['fuel_is_lump'] ?? false);
            $fuel = $lump
                ? round((float) ($row['fuel_amount'] ?? 0), 2)
                : round((float) ($row['fuel_litres'] ?? 0) * (float) ($row['fuel_price'] ?? 0), 2);
            $assignment = $order->assignments()->create([
                'delivery_lorry_id' => $row['lorry_id'],
                'cargo_note' => $row['cargo_note'] ?? null,
                'fuel_litres' => $lump ? null : ($row['fuel_litres'] ?? null),
                'fuel_price' => $lump ? null : ($row['fuel_price'] ?? null),
                'fuel_amount' => $fuel,
                'fuel_is_lump' => $lump,
                'toll' => $row['toll'] ?? 0,
                'other_cost' => $row['other_cost'] ?? 0,
                'other_label' => $row['other_label'] ?? null,
            ]);
            foreach ($row['crew'] ?? [] as $member) {
                Employee::query()->findOrFail($member['employee_id']);
                $assignment->crew()->create([
                    'employee_id' => $member['employee_id'],
                    'role' => $member['role'],
                    'charge' => $member['charge'] ?? 0,
                ]);
            }
        }
    }

    private function assertReady(DeliveryOrder $order): void
    {
        $order->load('assignments.crew');
        if ($order->status !== 'ongoing') {
            return;
        }
        $missing = $order->assignments->isEmpty()
            || $order->assignments->contains(fn (DeliveryAssignment $assignment) => $assignment->crew->where('role', 'driver')->isEmpty());
        if ($missing) {
            throw ValidationException::withMessages([
                'status' => ['Each lorry needs a driver before the trip goes ongoing.'],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $from
     * @param  array<string, mixed>  $to
     */
    private function assertTransition(DeliveryOrder $order, string $next): void
    {
        $allowed = [
            'draft' => ['accepted', 'cancelled'],
            'accepted' => ['ongoing', 'cancelled', 'draft'],
            'ongoing' => ['completed'],
            'completed' => ['settled'],
            'settled' => [],
            'cancelled' => ['draft'],
        ];
        if (! in_array($next, $allowed[$order->status] ?? [], true)) {
            throw ValidationException::withMessages([
                'status' => ["This order cannot move from {$order->status} to {$next}."],
            ]);
        }
    }

    /**
     * @param  array<int, DeliveryOrder>  $busy
     * @return array<string, mixed>
     */
    private function lorryPayload(DeliveryLorry $lorry, array $busy): array
    {
        return [
            'id' => $lorry->id,
            'plate' => $lorry->plate,
            'body' => $lorry->body,
            'capacity_ton' => (float) $lorry->capacity_ton,
            'km_per_litre' => $lorry->km_per_litre !== null ? (float) $lorry->km_per_litre : null,
            'status' => $lorry->status,
            'revenue_license_on' => $lorry->revenue_license_on?->toDateString(),
            'insurance_on' => $lorry->insurance_on?->toDateString(),
            'notes' => $lorry->notes,
            'busy_order' => $busy[$lorry->id] ?? null,
        ];
    }

    /**
     * @return array<int, array{id: int, number: string}>
     */
    private function busyMap(string $date, ?int $exceptOrderId = null): array
    {
        $orders = DeliveryOrder::query()
            ->with('assignments:id,delivery_order_id,delivery_lorry_id')
            ->whereIn('status', DeliveryOrder::HOLDING)
            ->whereDate('scheduled_on', $date)
            ->when($exceptOrderId, fn ($query) => $query->where('id', '!=', $exceptOrderId))
            ->get();
        $map = [];
        foreach ($orders as $order) {
            foreach ($order->assignments as $assignment) {
                $map[$assignment->delivery_lorry_id] = ['id' => $order->id, 'number' => $order->number];
            }
        }

        return $map;
    }
}
