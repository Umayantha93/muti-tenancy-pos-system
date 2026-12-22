<?php

namespace App\Http\Controllers;

use App\Models\Bill;
use App\Models\BillItem;
use App\Models\BillPayment;
use App\Models\Customer;
use App\Models\User;
use App\Models\WholesaleReturnInvoice;
use App\Models\WholesaleReturnInvoiceItem;
use App\Models\WholesaleTarget;
use App\Services\BillCalculator;
use App\Support\BranchQuery;
use App\Support\BusinessTypes;
use App\Support\WholesaleBillView;
use App\Support\WholesaleOutstandingAge;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WholesaleTradeController extends Controller
{
    public function salesRefs(Request $request): JsonResponse
    {
        $this->assertWholesale($request);

        return response()->json(
            User::query()
                ->where('tenant_id', $request->user()->tenant_id)
                ->where('role', 'sales_ref')
                ->where('status', 'active')
                ->orderBy('name')
                ->get(['id', 'name', 'phone', 'email'])
        );
    }

    public function approve(Request $request, Bill $bill, BillCalculator $calculator): JsonResponse
    {
        $this->assertWholesale($request);
        abort_unless($request->user()->role === 'business_owner', 403, 'Only the company can approve a sales ref bill.');
        abort_unless($bill->status === 'quotation', 422, 'This bill is not waiting for approval.');

        $data = $request->validate([
            'settlement' => ['required', Rule::in(['paid', 'owe_in'])],
            'payment_method' => ['nullable', 'string', 'max:50'],
            'override_credit_limit' => ['sometimes', 'boolean'],
        ]);

        $bill = DB::transaction(function () use ($request, $bill, $data, $calculator) {
            $locked = Bill::query()->lockForUpdate()->findOrFail($bill->id);
            abort_unless($locked->status === 'quotation', 422, 'This bill is not waiting for approval.');
            $locked->load(['items.part', 'customer']);

            foreach ($locked->items as $item) {
                if ($item->part_id && $item->part) {
                    $item->part->takeStock((float) $item->quantity, $locked->branch_id, true);
                }
            }

            $locked->update([
                'status' => 'open',
                'approved_at' => now(),
                'approved_by' => $request->user()->id,
                'rejected_at' => null,
                'rejected_by' => null,
                'rejection_comment' => null,
            ]);
            $calculator->recalculate($locked->fresh());
            $fresh = $locked->fresh();

            if ($data['settlement'] === 'paid') {
                $due = (float) $fresh->balance_due;
                if ($due > 0) {
                    BillPayment::create([
                        'bill_id' => $fresh->id,
                        'amount' => $due,
                        'method' => $data['payment_method'] ?? 'cash',
                        'paid_at' => now(),
                        'received_by' => $request->user()->id,
                    ]);
                    $calculator->recalculate($fresh->fresh());
                }
            } else {
                $customer = $fresh->customer;
                if (! $customer?->phone || $customer->phone === '0000000000') {
                    throw ValidationException::withMessages([
                        'settlement' => ['Choose a customer before putting this sale on credit.'],
                    ]);
                }
                $this->guardCreditLimit($request, $customer, $fresh);
                if ((float) $fresh->balance_due > 0) {
                    $terms = max(0, (int) ($customer->payment_terms_days ?? 30));
                    $from = $fresh->delivery_date ?? $fresh->admission_date ?? today();
                    $fresh->update([
                        'status' => 'open',
                        'owe_in_due_date' => $from->copy()->addDays($terms)->toDateString(),
                    ]);
                }
            }

            if ($fresh->source_type && $fresh->source_id) {
                $fresh->source?->update(['status' => 'completed']);
            }

            return $fresh->fresh();
        });

        $bill->load([
            'customer', 'items.part', 'payments', 'salesRef:id,name,phone', 'returnInvoices.items',
        ]);
        $bill->hideRejectionCommentUnlessVisible($request->user());

        return $this->moneyJson(WholesaleBillView::attach($bill));
    }

    public function reject(Request $request, Bill $bill): JsonResponse
    {
        $this->assertWholesale($request);
        abort_unless($request->user()->role === 'business_owner', 403, 'Only the company can reject a sales ref bill.');
        abort_unless($bill->status === 'quotation', 422, 'This bill is not waiting for approval.');

        $data = $request->validate([
            'comment' => ['required', 'string', 'max:1000'],
        ]);

        $bill->update([
            'status' => 'rejected',
            'rejected_at' => now(),
            'rejected_by' => $request->user()->id,
            'rejection_comment' => trim($data['comment']),
        ]);

        $bill->load(['customer', 'items.part', 'payments', 'salesRef:id,name,phone', 'returnInvoices.items']);
        $bill->hideRejectionCommentUnlessVisible($request->user());

        return $this->moneyJson(WholesaleBillView::attach($bill));
    }

    public function resubmit(Request $request, Bill $bill): JsonResponse
    {
        $this->assertWholesale($request);
        abort_unless($request->user()->isSalesRef(), 403, 'Only the sales ref can send a rejected quotation back for review.');
        abort_unless($bill->status === 'rejected', 422, 'This quotation is not waiting for a fix.');
        abort_unless((int) $bill->sales_ref_id === (int) $request->user()->id, 403, 'This quotation belongs to another sales ref.');
        abort_if($bill->items()->count() === 0, 422, 'Add at least one item before sending this quotation back.');

        $bill->update([
            'status' => 'quotation',
            'rejected_at' => null,
            'rejected_by' => null,
            'rejection_comment' => null,
        ]);

        $bill->load(['customer', 'items.part', 'payments', 'salesRef:id,name,phone', 'returnInvoices.items']);
        $bill->hideRejectionCommentUnlessVisible($request->user());

        return $this->moneyJson(WholesaleBillView::attach($bill));
    }

    public function updateDeliveryDate(Request $request, Bill $bill): JsonResponse
    {
        $this->assertWholesale($request);
        abort_unless($bill->job_kind === Bill::JOB_KIND_PARTS_SALE, 422, 'Delivery date is for wholesale sales.');
        $user = $request->user();
        $ownsBill = $user->isSalesRef() && (int) $bill->sales_ref_id === (int) $user->id;
        abort_unless(in_array($user->role, ['business_owner', 'staff'], true) || $ownsBill, 403, 'You can set the delivery date on your own bills.');

        $data = $request->validate([
            'delivery_date' => ['required', 'date'],
        ]);

        $bill->loadMissing('customer');
        $bill->delivery_date = $data['delivery_date'];
        if ($bill->owe_in_due_date) {
            $terms = max(0, (int) ($bill->customer?->payment_terms_days ?? 30));
            $bill->owe_in_due_date = \Illuminate\Support\Carbon::parse($data['delivery_date'])->addDays($terms)->toDateString();
        }
        $bill->save();

        $bill->load(['customer', 'items.part', 'payments', 'salesRef:id,name,phone', 'returnInvoices.items']);
        $bill->hideRejectionCommentUnlessVisible($user);

        return $this->moneyJson(WholesaleBillView::attach($bill));
    }

    public function storeReturn(Request $request, Bill $bill, BillCalculator $calculator): JsonResponse
    {
        $this->assertWholesale($request);
        abort_if($bill->isQuotation(), 422, 'Approve the quotation before recording a return.');
        abort_unless($bill->job_kind === Bill::JOB_KIND_PARTS_SALE, 422, 'Returns are for wholesale sales.');

        $data = $request->validate([
            'kind' => ['required', Rule::in([WholesaleReturnInvoice::KIND_DAMAGED, WholesaleReturnInvoice::KIND_UNSOLD])],
            'notes' => ['nullable', 'string', 'max:1000'],
            'returned_at' => ['nullable', 'date'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.bill_item_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
        ]);

        $invoice = DB::transaction(function () use ($request, $bill, $data, $calculator) {
            $locked = Bill::query()->lockForUpdate()->findOrFail($bill->id);
            abort_if($locked->isQuotation(), 422, 'Approve the quotation before recording a return.');

            $itemIds = collect($data['items'])->pluck('bill_item_id')->map(fn ($id) => (int) $id)->all();
            $billItems = BillItem::query()
                ->where('bill_id', $locked->id)
                ->where('type', 'part')
                ->whereIn('id', $itemIds)
                ->with('part')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $already = WholesaleReturnInvoiceItem::query()
                ->whereIn('bill_item_id', $itemIds)
                ->selectRaw('bill_item_id, SUM(quantity) as qty')
                ->groupBy('bill_item_id')
                ->pluck('qty', 'bill_item_id');

            $allLines = BillItem::query()
                ->where('bill_id', $locked->id)
                ->where('type', 'part')
                ->get();
            $returnedAll = WholesaleReturnInvoiceItem::query()
                ->whereIn('bill_item_id', $allLines->pluck('id'))
                ->selectRaw('bill_item_id, SUM(quantity) as qty')
                ->groupBy('bill_item_id')
                ->pluck('qty', 'bill_item_id');

            $asked = collect($data['items'])->mapWithKeys(fn ($line) => [(int) $line['bill_item_id'] => (float) $line['quantity']]);
            $complete = $allLines->every(function (BillItem $item) use ($returnedAll, $asked) {
                $remaining = (float) $item->quantity - (float) ($returnedAll[$item->id] ?? 0);
                $take = (float) ($asked[$item->id] ?? 0);

                return $remaining <= 0.0001 || $take + 0.0001 >= $remaining;
            });
            if ($complete) {
                throw ValidationException::withMessages([
                    'items' => ['A complete order cannot be returned. Return the damaged or unsold quantity and leave the rest delivered.'],
                ]);
            }

            $restock = $data['kind'] === WholesaleReturnInvoice::KIND_UNSOLD;
            $invoice = WholesaleReturnInvoice::create([
                'bill_id' => $locked->id,
                'customer_id' => $locked->customer_id,
                'return_number' => 'RET-'.now()->format('Ymd').'-'.strtoupper(str()->random(6)),
                'kind' => $data['kind'],
                'notes' => $data['notes'] ?? null,
                'returned_at' => $data['returned_at'] ?? today()->toDateString(),
                'created_by' => $request->user()->id,
                'branch_id' => $locked->branch_id,
            ]);

            $total = 0.0;
            foreach ($data['items'] as $line) {
                $item = $billItems->get((int) $line['bill_item_id']);
                if (! $item) {
                    throw ValidationException::withMessages(['items' => ['That item is not on this bill.']]);
                }
                $qty = (float) $line['quantity'];
                $remaining = (float) $item->quantity - (float) ($already[$item->id] ?? 0);
                if ($qty - $remaining > 0.0001) {
                    throw ValidationException::withMessages([
                        'items' => ['You can return at most '.rtrim(rtrim(number_format($remaining, 3, '.', ''), '0'), '.').' of '.$item->description.'.'],
                    ]);
                }
                $lineTotal = round($qty * (float) $item->unit_price, 2);
                $total += $lineTotal;
                WholesaleReturnInvoiceItem::create([
                    'return_invoice_id' => $invoice->id,
                    'bill_item_id' => $item->id,
                    'part_id' => $item->part_id,
                    'quantity' => $qty,
                    'unit_price' => $item->unit_price,
                    'line_total' => $lineTotal,
                    'restock' => $restock,
                ]);
                if ($restock && $item->part) {
                    $item->part->returnStock($qty, $locked->branch_id);
                }
            }

            $invoice->update(['total' => round($total, 2)]);
            $locked->update([
                'amount_returned' => round((float) $locked->amount_returned + $total, 2),
            ]);
            $calculator->recalculate($locked->fresh());

            return $invoice->load(['items.billItem', 'creator:id,name', 'bill:id,bill_number']);
        });

        return $this->moneyJson($invoice, 201);
    }

    public function showReturn(Request $request, WholesaleReturnInvoice $returnInvoice): JsonResponse
    {
        $this->assertWholesale($request);

        return $this->moneyJson($returnInvoice->load([
            'items.billItem',
            'customer',
            'bill:id,bill_number,admission_date,quotation_date,delivery_date,sales_ref_id',
            'bill.salesRef:id,name,phone',
            'creator:id,name',
        ])->setAttribute('tenant', $request->user()->tenant?->only(['business_name', 'contact_phone', 'contact_email', 'address'])));
    }

    public function targets(Request $request): JsonResponse
    {
        $this->assertWholesale($request);
        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'sales_ref_id' => ['nullable', 'integer'],
        ]);
        $from = $data['from'] ?? now()->startOfMonth()->toDateString();
        $to = $data['to'] ?? now()->endOfMonth()->toDateString();

        return response()->json($this->targetReport($request, $from, $to, $this->requestedSalesRefId($request)));
    }

    public function targetDetails(Request $request): JsonResponse
    {
        $this->assertWholesale($request);
        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'sales_ref_id' => ['required', 'integer'],
            'kind' => ['required', Rule::in([WholesaleTarget::KIND_SALE, WholesaleTarget::KIND_PDC])],
        ]);
        $salesRefId = $this->requestedSalesRefId($request, (int) $data['sales_ref_id']);
        abort_unless($salesRefId, 422, 'Choose a sales ref.');
        $from = $data['from'] ?? now()->startOfMonth()->toDateString();
        $to = $data['to'] ?? now()->endOfMonth()->toDateString();

        $bills = Bill::query()
            ->with(['customer:id,name,area,sales_ref_id', 'salesRef:id,name', 'payments'])
            ->where('job_kind', Bill::JOB_KIND_PARTS_SALE)
            ->whereNotIn('status', ['quotation', 'rejected'])
            ->whereDate('admission_date', '>=', $from)
            ->whereDate('admission_date', '<=', $to)
            ->where(function ($query) use ($salesRefId) {
                $query->where('sales_ref_id', $salesRefId)
                    ->orWhere(function ($nested) use ($salesRefId) {
                        $nested->whereNull('sales_ref_id')
                            ->whereHas('customer', fn ($customer) => $customer->where('sales_ref_id', $salesRefId));
                    });
            })
            ->tap(fn ($query) => BranchQuery::constrain($query))
            ->orderBy('admission_date')
            ->orderBy('id')
            ->get();

        $returns = WholesaleReturnInvoice::query()
            ->with(['bill.customer:id,name,sales_ref_id', 'bill.salesRef:id,name'])
            ->whereDate('returned_at', '>=', $from)
            ->whereDate('returned_at', '<=', $to)
            ->whereHas('bill', function ($query) use ($salesRefId) {
                $query->where('sales_ref_id', $salesRefId)
                    ->orWhere(function ($nested) use ($salesRefId) {
                        $nested->whereNull('sales_ref_id')
                            ->whereHas('customer', fn ($customer) => $customer->where('sales_ref_id', $salesRefId));
                    });
            })
            ->orderBy('returned_at')
            ->get();

        $creditByBill = $returns->where('kind', WholesaleReturnInvoice::KIND_DAMAGED)->groupBy('bill_id')
            ->map(fn ($group) => round((float) $group->sum('total'), 2));
        $srnByBill = $returns->where('kind', WholesaleReturnInvoice::KIND_UNSOLD)->groupBy('bill_id')
            ->map(fn ($group) => round((float) $group->sum('total'), 2));

        $sales = $bills->map(function (Bill $bill) use ($creditByBill, $srnByBill) {
            $credit = (float) ($creditByBill[$bill->id] ?? 0);
            $srn = (float) ($srnByBill[$bill->id] ?? 0);
            $total = (float) $bill->subtotal + (float) $bill->vat_amount + (float) $bill->sscl_amount - (float) $bill->total_deductions;

            return [
                'bill_id' => $bill->id,
                'bill_number' => $bill->bill_number,
                'customer' => $bill->customer?->name,
                'date' => $bill->admission_date?->toDateString(),
                'delivery_date' => $bill->delivery_date?->toDateString(),
                'total_sale' => round($total, 2),
                'srn' => $srn,
                'credit_note' => $credit,
                'actual' => round($total - $credit, 2),
            ];
        })->values();

        $collections = [];
        foreach ($bills as $bill) {
            foreach ($bill->payments as $payment) {
                $collected = $payment->method !== 'cheque' || $payment->cheque_status === BillPayment::CHEQUE_CLEARED;
                $collections[] = [
                    'bill_id' => $bill->id,
                    'bill_number' => $bill->bill_number,
                    'customer' => $bill->customer?->name,
                    'method' => $payment->method,
                    'cheque_number' => $payment->cheque_number,
                    'cheque_status' => $payment->cheque_status,
                    'amount' => round((float) $payment->amount, 2),
                    'date' => $payment->cheque_date?->toDateString() ?: $payment->paid_at?->toDateString(),
                    'collected' => $collected,
                ];
            }
        }
        return response()->json([
            'from' => $from,
            'to' => $to,
            'sales_ref_id' => $salesRefId,
            'kind' => $data['kind'],
            'sales' => $data['kind'] === WholesaleTarget::KIND_SALE ? $sales : [],
            'collections' => $data['kind'] === WholesaleTarget::KIND_PDC ? $collections : [],
        ]);
    }

    public function storeTarget(Request $request): JsonResponse
    {
        $this->assertWholesale($request);
        abort_unless($request->user()->role === 'business_owner', 403);

        $data = $request->validate([
            'sales_ref_id' => ['required', 'integer', Rule::exists('users', 'id')->where('tenant_id', $request->user()->tenant_id)->where('role', 'sales_ref')],
            'area' => ['nullable', 'string', 'max:120'],
            'kind' => ['required', Rule::in([WholesaleTarget::KIND_SALE, WholesaleTarget::KIND_PDC])],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
            'amount' => ['required', 'numeric', 'min:0'],
        ]);

        $monthStart = \Illuminate\Support\Carbon::parse($data['starts_on'])->startOfMonth()->toDateString();
        $monthEnd = \Illuminate\Support\Carbon::parse($data['starts_on'])->endOfMonth()->toDateString();

        $target = DB::transaction(function () use ($data, $monthStart, $monthEnd) {
            $existing = WholesaleTarget::query()
                ->where('sales_ref_id', $data['sales_ref_id'])
                ->where('kind', $data['kind'])
                ->whereDate('starts_on', '<=', $monthEnd)
                ->whereDate('ends_on', '>=', $monthStart)
                ->orderBy('id')
                ->get();

            $target = $existing->first() ?? new WholesaleTarget;
            $target->fill([
                'sales_ref_id' => $data['sales_ref_id'],
                'area' => $data['area'] ?? '',
                'kind' => $data['kind'],
                'starts_on' => $monthStart,
                'ends_on' => $monthEnd,
                'amount' => $data['amount'],
            ])->save();

            $existing->slice(1)->each->delete();

            return $target;
        });

        return response()->json($target->load('salesRef:id,name,phone'), $target->wasRecentlyCreated ? 201 : 200);
    }

    public function destroyTarget(Request $request, WholesaleTarget $target): JsonResponse
    {
        $this->assertWholesale($request);
        abort_unless($request->user()->role === 'business_owner', 403);
        $target->delete();

        return response()->json(null, 204);
    }

    public function outstandingPdf(Request $request): Response
    {
        $this->assertWholesale($request);
        $asAt = today();
        $salesRefId = $this->requestedSalesRefId($request);

        $customers = Customer::query()
            ->with(['salesRef:id,name,phone'])
            ->where(function ($query) use ($salesRefId) {
                $query->whereHas('bills', function ($bills) use ($salesRefId) {
                    $bills->issuedOutstanding();
                    if ($salesRefId) {
                        $bills->forSalesRef($salesRefId);
                    }
                })->orWhereHas('bills', function ($bills) use ($salesRefId) {
                    $bills->whereNotIn('status', ['quotation', 'rejected'])
                        ->whereHas('payments', function ($payments) {
                            $payments->where('method', 'cheque')->where('cheque_status', BillPayment::CHEQUE_PENDING);
                        });
                    if ($salesRefId) {
                        $bills->forSalesRef($salesRefId);
                    }
                });
            })
            ->orderBy('name')
            ->get();

        $options = new Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($this->outstandingHtml($request, $customers, $asAt->toDateString(), $salesRefId), 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="credit-outstanding.pdf"',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function targetReport(Request $request, string $from, string $to, ?int $salesRefId = null): array
    {
        $targets = WholesaleTarget::query()
            ->with('salesRef:id,name,phone')
            ->whereDate('starts_on', '<=', $to)
            ->whereDate('ends_on', '>=', $from)
            ->when($salesRefId, fn ($query) => $query->where('sales_ref_id', $salesRefId))
            ->get();

        $bills = Bill::query()
            ->with(['customer:id,name,area,sales_ref_id', 'salesRef:id,name,phone', 'payments'])
            ->where('job_kind', Bill::JOB_KIND_PARTS_SALE)
            ->whereNotIn('status', ['quotation', 'rejected'])
            ->whereDate('admission_date', '>=', $from)
            ->whereDate('admission_date', '<=', $to)
            ->when($salesRefId, fn ($query) => $query->where(function ($nested) use ($salesRefId) {
                $nested->where('sales_ref_id', $salesRefId)
                    ->orWhere(function ($unassigned) use ($salesRefId) {
                        $unassigned->whereNull('sales_ref_id')
                            ->whereHas('customer', fn ($customer) => $customer->where('sales_ref_id', $salesRefId));
                    });
            }))
            ->tap(fn ($query) => BranchQuery::constrain($query))
            ->get();

        $returns = WholesaleReturnInvoice::query()
            ->with(['bill.customer:id,area,sales_ref_id', 'bill.salesRef:id,name'])
            ->whereDate('returned_at', '>=', $from)
            ->whereDate('returned_at', '<=', $to)
            ->when($salesRefId, fn ($query) => $query->whereHas('bill', function ($bill) use ($salesRefId) {
                $bill->where('sales_ref_id', $salesRefId)
                    ->orWhere(function ($unassigned) use ($salesRefId) {
                        $unassigned->whereNull('sales_ref_id')
                            ->whereHas('customer', fn ($customer) => $customer->where('sales_ref_id', $salesRefId));
                    });
            }))
            ->get();

        $rows = [];
        $touch = function (string $kind, ?int $refId, string $refName, string $area = '') use (&$rows) {
            $key = $kind.'|'.($refId ?? 0);
            $rows[$key] ??= [
                'kind' => $kind,
                'sales_ref_id' => $refId,
                'sales_ref' => $refName,
                'areas' => [],
                'target' => 0.0,
                'target_id' => null,
                'total_sale' => 0.0,
                'srn_collected' => 0.0,
                'pending_srn' => 0.0,
                'credit_note' => 0.0,
                'actual_sales' => 0.0,
                'pdc_collection' => 0.0,
                'direct_deposit' => 0.0,
                'actual_collection' => 0.0,
                'issued_on' => null,
            ];
            if ($area !== '' && ! in_array($area, $rows[$key]['areas'], true)) {
                $rows[$key]['areas'][] = $area;
            }

            return $key;
        };

        foreach ($targets as $target) {
            $key = $touch(
                $target->kind,
                $target->sales_ref_id,
                $target->salesRef?->name ?? 'Sales ref',
                (string) $target->area,
            );
            $rows[$key]['target'] += (float) $target->amount;
            $rows[$key]['target_id'] ??= $target->id;
            $issued = $target->starts_on?->toDateString();
            if ($issued && (! $rows[$key]['issued_on'] || $issued < $rows[$key]['issued_on'])) {
                $rows[$key]['issued_on'] = $issued;
            }
        }

        foreach ($bills as $bill) {
            $refId = $bill->sales_ref_id ?: $bill->customer?->sales_ref_id;
            $refName = $bill->salesRef?->name ?: ($bill->customer?->salesRef?->name ?? 'Unassigned');
            $area = (string) ($bill->customer?->area ?? '');
            $saleKey = $touch(WholesaleTarget::KIND_SALE, $refId, $refName, $area);
            $rows[$saleKey]['total_sale'] += (float) $bill->subtotal + (float) $bill->vat_amount + (float) $bill->sscl_amount - (float) $bill->total_deductions;

            $pdcKey = $touch(WholesaleTarget::KIND_PDC, $refId, $refName, $area);
            foreach ($bill->payments as $payment) {
                if ($payment->method === 'cheque') {
                    if ($payment->cheque_status === BillPayment::CHEQUE_CLEARED) {
                        $rows[$pdcKey]['pdc_collection'] += (float) $payment->amount;
                    }
                } else {
                    $rows[$pdcKey]['direct_deposit'] += (float) $payment->amount;
                }
            }
        }

        $refs = User::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->where('role', 'sales_ref')
            ->where('status', 'active')
            ->when($salesRefId, fn ($query) => $query->whereKey($salesRefId))
            ->orderBy('name')
            ->get(['id', 'name']);

        foreach ($refs as $ref) {
            $areas = Customer::query()
                ->where('sales_ref_id', $ref->id)
                ->whereNotNull('area')
                ->where('area', '!=', '')
                ->distinct()
                ->orderBy('area')
                ->pluck('area');
            $touch(WholesaleTarget::KIND_SALE, $ref->id, $ref->name);
            $touch(WholesaleTarget::KIND_PDC, $ref->id, $ref->name);
            foreach ($areas as $area) {
                $touch(WholesaleTarget::KIND_SALE, $ref->id, $ref->name, (string) $area);
                $touch(WholesaleTarget::KIND_PDC, $ref->id, $ref->name, (string) $area);
            }
        }

        foreach ($returns as $invoice) {
            $bill = $invoice->bill;
            $refId = $bill?->sales_ref_id ?: $bill?->customer?->sales_ref_id;
            $refName = $bill?->salesRef?->name ?: 'Unassigned';
            $area = (string) ($bill?->customer?->area ?? '');
            $key = $touch(WholesaleTarget::KIND_SALE, $refId, $refName, $area);
            if ($invoice->kind === WholesaleReturnInvoice::KIND_UNSOLD) {
                $rows[$key]['srn_collected'] += (float) $invoice->total;
            } else {
                $rows[$key]['credit_note'] += (float) $invoice->total;
            }
        }

        $sales = [];
        $pdc = [];
        foreach ($rows as $row) {
            $issuedOn = $row['issued_on'] ?: $from;
            $issued = \Illuminate\Support\Carbon::parse($issuedOn)->startOfDay();
            $today = today()->startOfDay();
            $dateCount = $issued->greaterThan($today) ? 0 : (int) $issued->diffInDays($today);

            $area = $row['areas'] === [] ? '—' : implode(', ', $row['areas']);

            if ($row['kind'] === WholesaleTarget::KIND_SALE) {
                $actual = round($row['total_sale'] - $row['credit_note'], 2);
                $target = round($row['target'], 2);
                $sales[] = [
                    'sales_ref_id' => $row['sales_ref_id'],
                    'sales_ref' => $row['sales_ref'],
                    'area' => $area,
                    'target_id' => $row['target_id'],
                    'issued_on' => $issuedOn,
                    'date_count' => $dateCount,
                    'target' => $target,
                    'total_sale' => round($row['total_sale'], 2),
                    'srn_collected' => round($row['srn_collected'], 2),
                    'pending_srn' => round($row['pending_srn'], 2),
                    'credit_note' => round($row['credit_note'], 2),
                    'actual_sales' => $actual,
                    'achievement' => $target > 0 ? round(($actual / $target) * 100, 1) : 0,
                    'sales_short' => round($target - $actual, 2),
                ];
            } else {
                $actual = round($row['pdc_collection'] + $row['direct_deposit'], 2);
                $target = round($row['target'], 2);
                $pdc[] = [
                    'sales_ref_id' => $row['sales_ref_id'],
                    'sales_ref' => $row['sales_ref'],
                    'area' => $area,
                    'target_id' => $row['target_id'],
                    'issued_on' => $issuedOn,
                    'date_count' => $dateCount,
                    'target' => $target,
                    'pdc_collection' => round($row['pdc_collection'], 2),
                    'direct_deposit' => round($row['direct_deposit'], 2),
                    'actual_collection' => $actual,
                    'achievement' => $target > 0 ? round(($actual / $target) * 100, 1) : 0,
                    'collection_short' => round($target - $actual, 2),
                ];
            }
        }

        usort($sales, fn ($a, $b) => $a['sales_ref'] <=> $b['sales_ref']);
        usort($pdc, fn ($a, $b) => $a['sales_ref'] <=> $b['sales_ref']);

        return [
            'from' => $from,
            'to' => $to,
            'sales' => $sales,
            'pdc' => $pdc,
            'targets' => $targets,
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Customer>  $customers
     */
    private function outstandingHtml(Request $request, $customers, string $asAt, ?int $salesRefId = null): string
    {
        $e = fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $money = fn ($value): string => number_format((float) $value, 2);
        $business = $request->user()->tenant?->business_name ?? 'Wholesale';
        $printedBy = $request->user()->name;
        $asAtDate = \Illuminate\Support\Carbon::parse($asAt)->startOfDay();
        $refName = $salesRefId ? User::query()->whereKey($salesRefId)->value('name') : null;
        $scope = $refName ? 'Outstanding · '.$refName : 'Outstanding';

        $html = '<html><head><meta charset="utf-8"><style>
            @page { margin: 28px 24px 36px; }
            body { font-family: "DejaVu Sans", sans-serif; font-size: 9px; color: #111; }
            .head { width: 100%; margin-bottom: 6px; }
            .head td { border: 0; padding: 0; vertical-align: top; }
            .company { text-align: center; font-size: 16px; font-weight: bold; }
            .title { text-align: center; font-size: 11px; font-weight: bold; text-decoration: underline; margin: 2px 0 4px; }
            .meta { margin: 0 0 2px; }
            table.report { width: 100%; border-collapse: collapse; table-layout: fixed; }
            table.report th { text-align: left; font-size: 8px; border-bottom: 1px solid #111; padding: 3px 4px 4px; }
            table.report td { padding: 2px 4px; vertical-align: top; }
            table.report th:nth-child(1), table.report td:nth-child(1) { width: 15%; }
            table.report th:nth-child(2), table.report td:nth-child(2) { width: 22%; white-space: nowrap; }
            table.report th:nth-child(3), table.report td:nth-child(3),
            table.report th:nth-child(4), table.report td:nth-child(4),
            table.report th:nth-child(5), table.report td:nth-child(5),
            table.report th:nth-child(6), table.report td:nth-child(6),
            table.report th:nth-child(7), table.report td:nth-child(7) { width: 9%; }
            table.report th:nth-child(8), table.report td:nth-child(8) { width: 12%; white-space: nowrap; }
            table.report th:nth-child(9), table.report td:nth-child(9) { width: 6%; }
            td.num, th.num { text-align: right; white-space: nowrap; }
            .customer { margin-top: 10px; }
            .customer td { border: 0; }
            .rule { border-top: 1px solid #111; margin: 6px 0 2px; }
            tr.total td { font-weight: bold; border-top: 1px solid #111; }
            .cheques { margin: 4px 0 2px; font-weight: bold; }
            table.cheques { width: 100%; border-collapse: collapse; margin-bottom: 4px; table-layout: fixed; }
            table.cheques th, table.cheques td { padding: 2px 4px; text-align: left; }
            table.cheques th { border-bottom: 1px solid #111; font-size: 8px; }
            table.cheques th:nth-child(5), table.cheques td:nth-child(5) { text-align: right; }
            .page { position: fixed; top: -18px; right: 0; font-size: 9px; }
            .page:after { content: "Page No : " counter(page); }
        </style></head><body>';
        $html .= '<div class="page"></div>';
        $html .= '<table class="head"><tr><td>'.now()->format('Y-m-d H:i:s').'<br>Printed By : '.$e($printedBy).'<br>'.$e($scope).'</td><td class="company">'.$e($business).'</td><td></td></tr></table>';
        $html .= '<p class="title">Customer Credit Statement - '.($refName ? $e($refName) : 'All Collector').' Report As At : '.$e($asAt).'</p>';
        $html .= '<table class="report"><thead><tr><th>Customer</th><th>Inv.No</th><th class="num">Inv.Amt</th><th class="num">Paid</th><th class="num">Credit Note</th><th class="num">SRN</th><th class="num">Due Balance</th><th>Due Date</th><th class="num">Days</th></tr></thead><tbody>';

        $n = 0;
        foreach ($customers as $customer) {
            $bills = Bill::query()
                ->with('payments')
                ->where('customer_id', $customer->id)
                ->issuedOutstanding()
                ->when($salesRefId, fn ($query) => $query->forSalesRef($salesRefId))
                ->orderBy('delivery_date')
                ->orderBy('admission_date')
                ->orderBy('id')
                ->get();
            $cheques = BillPayment::query()
                ->with('bill:id,customer_id,delivery_date,admission_date,sales_ref_id')
                ->whereHas('bill', function ($query) use ($customer, $salesRefId) {
                    $query->where('customer_id', $customer->id)
                        ->whereNotIn('status', ['quotation', 'rejected']);
                    if ($salesRefId) {
                        $query->forSalesRef($salesRefId);
                    }
                })
                ->where('method', 'cheque')
                ->where('cheque_status', '!=', BillPayment::CHEQUE_BOUNCED)
                ->orderBy('cheque_date')
                ->get();
            if ($bills->isEmpty() && $cheques->isEmpty()) {
                continue;
            }
            $n++;
            $code = $customer->code ?: 'C-'.$customer->id;
            $rep = trim(($customer->salesRef?->name ?: '—').' '.($customer->area ?: ''));
            $address = trim((string) $customer->address);
            $html .= '<tr class="customer"><td colspan="7"><strong>'.$n.' . '.$e($code).'</strong><br>'.$e($customer->phone).'<br>'.$e($customer->name).($address !== '' ? '<br>'.$e($address) : '').($customer->phone ? '<br>'.$e($customer->phone) : '').'</td><td colspan="2"><strong>Rep . '.$e($rep).'</strong></td></tr>';

            $totAmt = $totPaid = $totCredit = $totSrn = $totDue = 0.0;
            foreach ($bills as $bill) {
                $credit = (float) WholesaleReturnInvoice::query()->where('bill_id', $bill->id)->where('kind', WholesaleReturnInvoice::KIND_DAMAGED)->sum('total');
                $srn = (float) WholesaleReturnInvoice::query()->where('bill_id', $bill->id)->where('kind', WholesaleReturnInvoice::KIND_UNSOLD)->sum('total');
                $inv = (float) $bill->subtotal + (float) $bill->vat_amount + (float) $bill->sscl_amount - (float) $bill->total_deductions;
                $age = WholesaleOutstandingAge::days($bill, $asAtDate);
                $totAmt += $inv;
                $totPaid += (float) $bill->amount_paid;
                $totCredit += $credit;
                $totSrn += $srn;
                $totDue += (float) $bill->balance_due;
                $html .= '<tr><td>'.$e($bill->admission_date?->toDateString()).'</td><td>'.$e($bill->bill_number).'</td><td class="num">'.$money($inv).'</td><td class="num">'.$money($bill->amount_paid).'</td><td class="num">'.$money($credit).'</td><td class="num">'.$money($srn).'</td><td class="num">'.$money($bill->balance_due).'</td><td>'.$e($bill->owe_in_due_date?->toDateString()).'</td><td class="num">'.$age.'</td></tr>';
            }
            $html .= '<tr class="total"><td>TOTAL</td><td></td><td class="num">'.$money($totAmt).'</td><td class="num">'.$money($totPaid).'</td><td class="num">'.$money($totCredit).'</td><td class="num">'.$money($totSrn).'</td><td class="num">'.$money($totDue).'</td><td></td><td></td></tr>';
            if ($cheques->isNotEmpty()) {
                $html .= '<tr><td colspan="9" class="cheques">Cheques issued for '.$e($code).'. Days are counted from the bill delivery date to each cheque issued date.</td></tr>';
                $html .= '<tr><td colspan="9"><table class="cheques"><thead><tr><th>Cheque No</th><th>Cheque Date</th><th>Bank</th><th>Branch</th><th class="num">Amount</th><th class="num">Days</th></tr></thead><tbody>';
                foreach ($cheques as $cheque) {
                    $chequeDays = $cheque->bill ? WholesaleOutstandingAge::daysToCheque($cheque->bill, $cheque) : null;
                    $html .= '<tr><td>'.$e($cheque->cheque_number ?: '-').'</td><td>'.$e($cheque->cheque_date?->toDateString() ?: '-').'</td><td>-</td><td>-</td><td class="num">'.$money($cheque->amount).'</td><td class="num">'.($chequeDays === null ? '-' : $chequeDays).'</td></tr>';
                }
                $html .= '</tbody></table></td></tr>';
            }
            $html .= '<tr><td colspan="9"><div class="rule"></div></td></tr>';
        }

        $html .= '</tbody></table>';
        if ($n === 0) {
            $html .= '<p>No outstanding customers.</p>';
        }
        $html .= '</body></html>';

        return $html;
    }

    private function guardCreditLimit(Request $request, Customer $customer, Bill $bill): void
    {
        if ($customer->credit_limit === null) {
            return;
        }
        $already = (float) $customer->bills()
            ->where('id', '!=', $bill->id)
            ->where('balance_due', '>', 0)
            ->sum('balance_due');
        $projected = round($already + (float) $bill->balance_due, 2);
        $limit = round((float) $customer->credit_limit, 2);
        $override = $request->user()->role === 'business_owner' && $request->boolean('override_credit_limit');
        if ($projected > $limit + 0.001 && ! $override) {
            throw ValidationException::withMessages([
                'credit_limit' => ["This sale would put {$customer->name} over the credit limit of ".number_format($limit, 2).'.'],
            ]);
        }
    }

    private function requestedSalesRefId(Request $request, ?int $requested = null): ?int
    {
        if ($request->user()->isSalesRef()) {
            return (int) $request->user()->id;
        }

        $id = $requested ?? ($request->filled('sales_ref_id') ? $request->integer('sales_ref_id') : null);
        if (! $id) {
            return null;
        }

        $exists = User::query()
            ->whereKey($id)
            ->where('tenant_id', $request->user()->tenant_id)
            ->where('role', 'sales_ref')
            ->exists();
        abort_unless($exists, 422, 'Choose a sales ref from this company.');

        return $id;
    }

    private function assertWholesale(Request $request): void
    {
        $type = BusinessTypes::normalizeLegacy((string) ($request->user()->tenant?->business_type ?? ''));
        abort_unless($type === BusinessTypes::WHOLESALE, 403, 'This is for wholesale companies.');
    }
}
