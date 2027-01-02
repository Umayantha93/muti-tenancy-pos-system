<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Tenant;
use App\Support\BusinessTypes;

class BillCalculator
{
    public function recalculate(Bill $bill): Bill
    {
        $charges = (float) $bill->items()
            ->whereIn('type', BusinessTypes::chargeItemTypes())
            ->where('is_free', false)
            ->where('shop_use', false)
            ->sum('line_total');
        $discounts = (float) $bill->items()->whereIn('type', BusinessTypes::discountItemTypes())->sum('line_total');
        $advances = (float) $bill->items()->where('type', 'advance')->sum('line_total');
        $payments = (float) $bill->payments()->countingTowardPaid()->sum('amount');
        $amountPaid = $advances + $payments;
        $taxable = max(0, $charges - $discounts);
        $vatRate = (float) ($bill->vat_rate ?? 0);
        $ssclRate = (float) ($bill->sscl_rate ?? 0);
        $waived = $bill->customerChargeWaived();
        $bill->loadMissing('tenant');
        $garageBill = BusinessTypes::normalizeLegacy((string) ($bill->tenant?->business_type ?? '')) === BusinessTypes::GARAGE;
        $lineVat = ($waived || $garageBill) ? 0.0 : round((float) $bill->items()->get()->sum(fn (BillItem $item) => $item->vatTaken()), 2);
        $vatAmount = $waived ? 0.0 : round($taxable * ($vatRate / 100), 2) + $lineVat;
        $ssclAmount = $waived ? 0.0 : round($taxable * ($ssclRate / 100), 2);
        $netBill = $waived ? 0.0 : $taxable + $vatAmount + $ssclAmount;
        $returns = (float) ($bill->amount_returned ?? 0);
        $settled = $amountPaid + $returns;
        $balanceDue = max(0, $netBill - $settled);
        $customerBalance = max(0, $settled - $netBill);

        $wasOweIn = $bill->status === 'owe_in';
        $fullyPaid = $netBill > 0 && $balanceDue <= 0;
        $status = match (true) {
            $bill->status === 'closed' => 'closed',
            $bill->status === 'quotation' => 'quotation',
            $bill->status === 'rejected' => 'rejected',
            $wasOweIn && $fullyPaid => 'closed',
            $wasOweIn => 'owe_in',
            $fullyPaid => 'paid',
            $amountPaid > 0 => 'partially_paid',
            default => 'open',
        };

        $bill->update([
            'subtotal' => $charges,
            'total_deductions' => $discounts + $advances,
            'vat_amount' => $vatAmount,
            'sscl_amount' => $ssclAmount,
            'amount_paid' => $amountPaid,
            'balance_due' => $balanceDue,
            'customer_balance' => $customerBalance,
            'status' => $status,
            'closed_at' => $status === 'closed' ? ($bill->closed_at ?? now()) : $bill->closed_at,
        ]);

        $bill->refresh();
        \App\Models\DeliveryOrder::query()->where('bill_id', $bill->id)->first()?->settleIfPaid();
        \App\Models\DeliveryMonthBill::query()->where('bill_id', $bill->id)->first()?->settleOrders();

        return $bill;
    }

    public static function snapshotRates(?Tenant $tenant): array
    {
        return [
            'vat_rate' => $tenant?->vat_registered ? (float) $tenant->vat_rate : 0,
            'sscl_rate' => $tenant?->sscl_registered ? (float) $tenant->sscl_rate : 0,
        ];
    }
}
