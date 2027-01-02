<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['customer_id', 'delivery_lorry_id', 'year', 'month', 'bill_id'])]
class DeliveryMonthBill extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'month' => 'integer',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function lorry(): BelongsTo
    {
        return $this->belongsTo(DeliveryLorry::class, 'delivery_lorry_id');
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    public function settleOrders(): void
    {
        $bill = $this->bill()->first();
        if (! $bill || (float) $bill->balance_due > 0.009) {
            return;
        }

        $start = sprintf('%04d-%02d-01', $this->year, $this->month);
        $end = date('Y-m-t', strtotime($start));

        $orders = DeliveryOrder::query()
            ->with('assignments')
            ->where('customer_id', $this->customer_id)
            ->where('status', 'completed')
            ->whereHas('assignments', function ($query) use ($start, $end) {
                $query->where('delivery_lorry_id', $this->delivery_lorry_id)
                    ->where(function ($month) use ($start, $end) {
                        $month->where(function ($inner) use ($start, $end) {
                            $inner->whereDate('started_at', '>=', $start)
                                ->whereDate('started_at', '<=', $end);
                        })->orWhere(function ($inner) use ($start, $end) {
                            $inner->whereNull('started_at')
                                ->whereHas('order', fn ($order) => $order->whereDate('scheduled_on', '>=', $start)->whereDate('scheduled_on', '<=', $end));
                        });
                    });
            })
            ->get();

        foreach ($orders as $order) {
            $lorryIds = $order->assignments->pluck('delivery_lorry_id')->filter()->unique();
            $unpaid = DeliveryMonthBill::query()
                ->where('customer_id', $this->customer_id)
                ->where('year', $this->year)
                ->where('month', $this->month)
                ->whereIn('delivery_lorry_id', $lorryIds)
                ->whereHas('bill', fn ($query) => $query->where('balance_due', '>', 0.009))
                ->exists();
            $missing = $lorryIds->count() !== DeliveryMonthBill::query()
                ->where('customer_id', $this->customer_id)
                ->where('year', $this->year)
                ->where('month', $this->month)
                ->whereIn('delivery_lorry_id', $lorryIds)
                ->whereNotNull('bill_id')
                ->count();
            if (! $unpaid && ! $missing) {
                $order->update(['status' => 'settled']);
            }
        }
    }
}
