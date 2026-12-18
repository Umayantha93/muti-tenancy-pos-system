<?php

namespace App\Http\Controllers;

use App\Models\Bill;
use App\Models\Expense;
use App\Models\Part;
use App\Models\Payroll;
use App\Models\StockReceiptItem;
use App\Models\TenantPartner;
use App\Models\User;
use App\Services\BillProfitAnalyzer;
use App\Support\BranchQuery;
use App\Support\BusinessTypes;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class WholesaleController extends Controller
{
    public function reorder(Request $request): JsonResponse
    {
        $this->assertWholesale($request);

        $branchId = BranchQuery::idForRead($request);
        $parts = Part::query()->orderBy('name')->get(['id', 'name', 'sku', 'stock_qty', 'cost_price', 'price', 'stock_unit']);
        if ($branchId) {
            $qtys = \App\Models\BranchStock::query()->where('branch_id', $branchId)->whereNotNull('part_id')->pluck('qty', 'part_id');
            $parts->each(fn (Part $part) => $part->setAttribute('stock_qty', (float) ($qtys[$part->id] ?? 0)));
        }

        $low = $parts->filter(fn (Part $part) => BusinessTypes::isLowStock(BusinessTypes::WHOLESALE, $part->stock_qty))->values();
        $ids = $low->pluck('id')->all();
        $latest = $ids === []
            ? collect()
            : StockReceiptItem::query()
                ->where('item_type', 'part')
                ->whereIn('part_id', $ids)
                ->with('receipt.supplier:id,name')
                ->orderByDesc('id')
                ->get()
                ->unique('part_id')
                ->keyBy('part_id');

        $rows = $low->take(200)->map(function (Part $part) use ($latest) {
            $qty = (float) $part->stock_qty;
            $receipt = $latest->get($part->id);

            return [
                'id' => $part->id,
                'name' => $part->name,
                'sku' => $part->sku,
                'stock_qty' => $qty,
                'stock_unit' => $part->stock_unit,
                'cost_price' => $part->cost_price,
                'price' => $part->price,
                'suggested_qty' => round(max(0, 50 - $qty), 3),
                'supplier' => $receipt?->receipt?->supplier?->name,
            ];
        })->values();

        return response()->json([
            'total' => $low->count(),
            'data' => $rows,
        ]);
    }

    public function partners(Request $request): JsonResponse
    {
        $this->assertWholesale($request);
        abort_unless($request->user()->role === 'business_owner', 403);

        return response()->json(['data' => $this->partnerRows()]);
    }

    public function syncPartners(Request $request): JsonResponse
    {
        $this->assertWholesale($request);
        abort_unless($request->user()->role === 'business_owner', 403);

        $data = $request->validate([
            'partners' => ['required', 'array', 'min:1'],
            'partners.*.id' => ['nullable', 'integer'],
            'partners.*.name' => ['required', 'string', 'max:255'],
            'partners.*.phone' => ['nullable', 'regex:/^[0-9+() -]{7,20}$/'],
            'partners.*.profit_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'partners.*.email' => ['nullable', 'email', 'max:255'],
            'partners.*.password' => ['nullable', 'string', 'min:8'],
        ]);

        $sum = round(collect($data['partners'])->sum(fn (array $row) => (float) $row['profit_percent']), 2);
        if (abs($sum - 100) > 0.001) {
            throw ValidationException::withMessages([
                'partners' => ["Owner percentages must add up to 100. They add up to {$sum}."],
            ]);
        }

        $emails = collect($data['partners'])->pluck('email')->filter()->map(fn ($email) => strtolower((string) $email));
        if ($emails->count() !== $emails->unique()->count()) {
            throw ValidationException::withMessages([
                'partners' => ['Each owner needs a different email.'],
            ]);
        }

        $existing = TenantPartner::query()->get()->keyBy('id');
        $primary = $existing->firstWhere('is_primary', true);
        $incomingIds = collect($data['partners'])->pluck('id')->filter();
        if ($primary && ! $incomingIds->contains($primary->id)) {
            throw ValidationException::withMessages([
                'partners' => ['The first owner stays on the list. Change their percentage instead of removing them.'],
            ]);
        }

        DB::transaction(function () use ($data, $existing, $primary, $request) {
            $kept = [];
            foreach ($data['partners'] as $index => $row) {
                $partner = null;
                if (! empty($row['id'])) {
                    $partner = $existing->get((int) $row['id']);
                    if (! $partner) {
                        throw ValidationException::withMessages([
                            "partners.{$index}.id" => ['That owner is not on this company.'],
                        ]);
                    }
                } else {
                    $partner = new TenantPartner(['tenant_id' => $request->user()->tenant_id]);
                }

                $partner->fill([
                    'name' => $row['name'],
                    'phone' => $row['phone'] ?? null,
                    'profit_percent' => round((float) $row['profit_percent'], 2),
                    'is_primary' => $primary ? (bool) $partner->is_primary : $index === 0,
                ]);

                $email = isset($row['email']) ? strtolower(trim((string) $row['email'])) : '';
                if ($email !== '') {
                    $partner->user_id = $this->linkOwner($partner, $row, $email, $index, (int) $request->user()->tenant_id);
                } elseif (! $partner->user_id && ! empty($row['password'])) {
                    throw ValidationException::withMessages([
                        "partners.{$index}.email" => ['Add an email so this owner can sign in.'],
                    ]);
                }

                $partner->save();
                $kept[] = $partner->id;
            }

            TenantPartner::query()->whereNotIn('id', $kept)->where('is_primary', false)->delete();
        });

        return response()->json(['data' => $this->partnerRows()]);
    }

    public function profit(Request $request, BillProfitAnalyzer $analyzer): JsonResponse
    {
        $this->assertWholesale($request);
        abort_unless($request->user()->role === 'business_owner', 403);

        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $from = Carbon::parse($data['from'] ?? now()->startOfMonth())->startOfDay();
        $to = Carbon::parse($data['to'] ?? now())->endOfDay();

        $bills = BranchQuery::constrain(Bill::query())
            ->with(['items.part', 'refunds.items'])
            ->whereDate('admission_date', '>=', $from->toDateString())
            ->whereDate('admission_date', '<=', $to->toDateString())
            ->get();

        $gross = 0.0;
        $unpaid = 0.0;
        foreach ($bills as $bill) {
            $gross += $analyzer->summarize($bill)['profit'];
            $unpaid += (float) $bill->balance_due;
        }
        $gross = round($gross, 2);
        $unpaid = round($unpaid, 2);

        // Item cost is already inside bill profit. Stock purchases — including
        // opening stock saved without a supplier — stay out of this total.
        $expenses = round((float) BranchQuery::constrain(Expense::query())
            ->whereNull('stock_receipt_id')
            ->where('category', '!=', 'inventory')
            ->whereDate('expense_date', '>=', $from->toDateString())
            ->whereDate('expense_date', '<=', $to->toDateString())
            ->sum('amount'), 2);
        $payroll = $this->payrollTotal($from, $to);
        $net = round($gross - $expenses - $payroll, 2);

        $partners = TenantPartner::query()->orderByDesc('is_primary')->orderBy('id')->get();
        $assigned = 0.0;
        $shares = $partners->values()->map(function (TenantPartner $partner, int $index) use ($partners, $net, &$assigned) {
            if ($index === $partners->count() - 1) {
                $share = round($net - $assigned, 2);
            } else {
                $share = round($net * ((float) $partner->profit_percent) / 100, 2);
                $assigned += $share;
            }

            return [
                'id' => $partner->id,
                'name' => $partner->name,
                'profit_percent' => $partner->profit_percent,
                'share' => $share,
            ];
        })->values();

        return response()->json([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'gross_profit' => $gross,
            'expenses' => $expenses,
            'payroll' => $payroll,
            'net_profit' => $net,
            'still_on_credit' => $unpaid,
            'partners' => $shares,
        ]);
    }

    private function payrollTotal(Carbon $from, Carbon $to): float
    {
        return round((float) BranchQuery::constrain(Payroll::query())
            ->where(function ($query) use ($from) {
                $query->where('year', '>', $from->year)
                    ->orWhere(fn ($month) => $month->where('year', $from->year)->where('month', '>=', $from->month));
            })
            ->where(function ($query) use ($to) {
                $query->where('year', '<', $to->year)
                    ->orWhere(fn ($month) => $month->where('year', $to->year)->where('month', '<=', $to->month));
            })
            ->sum('net_salary'), 2);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function linkOwner(TenantPartner $partner, array $row, string $email, int $index, int $tenantId): int
    {
        $user = $partner->user_id ? User::query()->find($partner->user_id) : null;
        $taken = User::withTrashed()->where('email', $email)->when($user, fn ($query) => $query->where('id', '!=', $user->id))->exists();
        if ($taken) {
            throw ValidationException::withMessages([
                "partners.{$index}.email" => ['That email is already in use.'],
            ]);
        }

        if (! $user) {
            if (empty($row['password'])) {
                throw ValidationException::withMessages([
                    "partners.{$index}.password" => ['Set a password so this owner can sign in.'],
                ]);
            }

            $user = User::create([
                'tenant_id' => $tenantId,
                'name' => $row['name'],
                'email' => $email,
                'password' => Hash::make($row['password']),
                'role' => 'business_owner',
                'status' => 'active',
            ]);

            return $user->id;
        }

        $updates = ['name' => $row['name'], 'email' => $email];
        if (! empty($row['password'])) {
            $updates['password'] = Hash::make($row['password']);
        }
        $user->update($updates);

        return $user->id;
    }

    /**
     * @return \Illuminate\Support\Collection<int, TenantPartner>
     */
    private function partnerRows()
    {
        return TenantPartner::query()
            ->with('user:id,name,email')
            ->orderByDesc('is_primary')
            ->orderBy('id')
            ->get()
            ->each(function (TenantPartner $partner) {
                $partner->setAttribute('email', $partner->user?->email);
            });
    }

    private function assertWholesale(Request $request): void
    {
        $type = BusinessTypes::normalizeLegacy((string) ($request->user()->tenant?->business_type ?? ''));
        abort_unless($type === BusinessTypes::WHOLESALE, 403, 'This is for wholesale companies.');
    }
}
