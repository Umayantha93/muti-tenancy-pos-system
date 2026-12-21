<?php

namespace App\Support;

use App\Models\Bill;
use App\Models\WholesaleReturnInvoiceItem;

class WholesaleBillView
{
    public static function attach(Bill $bill): Bill
    {
        $bill->loadMissing(['salesRef:id,name,phone', 'returnInvoices.items.billItem', 'customer']);

        $outstanding = [];
        if ($bill->customer_id) {
            $outstanding = Bill::query()
                ->where('customer_id', $bill->customer_id)
                ->where('balance_due', '>', 0)
                ->whereNotIn('status', ['quotation', 'rejected'])
                ->orderBy('admission_date')
                ->orderBy('id')
                ->get(['id', 'bill_number', 'admission_date', 'owe_in_due_date', 'subtotal', 'amount_paid', 'amount_returned', 'balance_due', 'status'])
                ->map(fn (Bill $row) => [
                    'id' => $row->id,
                    'bill_number' => $row->bill_number,
                    'date' => $row->admission_date?->toDateString(),
                    'due_date' => $row->owe_in_due_date?->toDateString(),
                    'amount' => round((float) $row->subtotal, 2),
                    'paid' => round((float) $row->amount_paid, 2),
                    'returned' => round((float) $row->amount_returned, 2),
                    'balance_due' => round((float) $row->balance_due, 2),
                    'status' => $row->status,
                ])
                ->values()
                ->all();
        }

        $returned = WholesaleReturnInvoiceItem::query()
            ->whereIn('bill_item_id', $bill->items->pluck('id'))
            ->selectRaw('bill_item_id, SUM(quantity) as qty')
            ->groupBy('bill_item_id')
            ->pluck('qty', 'bill_item_id');

        $bill->setAttribute('customer_outstanding', $outstanding);
        $bill->setAttribute('returned_quantities', $returned);

        return $bill;
    }
}
