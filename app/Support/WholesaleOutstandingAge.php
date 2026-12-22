<?php

namespace App\Support;

use App\Models\Bill;
use App\Models\BillPayment;
use Illuminate\Support\Carbon;

class WholesaleOutstandingAge
{
    public static function startDate(Bill $bill): Carbon
    {
        return ($bill->delivery_date ?? $bill->admission_date ?? today())->copy()->startOfDay();
    }

    public static function chequeIssuedOn(BillPayment $payment): ?Carbon
    {
        if ($payment->method !== 'cheque' || $payment->cheque_status === BillPayment::CHEQUE_BOUNCED) {
            return null;
        }

        $date = $payment->cheque_date?->toDateString() ?: $payment->paid_at?->toDateString();

        return $date ? Carbon::parse($date)->startOfDay() : null;
    }

    public static function untilDate(Bill $bill, ?Carbon $asAt = null): Carbon
    {
        $asAt = ($asAt ?? today())->copy()->startOfDay();
        $latest = $bill->payments
            ->map(fn (BillPayment $payment) => self::chequeIssuedOn($payment))
            ->filter()
            ->sort()
            ->last();

        return $latest ?: $asAt;
    }

    public static function days(Bill $bill, ?Carbon $asAt = null): int
    {
        $from = self::startDate($bill);
        $until = self::untilDate($bill, $asAt);

        return $from->greaterThan($until) ? 0 : (int) $from->diffInDays($until);
    }

    public static function daysToCheque(Bill $bill, BillPayment $payment): ?int
    {
        $issued = self::chequeIssuedOn($payment);
        if (! $issued) {
            return null;
        }

        $from = self::startDate($bill);

        return $from->greaterThan($issued) ? 0 : (int) $from->diffInDays($issued);
    }
}
