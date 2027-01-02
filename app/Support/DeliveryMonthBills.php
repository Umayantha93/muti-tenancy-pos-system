<?php

namespace App\Support;

use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Customer;
use App\Models\DeliveryLorry;
use App\Models\DeliveryMonthBill;
use App\Services\BillCalculator;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeliveryMonthBills
{
    /**
     * @return Collection<int, Bill>
     */
    public static function openAll(Customer $customer, int $year, int $month, int $userId): Collection
    {
        $sheet = DeliveryMonthSheet::forCustomer($customer, $year, $month);
        if ($sheet['totals']['trips'] < 1) {
            throw ValidationException::withMessages([
                'month' => ['Complete at least one trip for this company in that month before opening the bill.'],
            ]);
        }

        return collect($sheet['vehicles'])->map(
            fn (array $vehicle) => self::open($customer, (int) $vehicle['lorry_id'], $year, $month, $userId)
        )->values();
    }

    public static function open(Customer $customer, int $lorryId, int $year, int $month, int $userId): Bill
    {
        $lorry = DeliveryLorry::query()->findOrFail($lorryId);
        $sheet = DeliveryMonthSheet::forCustomer($customer, $year, $month, false, $lorryId);
        if ($sheet['totals']['trips'] < 1) {
            throw ValidationException::withMessages([
                'lorry' => ['Complete at least one trip for this lorry in that month before opening the bill.'],
            ]);
        }

        return DB::transaction(function () use ($customer, $lorry, $year, $month, $sheet, $userId) {
            self::assignLegacyBill($customer, $lorry, $year, $month);

            $monthBill = DeliveryMonthBill::query()->firstOrCreate(
                [
                    'customer_id' => $customer->id,
                    'delivery_lorry_id' => $lorry->id,
                    'year' => $year,
                    'month' => $month,
                ],
            );

            $bill = $monthBill->bill;
            $label = Carbon::create($year, $month, 1)->format('F Y');
            $description = $customer->name.' · '.$lorry->plate.' · '.$label;
            $vehicle = $sheet['vehicles'][0] ?? null;
            $total = $vehicle['totals']['amount'] ?? $sheet['totals']['amount'];

            if (! $bill) {
                $bill = Bill::create([
                    'bill_number' => self::nextNumber($year, $month, $customer->id, $lorry->id),
                    'customer_id' => $customer->id,
                    'admission_date' => sprintf('%04d-%02d-01', $year, $month),
                    'notes' => $description,
                    'source_type' => DeliveryMonthBill::class,
                    'source_id' => $monthBill->id,
                    'created_by' => $userId,
                ]);
                $monthBill->update(['bill_id' => $bill->id]);
            } else {
                $bill->update(['notes' => $description]);
            }

            $bill->items()->where('type', '!=', 'discount')->delete();
            BillItem::create([
                'bill_id' => $bill->id,
                'type' => 'freight',
                'description' => $lorry->plate.' · '.($vehicle['totals']['trips'] ?? 0).' trips · '.($vehicle['totals']['km'] ?? 0).' km',
                'quantity' => 1,
                'unit_price' => $total,
                'line_total' => $total,
            ]);
            app(BillCalculator::class)->recalculate($bill->fresh());
            $bill = $bill->fresh();
            $bill->ensureShareToken();

            return $bill;
        });
    }

    public static function nextNumber(int $year, int $month, int $customerId, int $lorryId): string
    {
        return 'DLV-'.sprintf('%04d%02d', $year, $month).'-'.str_pad((string) $customerId, 4, '0', STR_PAD_LEFT).'-'.$lorryId;
    }

    private static function assignLegacyBill(Customer $customer, DeliveryLorry $lorry, int $year, int $month): void
    {
        $legacy = DeliveryMonthBill::query()
            ->where('customer_id', $customer->id)
            ->where('year', $year)
            ->where('month', $month)
            ->whereNull('delivery_lorry_id')
            ->first();
        if (! $legacy) {
            return;
        }

        $taken = DeliveryMonthBill::query()
            ->where('customer_id', $customer->id)
            ->where('delivery_lorry_id', $lorry->id)
            ->where('year', $year)
            ->where('month', $month)
            ->exists();
        if ($taken) {
            return;
        }

        $legacy->update(['delivery_lorry_id' => $lorry->id]);
        if ($legacy->bill) {
            $legacy->bill->update([
                'bill_number' => self::nextNumber($year, $month, $customer->id, $lorry->id),
                'notes' => $customer->name.' · '.$lorry->plate.' · '.Carbon::create($year, $month, 1)->format('F Y'),
            ]);
        }
    }
}
