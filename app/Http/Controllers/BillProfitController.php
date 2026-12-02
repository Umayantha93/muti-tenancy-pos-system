<?php

namespace App\Http\Controllers;

use App\Models\Bill;
use App\Services\BillProfitAnalyzer;
use App\Support\BranchQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BillProfitController extends Controller
{
    public function index(Request $request, BillProfitAnalyzer $analyzer): JsonResponse
    {
        $data = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'job_kind' => ['nullable', Rule::in([Bill::JOB_KIND_SERVICE, Bill::JOB_KIND_REPAIR, Bill::JOB_KIND_BOTH, Bill::JOB_KIND_PAINT, Bill::JOB_KIND_PARTS_SALE, Bill::JOB_KIND_INSTALLATION])],
            'search' => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $from = $data['date_from'] ?? now()->subDays(29)->toDateString();
        $to = $data['date_to'] ?? now()->toDateString();
        $jobKind = $data['job_kind'] ?? null;
        $search = trim((string) ($data['search'] ?? ''));

        $base = fn () => BranchQuery::constrain(Bill::query())
            ->whereDate('admission_date', '>=', $from)
            ->whereDate('admission_date', '<=', $to)
            ->when($jobKind === Bill::JOB_KIND_SERVICE, fn ($query) => $query->whereIn('job_kind', [Bill::JOB_KIND_SERVICE, Bill::JOB_KIND_BOTH]))
            ->when($jobKind === Bill::JOB_KIND_REPAIR, fn ($query) => $query->whereIn('job_kind', [Bill::JOB_KIND_REPAIR, Bill::JOB_KIND_BOTH]))
            ->when($jobKind && ! in_array($jobKind, [Bill::JOB_KIND_SERVICE, Bill::JOB_KIND_REPAIR], true), fn ($query) => $query->where('job_kind', $jobKind));

        $bills = $base()
            ->with(['customer', 'vehicle', 'items.part', 'payments', 'refunds.items', 'branch:id,name,code'])
            ->when($search !== '', function ($query) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $query->where(fn ($nested) => $nested
                    ->where('bill_number', 'like', $like)
                    ->orWhereHas('customer', fn ($customer) => $customer->where('name', 'like', $like)->orWhere('phone', 'like', $like))
                    ->orWhereHas('vehicle', fn ($vehicle) => $vehicle->where('number_plate', 'like', $like)));
            })
            ->latest('admission_date')
            ->orderByDesc('id')
            ->paginate($data['per_page'] ?? 50);

        $summaries = collect($bills->items())->map(function (Bill $bill) use ($analyzer) {
            $summary = $analyzer->summarize($bill);

            return [
                'id' => $bill->id,
                'bill_number' => $bill->bill_number,
                'admission_date' => $bill->admission_date?->toDateString(),
                'status' => $bill->status,
                'owe_in_due_date' => $bill->owe_in_due_date?->toDateString(),
                'customer' => $bill->customer,
                'vehicle' => $bill->vehicle,
                'branch' => $bill->branch,
                'amount_paid' => $bill->amount_paid,
                'amount_refunded' => $bill->amount_refunded,
                'balance_due' => $bill->balance_due,
                'subtotal' => $bill->subtotal,
                ...$summary,
            ];
        });

        $allForPeriod = $base()->with(['items.part', 'refunds.items'])->get();
        $allForPeriod->loadMissing(['items.part', 'refunds.items']);

        $totals = $allForPeriod->reduce(function (array $carry, Bill $bill) use ($analyzer, $jobKind) {
            if ($bill->job_kind === Bill::JOB_KIND_BOTH && ($jobKind === null || $jobKind === Bill::JOB_KIND_BOTH)) {
                $summary = $analyzer->summarize($bill);
                $split = $analyzer->sectionSplit($bill);
                $carry['total_revenue'] += $summary['revenue'];
                $carry['total_cogs'] += $summary['cogs'];
                $carry['gross_profit'] += $summary['profit'];
                $this->addActivity($carry, $summary);
                foreach (['service', 'repair'] as $bucket) {
                    $carry["{$bucket}_revenue"] += $split[$bucket]['revenue'];
                    $carry["{$bucket}_cogs"] += $split[$bucket]['cogs'];
                    $carry["{$bucket}_gross_profit"] += $split[$bucket]['profit'];
                    $carry["{$bucket}_count"]++;
                }
                if ($summary['billing_type'] === 'credit') {
                    $carry['credit_count']++;
                    $carry['credit_generated'] += $summary['revenue'];
                    $carry['credit_collected'] += (float) $bill->amount_paid;
                    $carry['credit_pending'] += (float) $bill->balance_due;
                }

                return $carry;
            }
            if ($bill->job_kind === Bill::JOB_KIND_BOTH && in_array($jobKind, [Bill::JOB_KIND_SERVICE, Bill::JOB_KIND_REPAIR], true)) {
                $split = $analyzer->sectionSplit($bill);
                $part = $split[$jobKind];
                $carry['total_revenue'] += $part['revenue'];
                $carry['total_cogs'] += $part['cogs'];
                $carry['gross_profit'] += $part['profit'];
                $this->addActivity($carry, $analyzer->allocateActivity(
                    $analyzer->activitySplit($bill, $jobKind),
                    $part['revenue'],
                    $part['cogs'],
                ));
                $carry["{$jobKind}_revenue"] += $part['revenue'];
                $carry["{$jobKind}_cogs"] += $part['cogs'];
                $carry["{$jobKind}_gross_profit"] += $part['profit'];
                $carry["{$jobKind}_count"]++;

                return $carry;
            }
            $summary = $analyzer->summarize($bill);
            $kind = match ($summary['job_kind']) {
                Bill::JOB_KIND_SERVICE => 'service',
                Bill::JOB_KIND_PARTS_SALE => 'parts_sale',
                default => 'repair',
            };
            $carry['total_revenue'] += $summary['revenue'];
            $carry['total_cogs'] += $summary['cogs'];
            $carry['gross_profit'] += $summary['profit'];
            $this->addActivity($carry, $summary);
            $carry["{$kind}_revenue"] += $summary['revenue'];
            $carry["{$kind}_cogs"] += $summary['cogs'];
            $carry["{$kind}_gross_profit"] += $summary['profit'];
            $carry["{$kind}_count"]++;
            if ($summary['billing_type'] === 'credit') {
                $carry['credit_count']++;
                $carry['credit_generated'] += $summary['revenue'];
                $carry['credit_collected'] += (float) $bill->amount_paid;
                $carry['credit_pending'] += (float) $bill->balance_due;
            }

            return $carry;
        }, [
            'total_revenue' => 0.0,
            'total_cogs' => 0.0,
            'gross_profit' => 0.0,
            'service_revenue' => 0.0,
            'service_cogs' => 0.0,
            'service_gross_profit' => 0.0,
            'service_count' => 0,
            'repair_revenue' => 0.0,
            'repair_cogs' => 0.0,
            'repair_gross_profit' => 0.0,
            'repair_count' => 0,
            'parts_sale_revenue' => 0.0,
            'parts_sale_cogs' => 0.0,
            'parts_sale_gross_profit' => 0.0,
            'parts_sale_count' => 0,
            'work_revenue' => 0.0,
            'work_cogs' => 0.0,
            'work_profit' => 0.0,
            'goods_revenue' => 0.0,
            'goods_cogs' => 0.0,
            'goods_profit' => 0.0,
            'credit_count' => 0,
            'credit_generated' => 0.0,
            'credit_collected' => 0.0,
            'credit_pending' => 0.0,
        ]);

        foreach (['total', 'service', 'repair', 'parts_sale', 'work', 'goods'] as $prefix) {
            $totals["{$prefix}_revenue"] = round($totals["{$prefix}_revenue"], 2);
            $totals["{$prefix}_cogs"] = round($totals["{$prefix}_cogs"], 2);
            $profitKey = match ($prefix) {
                'total' => 'gross_profit',
                'work', 'goods' => "{$prefix}_profit",
                default => "{$prefix}_gross_profit",
            };
            $totals[$profitKey] = round($totals[$profitKey], 2);
        }
        $totals['margin'] = $totals['total_revenue'] > 0
            ? round(($totals['gross_profit'] / $totals['total_revenue']) * 100, 1)
            : 0.0;
        $totals['service_margin'] = $totals['service_revenue'] > 0
            ? round(($totals['service_gross_profit'] / $totals['service_revenue']) * 100, 1)
            : 0.0;
        $totals['repair_margin'] = $totals['repair_revenue'] > 0
            ? round(($totals['repair_gross_profit'] / $totals['repair_revenue']) * 100, 1)
            : 0.0;
        $totals['parts_sale_margin'] = $totals['parts_sale_revenue'] > 0
            ? round(($totals['parts_sale_gross_profit'] / $totals['parts_sale_revenue']) * 100, 1)
            : 0.0;
        $totals['work_margin'] = $totals['work_revenue'] > 0
            ? round(($totals['work_profit'] / $totals['work_revenue']) * 100, 1)
            : 0.0;
        $totals['goods_margin'] = $totals['goods_revenue'] > 0
            ? round(($totals['goods_profit'] / $totals['goods_revenue']) * 100, 1)
            : 0.0;
        $totals['credit_generated'] = round($totals['credit_generated'], 2);
        $totals['credit_collected'] = round($totals['credit_collected'], 2);
        $totals['credit_pending'] = round($totals['credit_pending'], 2);

        $bills->setCollection($summaries);

        return $this->moneyJson([
            'period' => ['date_from' => $from, 'date_to' => $to],
            'job_kind' => $jobKind,
            ...$totals,
            'bills' => $bills->toArray(),
        ]);
    }

    public function show(Bill $bill, BillProfitAnalyzer $analyzer): JsonResponse
    {
        $bill->loadMissing(['customer', 'vehicle', 'items.part', 'payments', 'refunds.items', 'branch:id,name,code']);
        $summary = $analyzer->summarize($bill);

        return $this->moneyJson([
            'id' => $bill->id,
            'bill_number' => $bill->bill_number,
            'admission_date' => $bill->admission_date?->toDateString(),
            'status' => $bill->status,
            'owe_in_due_date' => $bill->owe_in_due_date?->toDateString(),
            'closed_at' => $bill->closed_at,
            'customer' => $bill->customer,
            'vehicle' => $bill->vehicle,
            'branch' => $bill->branch,
            'payments' => $bill->payments,
            'amount_paid' => $bill->amount_paid,
            'amount_refunded' => $bill->amount_refunded,
            'balance_due' => $bill->balance_due,
            'subtotal' => $bill->subtotal,
            'total_deductions' => $bill->total_deductions,
            ...$summary,
        ]);
    }

    /**
     * @param  array<string, float|int>  $carry
     * @param  array<string, float|int>  $split
     */
    private function addActivity(array &$carry, array $split): void
    {
        foreach (['work', 'goods'] as $side) {
            $carry["{$side}_revenue"] += $split["{$side}_revenue"];
            $carry["{$side}_cogs"] += $split["{$side}_cogs"];
            $carry["{$side}_profit"] += $split["{$side}_profit"];
        }
    }
}
