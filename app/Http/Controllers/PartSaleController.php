<?php

namespace App\Http\Controllers;

use App\Models\Bill;
use App\Models\BillItem;
use App\Models\BillPayment;
use App\Models\Customer;
use App\Models\Part;
use App\Models\PartSale;
use App\Services\BillCalculator;
use App\Services\PartSerials;
use App\Support\BranchQuery;
use App\Support\BusinessTypes;
use App\Support\StockUnit;
use App\Support\WarrantyPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PartSaleController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $sales = PartSale::query()
            ->with(['customer', 'bill.items', 'bill.payments'])
            ->tap(fn ($query) => BranchQuery::constrain($query))
            ->latest()
            ->paginate($request->integer('per_page', 20));

        return $this->moneyJson($sales);
    }

    public function store(Request $request, BillCalculator $calculator): JsonResponse
    {
        $data = $request->validate([
            'customer_id' => ['nullable', 'integer', Rule::exists('customers', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'customer_phone' => ['nullable', 'regex:/^[0-9+() -]{7,20}$/'],
            'notes' => ['nullable', 'string'],
            'payment_method' => ['nullable', 'string', 'max:50'],
            'payment_amount' => ['nullable', 'numeric', 'min:0'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'on_credit' => ['sometimes', 'boolean'],
            'override_credit_limit' => ['sometimes', 'boolean'],
            'quotation_date' => ['nullable', 'date'],
            'delivery_date' => ['nullable', 'date'],
            'sales_ref_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'items' => ['required', 'array', 'min:1'],
            'items.*.part_id' => ['required', Rule::exists('parts', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.serials' => ['nullable', 'array'],
            'items.*.serials.*' => ['string', 'max:40'],
            'items.*.warranty_months' => ['nullable', 'integer', 'min:0', 'max:120'],
            'items.*.warranty_starts_on' => ['nullable', 'date'],
            'items.*.warranty_until' => ['nullable', 'date'],
        ]);

        $sale = DB::transaction(function () use ($data, $request, $calculator) {
            $type = BusinessTypes::normalizeLegacy((string) ($request->user()->tenant?->business_type ?? BusinessTypes::GARAGE));
            $wholesale = $type === BusinessTypes::WHOLESALE;
            $salesRefBill = $request->user()->isSalesRef();
            $onCredit = ! empty($data['on_credit']);
            if ($salesRefBill) {
                if (! $wholesale) {
                    throw ValidationException::withMessages([
                        'sales_ref' => ['Sales refs can bill only for wholesale companies.'],
                    ]);
                }
                if ($onCredit || (float) ($data['payment_amount'] ?? 0) > 0) {
                    throw ValidationException::withMessages([
                        'on_credit' => ['A sales ref bill stays a quotation until the company approves it. It cannot be paid or put on credit yet.'],
                    ]);
                }
                if (empty($data['customer_id'])) {
                    throw ValidationException::withMessages([
                        'customer_id' => ['Choose a customer before saving a quotation.'],
                    ]);
                }
            }
            if (! empty($data['customer_id'])) {
                $customer = Customer::query()->findOrFail($data['customer_id']);
                if (! empty($data['customer_name'])) {
                    $customer->update(['name' => $data['customer_name']]);
                }
            } elseif (! empty($data['customer_phone'])) {
                $customer = Customer::firstOrCreate(
                    ['phone' => $data['customer_phone']],
                    ['name' => $data['customer_name'] ?? 'Walk-in customer'],
                );
                if (! empty($data['customer_name'])) {
                    $customer->update(['name' => $data['customer_name']]);
                }
            } else {
                $customer = Customer::firstOrCreate(
                    ['phone' => '0000000000'],
                    ['name' => 'Walk-in customer'],
                );
            }

            if ($onCredit) {
                if ($type !== BusinessTypes::WHOLESALE) {
                    throw ValidationException::withMessages([
                        'on_credit' => ['Credit sales are for wholesale companies.'],
                    ]);
                }
                if (! $customer->phone || $customer->phone === '0000000000') {
                    throw ValidationException::withMessages([
                        'customer_id' => ['Choose a customer before selling on credit.'],
                    ]);
                }
            }

            $quotationDate = $data['quotation_date'] ?? today()->toDateString();
            $deliveryDate = $data['delivery_date'] ?? $quotationDate;
            $salesRefId = $salesRefBill
                ? $request->user()->id
                : ($data['sales_ref_id'] ?? $customer->sales_ref_id);

            $sale = PartSale::create([
                'customer_id' => $customer->id,
                'status' => $salesRefBill ? 'quotation' : 'completed',
                'notes' => $data['notes'] ?? null,
                'created_by' => $request->user()->id,
            ]);

            $bill = Bill::create([
                'bill_number' => $request->user()->tenant?->claimNextBillNumber()
                    ?? (BusinessTypes::billPrefix($type).'-'.now()->format('Ymd').'-'.strtoupper(str()->random(6))),
                'customer_id' => $customer->id,
                'admission_date' => $wholesale ? $deliveryDate : today(),
                'quotation_date' => $wholesale ? $quotationDate : null,
                'delivery_date' => $wholesale ? $deliveryDate : null,
                'sales_ref_id' => $wholesale ? $salesRefId : null,
                'status' => $salesRefBill ? 'quotation' : 'open',
                'notes' => $data['notes'] ?? null,
                'job_kind' => Bill::JOB_KIND_PARTS_SALE,
                'source_type' => PartSale::class,
                'source_id' => $sale->id,
                'created_by' => $request->user()->id,
            ]);

            $partIds = collect($data['items'])->pluck('part_id')->filter()->map(fn ($id) => (int) $id)->unique()->values();
            $parts = $partIds->isEmpty()
                ? collect()
                : Part::query()->whereIn('id', $partIds->all())->lockForUpdate()->get()->keyBy('id');
            $requiredSerials = PartSerials::requiredMap($parts);

            foreach ($data['items'] as $line) {
                $part = $parts->get((int) $line['part_id']) ?? Part::query()->whereKey($line['part_id'])->lockForUpdate()->firstOrFail();
                $qty = (float) $line['quantity'];
                $serials = $line['serials'] ?? [];
                if (($requiredSerials[$part->id] ?? false) || $serials !== []) {
                    if ($serials === []) {
                        throw ValidationException::withMessages([
                            'serials' => ['This item is sold by IMEI / serial. Scan or enter each unit.'],
                        ]);
                    }
                    $qty = count($serials);
                }
                if ($quantityError = StockUnit::quantityError($part->stock_unit, $qty, $type)) {
                    throw ValidationException::withMessages(['quantity' => [$quantityError]]);
                }
                $agreedPrice = $type === BusinessTypes::WHOLESALE && array_key_exists('unit_price', $line) && $line['unit_price'] !== null && $line['unit_price'] !== '';
                $layers = $serials !== []
                    ? [['quantity' => $qty, 'unit_price' => (float) $part->price]]
                    : ($agreedPrice
                        ? [['quantity' => $qty, 'unit_price' => round((float) $line['unit_price'], 2)]]
                        : $part->salePriceLayers($qty));
                $warranty = $request->user()->canAccessFeature('warranties')
                    ? WarrantyPeriod::resolve(
                        $line['warranty_starts_on'] ?? null,
                        $line['warranty_months'] ?? null,
                        $line['warranty_until'] ?? null,
                        $bill->admission_date,
                    )
                    : ['warranty_months' => null, 'warranty_starts_on' => null, 'warranty_until' => null];
                $item = null;
                foreach ($layers as $layer) {
                    $layerQty = (float) $layer['quantity'];
                    $unitPrice = round((float) $layer['unit_price'], 2);
                    $created = BillItem::create([
                        'bill_id' => $bill->id,
                        'type' => 'part',
                        'part_id' => $part->id,
                        'description' => $part->name.($serials !== [] ? ' · '.implode(', ', $serials) : ''),
                        'quantity' => $layerQty,
                        'unit_price' => $unitPrice,
                        'line_total' => round($unitPrice * $layerQty, 2),
                        'purchase_unit_cost' => $part->cost_price,
                        ...$warranty,
                    ]);
                    $item ??= $created;
                }
                if (! $salesRefBill) {
                    $part->takeStock($qty, null, $wholesale);
                }
                if ($serials !== [] && $item && ! $salesRefBill) {
                    PartSerials::sell($part, $serials, $item);
                }
            }

            $discount = (float) ($data['discount'] ?? 0);
            if ($discount > 0) {
                BillItem::create([
                    'bill_id' => $bill->id,
                    'type' => 'discount',
                    'description' => 'Discount',
                    'quantity' => 1,
                    'unit_price' => $discount,
                    'line_total' => $discount,
                ]);
            }

            $calculator->recalculate($bill);

            if ($salesRefBill) {
                $bill->update(['status' => 'quotation']);
                $sale->update(['bill_id' => $bill->id]);

                return $sale->load(['customer', 'bill.items.part', 'bill.payments', 'bill.salesRef:id,name,phone']);
            }

            $payAmount = $onCredit
                ? (isset($data['payment_amount']) ? (float) $data['payment_amount'] : 0.0)
                : (isset($data['payment_amount'])
                    ? (float) $data['payment_amount']
                    : (float) $bill->fresh()->balance_due);

            if ($payAmount > 0) {
                BillPayment::create([
                    'bill_id' => $bill->id,
                    'amount' => $payAmount,
                    'method' => $data['payment_method'] ?? 'cash',
                    'paid_at' => now(),
                    'received_by' => $request->user()->id,
                ]);
                $calculator->recalculate($bill->fresh());
            }

            if ($onCredit) {
                $bill = $bill->fresh();
                $this->guardCreditLimit($request, $customer, $bill);
                if ((float) $bill->balance_due > 0) {
                    $terms = max(0, (int) ($customer->payment_terms_days ?? 30));
                    $from = $wholesale ? ($bill->delivery_date ?? $bill->admission_date ?? today()) : today();
                    $bill->update([
                        'status' => 'open',
                        'owe_in_due_date' => $from->copy()->addDays($terms)->toDateString(),
                    ]);
                }
            }

            $sale->update(['bill_id' => $bill->id]);

            return $sale->load(['customer', 'bill.items.part', 'bill.payments', 'bill.salesRef:id,name,phone']);
        });

        return $this->moneyJson($sale, 201);
    }

    public function show(PartSale $sale): JsonResponse
    {
        return $this->moneyJson($sale->load(['customer', 'bill.items.part', 'bill.payments', 'creator', 'bill.salesRef:id,name,phone']));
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
                'credit_limit' => ["This sale would put {$customer->name} over the credit limit of ".number_format($limit, 2).'. An owner can override it.'],
            ]);
        }
    }
}
