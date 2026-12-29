<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\StampsBranch;
use App\Services\BillCalculator;
use App\Support\BusinessTypes;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

#[Fillable([
    'number', 'customer_id', 'bill_id', 'status', 'scheduled_on', 'window_label',
    'pickup_name', 'pickup_address', 'pickup_contact',
    'drop_name', 'drop_address', 'drop_contact',
    'distance_km', 'rate_per_km', 'band_key', 'bill_return', 'count_return_fuel',
    'loading_charge', 'unloading_charge', 'waiting_charge', 'extra_lorry_charge',
    'receiver_name', 'receiver_note', 'notes', 'created_by', 'branch_id',
])]
class DeliveryOrder extends Model
{
    use BelongsToTenant, StampsBranch;

    public const STATUSES = [
        'pending', 'accepted', 'ongoing', 'completed', 'settled', 'cancelled',
    ];

    public const HOLDING = ['pending', 'accepted', 'ongoing'];

    public const START_TIMEZONE = 'Asia/Colombo';

    protected function casts(): array
    {
        return [
            'scheduled_on' => 'date',
            'distance_km' => 'decimal:1',
            'rate_per_km' => 'decimal:2',
            'bill_return' => 'boolean',
            'count_return_fuel' => 'boolean',
            'loading_charge' => 'decimal:2',
            'unloading_charge' => 'decimal:2',
            'waiting_charge' => 'decimal:2',
            'extra_lorry_charge' => 'decimal:2',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    public function stops(): HasMany
    {
        return $this->hasMany(DeliveryStop::class)->orderBy('sort');
    }

    public function cargo(): HasMany
    {
        return $this->hasMany(DeliveryCargo::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(DeliveryAssignment::class);
    }

    public function holdsLorries(): bool
    {
        return in_array($this->status, self::HOLDING, true);
    }

    public function serviceDate(): string
    {
        $date = $this->scheduled_on;

        return $date instanceof Carbon ? $date->toDateString() : ($date ? (string) $date : now()->toDateString());
    }

    public function freightAmount(): float
    {
        $this->loadMissing('assignments.lorry');
        $driven = (float) $this->assignments->sum(
            fn (DeliveryAssignment $assignment) => (float) $assignment->actual_km * (float) ($assignment->lorry->rate_per_km ?? 0),
        );
        if ($driven > 0) {
            return round($driven, 2);
        }

        $km = (float) $this->distance_km;
        if ($this->bill_return) {
            $km *= 2;
        }
        $freight = round($km * (float) $this->rate_per_km, 2);
        if ($freight <= 0) {
            return 0.0;
        }
        $band = $this->band_key
            ? DeliveryRateBand::query()->where('key', $this->band_key)->first()
            : null;
        $minimum = (float) ($band->minimum_charge ?? 0);

        return $minimum > $freight ? $minimum : $freight;
    }

    public function billedExtras(): float
    {
        $this->loadMissing('assignments');

        return round((float) $this->assignments->sum(function (DeliveryAssignment $assignment) {
            $batta = $assignment->company_pays_batta ? (float) $assignment->batta : 0;
            $fuel = $assignment->company_pays_fuel ? (float) $assignment->fuel_amount : 0;

            return $batta + $fuel;
        }), 2);
    }

    public function customerTotal(?float $freight = null): float
    {
        $freight ??= $this->freightAmount();

        return round($freight
            + $this->billedExtras()
            + (float) $this->loading_charge
            + (float) $this->unloading_charge
            + (float) $this->waiting_charge
            + (float) $this->extra_lorry_charge, 2);
    }

    public function tripCost(): float
    {
        $this->loadMissing('assignments.crew');

        return round((float) $this->assignments->sum(fn (DeliveryAssignment $assignment) => $assignment->cost()), 2);
    }

    public function syncBill(): void
    {
        if (in_array($this->status, ['pending', 'draft', 'cancelled'], true)) {
            return;
        }

        $total = $this->customerTotal();
        $description = trim($this->pickup_name.' → '.$this->drop_name).' · '.$this->number;

        if ($this->bill_id) {
            $bill = $this->bill()->first();
            if (! $bill) {
                return;
            }
            $item = $bill->items()->where('type', 'freight')->first() ?? $bill->items()->first();
            if ($item) {
                $item->update([
                    'type' => 'freight',
                    'description' => $description,
                    'quantity' => 1,
                    'unit_price' => $total,
                    'line_total' => $total,
                ]);
            } else {
                $this->makeFreightLine($bill, $description, $total);
            }
            app(BillCalculator::class)->recalculate($bill);

            return;
        }

        $bill = Bill::create([
            'bill_number' => $this->number,
            'customer_id' => $this->customer_id,
            'admission_date' => $this->serviceDate(),
            'notes' => $this->notes,
            'source_type' => self::class,
            'source_id' => $this->id,
            'created_by' => $this->created_by,
            'branch_id' => $this->branch_id,
        ]);
        $this->makeFreightLine($bill, $description, $total);
        app(BillCalculator::class)->recalculate($bill);
        $this->update(['bill_id' => $bill->id]);
    }

    private function makeFreightLine(Bill $bill, string $description, float $total): void
    {
        BillItem::create([
            'bill_id' => $bill->id,
            'type' => 'freight',
            'description' => $description,
            'quantity' => 1,
            'unit_price' => $total,
            'line_total' => $total,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function present(): array
    {
        $this->loadMissing([
            'customer:id,name,phone,address',
            'bill:id,bill_number,status,amount_paid,balance_due,owe_in_due_date',
            'stops',
            'cargo',
            'assignments.lorry:id,plate,body,trunk_ft,capacity_ton,km_per_litre,rate_per_km,status',
            'assignments.crew.employee:id,name,position',
        ]);

        $freight = $this->freightAmount();
        $customerTotal = $this->customerTotal($freight);
        $trip = $this->tripCost();
        $paid = round((float) ($this->bill?->amount_paid ?? 0), 2);

        return [
            'id' => $this->id,
            'number' => $this->number,
            'status' => $this->status,
            'scheduled_on' => $this->scheduled_on?->toDateString(),
            'window_label' => $this->window_label,
            'pickup_name' => $this->pickup_name,
            'pickup_address' => $this->pickup_address,
            'pickup_contact' => $this->pickup_contact,
            'drop_name' => $this->drop_name,
            'drop_address' => $this->drop_address,
            'drop_contact' => $this->drop_contact,
            'distance_km' => (float) $this->distance_km,
            'rate_per_km' => (float) $this->rate_per_km,
            'band_key' => $this->band_key,
            'bill_return' => (bool) $this->bill_return,
            'count_return_fuel' => (bool) $this->count_return_fuel,
            'loading_charge' => (float) $this->loading_charge,
            'unloading_charge' => (float) $this->unloading_charge,
            'waiting_charge' => (float) $this->waiting_charge,
            'extra_lorry_charge' => (float) $this->extra_lorry_charge,
            'receiver_name' => $this->receiver_name,
            'receiver_note' => $this->receiver_note,
            'notes' => $this->notes,
            'freight' => $freight,
            'billed_extras' => $this->billedExtras(),
            'customer_total' => $customerTotal,
            'trip_cost' => $trip,
            'margin' => round($customerTotal - $trip, 2),
            'amount_paid' => $paid,
            'balance_due' => max(0, round($customerTotal - $paid, 2)),
            'ask_ongoing' => false,
            'customer' => $this->customer,
            'bill' => $this->bill,
            'stops' => $this->stops->map(fn (DeliveryStop $stop) => [
                'id' => $stop->id,
                'name' => $stop->name,
                'address' => $stop->address,
            ])->values(),
            'cargo' => $this->cargo->map(fn (DeliveryCargo $line) => [
                'id' => $line->id,
                'description' => $line->description,
                'pieces' => (int) $line->pieces,
                'weight_ton' => (float) $line->weight_ton,
            ])->values(),
            'assignments' => $this->assignments->map(function (DeliveryAssignment $assignment) {
                return [
                    'id' => $assignment->id,
                    'lorry_id' => $assignment->delivery_lorry_id,
                    'cargo_note' => $assignment->cargo_note,
                    'actual_km' => (float) $assignment->actual_km,
                    'batta' => (float) $assignment->batta,
                    'company_pays_batta' => (bool) $assignment->company_pays_batta,
                    'advance' => (float) $assignment->advance,
                    'fuel_litres' => $assignment->fuel_litres !== null ? (float) $assignment->fuel_litres : null,
                    'fuel_price' => $assignment->fuel_price !== null ? (float) $assignment->fuel_price : null,
                    'fuel_amount' => (float) $assignment->fuel_amount,
                    'fuel_is_lump' => (bool) $assignment->fuel_is_lump,
                    'company_pays_fuel' => (bool) $assignment->company_pays_fuel,
                    'hours_worked' => $assignment->hours_worked !== null ? (float) $assignment->hours_worked : null,
                    'ot_hourly_rate' => (float) $assignment->ot_hourly_rate,
                    'ot_hours' => $assignment->otHours(),
                    'ot_pay' => $assignment->otPay(),
                    'toll' => (float) $assignment->toll,
                    'other_cost' => (float) $assignment->other_cost,
                    'other_label' => $assignment->other_label,
                    'cost' => $assignment->cost(),
                    'lorry' => $assignment->lorry,
                    'crew' => $assignment->crew->map(fn (DeliveryCrew $member) => [
                        'id' => $member->id,
                        'employee_id' => $member->employee_id,
                        'role' => $member->role,
                        'charge' => (float) $member->charge,
                        'charge_per_km' => (float) $member->charge_per_km,
                        'employee' => $member->employee,
                    ])->values(),
                ];
            })->values(),
        ];
    }

    public static function nextNumber(): string
    {
        $last = static::query()->orderByDesc('id')->value('number');
        $n = 1000;
        if (is_string($last) && preg_match('/(\d+)$/', $last, $match)) {
            $n = (int) $match[1];
        }

        return BusinessTypes::billPrefix(BusinessTypes::DELIVERY).'-'.str_pad((string) ($n + 1), 4, '0', STR_PAD_LEFT);
    }

    public static function startDueTrips(): int
    {
        $now = now(self::START_TIMEZONE);
        if ($now->lt($now->copy()->startOfDay()->setTime(8, 0))) {
            return 0;
        }

        $started = 0;
        $orders = static::query()
            ->where('status', 'accepted')
            ->whereDate('scheduled_on', '<=', $now->toDateString())
            ->whereHas('assignments.crew', fn ($query) => $query->where('role', 'driver'))
            ->get();

        foreach ($orders as $order) {
            $order->update(['status' => 'ongoing']);
            $order->syncBill();
            $started++;
        }

        return $started;
    }

    public function hasDriver(): bool
    {
        $this->loadMissing('assignments.crew');

        return $this->assignments->isNotEmpty()
            && $this->assignments->every(fn (DeliveryAssignment $assignment) => $assignment->crew->where('role', 'driver')->isNotEmpty());
    }

    public function settleIfPaid(): void
    {
        if ($this->status !== 'completed') {
            return;
        }

        $bill = $this->bill()->first();
        if (! $bill) {
            return;
        }
        if ((float) $bill->balance_due > 0.009) {
            return;
        }
        if ((float) $bill->subtotal > 0 && (float) $bill->amount_paid <= 0) {
            return;
        }

        $this->update(['status' => 'settled']);
    }

    public function promoteIfDue(): void
    {
        if ($this->status !== 'accepted' || ! $this->hasDriver()) {
            return;
        }
        $now = now(self::START_TIMEZONE);
        if ($now->lt($now->copy()->startOfDay()->setTime(8, 0))) {
            return;
        }
        $date = $this->scheduled_on?->toDateString();
        if ($date && $date > $now->toDateString()) {
            return;
        }
        $this->update(['status' => 'ongoing']);
        $this->syncBill();
    }
}
