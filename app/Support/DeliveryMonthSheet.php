<?php

namespace App\Support;

use App\Models\Customer;
use App\Models\DeliveryAssignment;
use App\Models\DeliveryLorry;
use App\Models\DeliveryOrder;
use App\Models\Tenant;
use Carbon\Carbon;

class DeliveryMonthSheet
{
    /**
     * @return array{0: string, 1: string}
     */
    public static function range(int $year, int $month): array
    {
        $start = Carbon::create($year, $month, 1, 0, 0, 0, DeliveryOrder::START_TIMEZONE)->startOfMonth();

        return [$start->toDateString(), $start->copy()->endOfMonth()->toDateString()];
    }

    /**
     * @return array<string, mixed>
     */
    public static function forCustomer(Customer $customer, int $year, int $month, bool $public = false, ?int $lorryId = null): array
    {
        [$start, $end] = self::range($year, $month);
        $ordersQuery = $public
            ? DeliveryOrder::withoutGlobalScopes()
            : DeliveryOrder::query();

        $orders = $ordersQuery
            ->with([
                'assignments.lorry' => function ($query) use ($public) {
                    if ($public) {
                        $query->withoutGlobalScopes();
                    }
                    $query->select(['id', 'plate', 'body']);
                },
                'assignments.crew.employee' => function ($query) use ($public) {
                    if ($public) {
                        $query->withoutGlobalScopes();
                    }
                    $query->select(['id', 'name']);
                },
                'stops',
            ])
            ->where('customer_id', $customer->id)
            ->whereIn('status', ['completed', 'settled'])
            ->whereHas('assignments', function ($query) use ($start, $end, $lorryId) {
                self::inMonth($query, $start, $end);
                if ($lorryId) {
                    $query->where('delivery_lorry_id', $lorryId);
                }
            })
            ->orderBy('scheduled_on')
            ->orderBy('id')
            ->get();

        $vehicles = [];
        foreach ($orders as $order) {
            foreach ($order->assignments as $assignment) {
                $assignmentLorryId = (int) $assignment->delivery_lorry_id;
                if ($lorryId && $assignmentLorryId !== $lorryId) {
                    continue;
                }
                $vehicles[$assignmentLorryId] ??= [
                    'lorry_id' => $assignmentLorryId,
                    'plate' => $assignment->lorry?->plate ?? 'Lorry',
                    'body' => $assignment->lorry?->body,
                    'drivers' => [],
                    'rows' => [],
                ];
                foreach ($assignment->crew as $crew) {
                    $name = trim((string) ($crew->employee?->name ?? ''));
                    if ($crew->role === 'driver' && $name !== '') {
                        $vehicles[$assignmentLorryId]['drivers'][$name] = true;
                    }
                }
                $vehicles[$assignmentLorryId]['rows'][] = self::row($order, $assignment);
            }
        }

        $vehicleSheets = collect($vehicles)->map(function (array $vehicle) {
            $rows = collect($vehicle['rows'])->sortBy([
                ['date', 'asc'],
                ['start_time', 'asc'],
            ])->values();
            $days = $rows->pluck('date')->filter()->unique()->count();

            return [
                'lorry_id' => $vehicle['lorry_id'],
                'plate' => $vehicle['plate'],
                'body' => $vehicle['body'],
                'drivers' => array_keys($vehicle['drivers']),
                'rows' => $rows,
                'totals' => [
                    'trips' => $rows->count(),
                    'days' => $days,
                    'km' => round((float) $rows->sum('mileage'), 1),
                    'night_shift' => round((float) $rows->sum('night_shift'), 2),
                    'driver_pay' => round((float) $rows->sum('driver_pay'), 2),
                    'labor' => round((float) $rows->sum('labor'), 2),
                    'ot' => round((float) $rows->sum('ot'), 2),
                    'other' => round((float) $rows->sum('other'), 2),
                    'amount' => round((float) $rows->sum('amount'), 2),
                ],
            ];
        })->sortBy('plate')->values();

        return [
            'customer' => [
                'id' => $customer->id,
                'name' => $customer->name,
                'phone' => $customer->phone,
                'address' => $customer->address,
            ],
            'year' => $year,
            'month' => $month,
            'vehicles' => $vehicleSheets,
            'totals' => [
                'trips' => (int) $vehicleSheets->sum(fn ($vehicle) => $vehicle['totals']['trips']),
                'days' => (int) $vehicleSheets->sum(fn ($vehicle) => $vehicle['totals']['days']),
                'km' => round((float) $vehicleSheets->sum(fn ($vehicle) => $vehicle['totals']['km']), 1),
                'night_shift' => round((float) $vehicleSheets->sum(fn ($vehicle) => $vehicle['totals']['night_shift']), 2),
                'driver_pay' => round((float) $vehicleSheets->sum(fn ($vehicle) => $vehicle['totals']['driver_pay']), 2),
                'labor' => round((float) $vehicleSheets->sum(fn ($vehicle) => $vehicle['totals']['labor']), 2),
                'ot' => round((float) $vehicleSheets->sum(fn ($vehicle) => $vehicle['totals']['ot']), 2),
                'other' => round((float) $vehicleSheets->sum(fn ($vehicle) => $vehicle['totals']['other']), 2),
                'amount' => round((float) $vehicleSheets->sum(fn ($vehicle) => $vehicle['totals']['amount']), 2),
            ],
        ];
    }

    /**
     * @param  list<string>  $drivers
     * @return array<string, mixed>
     */
    public static function header(
        ?Tenant $tenant,
        Customer $customer,
        int $year,
        int $month,
        ?DeliveryLorry $lorry,
        ?string $invoiceNo,
        array $drivers = [],
    ): array {
        return [
            'business_name' => $tenant?->business_name,
            'proprietor' => $tenant?->owner_name,
            'address' => $tenant?->address,
            'phones' => self::phones($tenant),
            'logo_url' => $tenant?->logo_url,
            'year' => $year,
            'month' => $month,
            'customer_name' => $customer->name,
            'supervisor' => null,
            'drivers' => array_values(array_filter($drivers)),
            'vehicle_type' => $lorry?->body,
            'vehicle_no' => $lorry?->plate,
            'invoice_no' => $invoiceNo,
        ];
    }

    /**
     * @return list<string>
     */
    public static function phones(?Tenant $tenant): array
    {
        if (! $tenant) {
            return [];
        }

        $numbers = [];
        foreach ([$tenant->contact_phones, $tenant->owner_phones] as $list) {
            foreach ($list ?? [] as $entry) {
                $number = is_array($entry) ? ($entry['number'] ?? null) : $entry;
                if (filled($number)) {
                    $numbers[] = (string) $number;
                }
            }
        }
        foreach ([$tenant->contact_phone, $tenant->owner_phone] as $number) {
            if (filled($number)) {
                $numbers[] = (string) $number;
            }
        }

        return array_values(array_unique($numbers));
    }

    public static function inMonth($query, string $start, string $end)
    {
        return $query->where(function ($month) use ($start, $end) {
            $month->where(function ($inner) use ($start, $end) {
                $inner->whereDate('started_at', '>=', $start)
                    ->whereDate('started_at', '<=', $end);
            })->orWhere(function ($inner) use ($start, $end) {
                $inner->whereNull('started_at')
                    ->whereHas('order', fn ($order) => $order->whereDate('scheduled_on', '>=', $start)->whereDate('scheduled_on', '<=', $end));
            });
        });
    }

    /**
     * @return array<string, mixed>
     */
    public static function row(DeliveryOrder $order, DeliveryAssignment $assignment): array
    {
        $started = $assignment->started_at?->timezone(DeliveryOrder::START_TIMEZONE);
        $stopped = $assignment->stopped_at?->timezone(DeliveryOrder::START_TIMEZONE);
        $stops = $order->stops->pluck('name')->filter(fn ($name) => filled($name) && strtoupper(trim((string) $name)) !== 'NONE');
        $locations = collect([$order->pickup_name, ...$stops, $order->drop_name])
            ->filter()
            ->implode(' → ');

        return [
            'order_id' => $order->id,
            'order_number' => $order->number,
            'date' => $started?->toDateString() ?? $order->scheduled_on?->toDateString(),
            'start_time' => $started?->format('H:i'),
            'end_time' => $stopped?->format('H:i'),
            'start_meter' => $assignment->start_meter !== null ? (float) $assignment->start_meter : null,
            'end_meter' => $assignment->end_meter !== null ? (float) $assignment->end_meter : null,
            'mileage' => $assignment->mileage(),
            'locations' => $locations,
            'night_shift' => (float) $assignment->bill_night_shift,
            'night_shift_note' => $assignment->bill_night_shift_note,
            'driver_pay' => (float) $assignment->bill_driver_pay,
            'driver_pay_note' => $assignment->bill_driver_pay_note,
            'labor' => (float) $assignment->bill_labor,
            'labor_note' => $assignment->bill_labor_note,
            'ot' => (float) $assignment->bill_ot,
            'ot_note' => $assignment->bill_ot_note,
            'other' => $assignment->billOtherTotal(),
            'other_note' => $assignment->bill_other_note,
            'other_items' => $assignment->billOtherItems(),
            'amount' => $assignment->billTotal(),
            'hours' => $assignment->clockHours(),
            'ot_hours' => $assignment->otHours(),
            'is_night_shift' => $assignment->spansNight(),
        ];
    }
}
