<?php

namespace App\Http\Controllers;

use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Customer;
use App\Support\BusinessTypes;
use App\Support\WholesaleOutstandingAge;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;

class CustomerController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $customers = Customer::query()
            ->withCount(['vehicles', 'bills'])
            ->withSum(['bills as outstanding_balance' => fn ($query) => $query->where('balance_due', '>', 0)], 'balance_due')
            ->when($request->filled('search'), fn ($query) => $query->where(fn ($nested) => $nested
                ->where('name', 'like', '%'.$request->string('search').'%')
                ->orWhere('phone', 'like', '%'.$request->string('search').'%')
                ->orWhere('area', 'like', '%'.$request->string('search').'%')))
            ->when($request->filled('phone'), fn ($query) => $query->where('phone', 'like', '%'.$request->string('phone').'%'))
            ->when($request->filled('name'), fn ($query) => $query->where('name', 'like', '%'.$request->string('name').'%'))
            ->latest()
            ->paginate($request->integer('per_page', 20));

        $this->attachListStats($customers->getCollection());

        return $this->moneyJson($customers);
    }

    public function outstanding(Request $request): JsonResponse
    {
        abort_unless($request->user()->canAccessFeature('billing'), 403, 'This feature is not available for this account.');

        $salesRefId = $request->user()->isSalesRef()
            ? (int) $request->user()->id
            : ($request->filled('sales_ref_id') ? $request->integer('sales_ref_id') : null);

        $customers = Customer::query()
            ->withCount(['vehicles', 'bills'])
            ->withSum(['bills as outstanding_balance' => function ($query) use ($salesRefId) {
                $query->issuedOutstanding();
                if ($salesRefId) {
                    $query->forSalesRef($salesRefId);
                }
            }], 'balance_due')
            ->whereHas('bills', function ($query) use ($salesRefId) {
                $query->issuedOutstanding();
                if ($salesRefId) {
                    $query->forSalesRef($salesRefId);
                }
            })
            ->when($request->filled('search'), fn ($query) => $query->where(fn ($nested) => $nested
                ->where('name', 'like', '%'.$request->string('search').'%')
                ->orWhere('phone', 'like', '%'.$request->string('search').'%')
                ->orWhere('area', 'like', '%'.$request->string('search').'%')))
            ->orderByDesc('outstanding_balance')
            ->paginate($request->integer('per_page', 50));

        $this->attachListStats($customers->getCollection(), $salesRefId);

        return $this->moneyJson($customers);
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json($this->decorate(Customer::create($this->validated($request))), 201);
    }

    public function show(Customer $customer): JsonResponse
    {
        $customer->load([
            'vehicles',
            'salesRef:id,name,phone',
            'bills' => fn ($query) => $query->with('vehicle')->latest('admission_date')->orderByDesc('id'),
        ])->loadCount(['vehicles', 'bills']);

        return $this->moneyJson($this->decorate($customer));
    }

    public function statement(Customer $customer): JsonResponse
    {
        $customer->load([
            'bills' => fn ($query) => $query->with('vehicle')->latest('admission_date')->orderByDesc('id'),
        ])->loadCount(['vehicles', 'bills']);

        return $this->moneyJson($this->decorate($customer));
    }

    public function statementPdf(Request $request, Customer $customer): Response
    {
        $this->assertWholesale($request);
        $customer->load([
            'bills' => fn ($query) => $query->with('payments')->orderBy('admission_date')->orderBy('id'),
        ]);

        $options = new Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($this->statementHtml($request, $customer), 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        $filename = 'statement-'.$customer->id.'.pdf';

        return response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    public function lastPrices(Request $request, Customer $customer): JsonResponse
    {
        $this->assertWholesale($request);

        $rows = BillItem::query()
            ->where('type', 'part')
            ->whereNotNull('part_id')
            ->whereHas('bill', fn ($query) => $query->where('customer_id', $customer->id))
            ->orderByDesc('id')
            ->get(['id', 'part_id', 'unit_price'])
            ->unique('part_id')
            ->map(fn (BillItem $item) => [
                'part_id' => $item->part_id,
                'unit_price' => $item->unit_price,
            ])
            ->values();

        return response()->json(['data' => $rows]);
    }

    public function update(Request $request, Customer $customer): JsonResponse
    {
        $customer->update($this->validated($request, true));

        return response()->json($this->decorate($customer->refresh()));
    }

    public function destroy(Customer $customer): JsonResponse
    {
        $customer->delete();

        return response()->json(null, 204);
    }

    private function decorate(Customer $customer): Customer
    {
        $outstanding = array_key_exists('outstanding_balance', $customer->getAttributes())
            ? (float) $customer->outstanding_balance
            : (float) $customer->bills()->where('balance_due', '>', 0)->sum('balance_due');
        $lastBill = $customer->relationLoaded('bills')
            ? $customer->bills->sortByDesc(fn (Bill $bill) => sprintf('%s-%010d', $bill->admission_date, $bill->id))->first()
            : $customer->bills()->orderByDesc('admission_date')->orderByDesc('id')->first();

        $customer->setAttribute('outstanding_balance', round($outstanding, 2));
        $customer->setAttribute('last_bill', $lastBill);
        $customer->setAttribute('sms_opt_in', (bool) $customer->sms_opt_in);
        $this->appendAgeing($customer);

        return $customer;
    }

    /**
     * @param  Collection<int, Customer>  $customers
     */
    private function attachListStats($customers, ?int $salesRefId = null): void
    {
        if ($customers->isEmpty()) {
            return;
        }

        $ids = $customers->pluck('id')->all();
        $lastBills = Bill::query()
            ->whereIn('customer_id', $ids)
            ->orderByDesc('admission_date')
            ->orderByDesc('id')
            ->get(['id', 'customer_id', 'bill_number', 'admission_date', 'status', 'balance_due', 'subtotal'])
            ->unique('customer_id')
            ->keyBy('customer_id');
        $oldestUnpaid = Bill::query()
            ->with('payments')
            ->whereIn('customer_id', $ids)
            ->issuedOutstanding()
            ->when($salesRefId, fn ($query) => $query->forSalesRef($salesRefId))
            ->orderBy('admission_date')
            ->orderBy('id')
            ->get(['id', 'customer_id', 'bill_number', 'admission_date', 'delivery_date', 'balance_due', 'share_token', 'status'])
            ->unique('customer_id')
            ->keyBy('customer_id');

        $customers->transform(function (Customer $customer) use ($lastBills, $oldestUnpaid) {
            $customer->setAttribute('outstanding_balance', round((float) ($customer->outstanding_balance ?? 0), 2));
            $customer->setAttribute('last_bill', $lastBills->get($customer->id));
            $customer->setAttribute('sms_opt_in', (bool) $customer->sms_opt_in);
            $this->appendAgeing($customer, $oldestUnpaid->get($customer->id));

            return $customer;
        });
    }

    private function appendAgeing(Customer $customer, Bill|false|null $oldest = false): void
    {
        if ($oldest === false) {
            $oldest = $customer->relationLoaded('bills')
                ? $customer->bills
                    ->filter(fn (Bill $bill) => (float) $bill->balance_due > 0)
                    ->sortBy(fn (Bill $bill) => sprintf('%s-%010d', $bill->admission_date?->toDateString(), $bill->id))
                    ->first()
                : $customer->bills()
                    ->where('balance_due', '>', 0)
                    ->orderBy('admission_date')
                    ->orderBy('id')
                    ->first();
        }

        if (! $oldest) {
            $customer->setAttribute('outstanding_days', 0);
            $customer->setAttribute('oldest_unpaid_bill', null);

            return;
        }

        $oldest->ensureShareToken();
        $wholesale = BusinessTypes::normalizeLegacy((string) (request()->user()?->tenant?->business_type ?? '')) === BusinessTypes::WHOLESALE;
        $from = ($wholesale ? ($oldest->delivery_date ?? $oldest->admission_date) : $oldest->admission_date)?->startOfDay() ?? now()->startOfDay();
        $customer->setAttribute('outstanding_days', $wholesale
            ? WholesaleOutstandingAge::days($oldest)
            : (int) $from->diffInDays(now()->startOfDay()));
        $customer->setAttribute('oldest_unpaid_bill', [
            'id' => $oldest->id,
            'bill_number' => $oldest->bill_number,
            'admission_date' => $oldest->admission_date?->toDateString(),
            'balance_due' => $oldest->balance_due,
            'share_token' => $oldest->share_token,
        ]);
    }

    private function validated(Request $request, bool $update = false): array
    {
        $data = $request->validate([
            'name' => [$update ? 'sometimes' : 'nullable', 'string', 'max:255'],
            'phone' => [$update ? 'sometimes' : 'required', 'regex:/^[0-9+() -]{7,20}$/'],
            'address' => ['nullable', 'string', 'max:255'],
            'sms_opt_in' => ['sometimes', 'boolean'],
            'is_vip' => ['sometimes', 'boolean'],
            'credit_limit' => ['nullable', 'numeric', 'min:0'],
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'area' => ['nullable', 'string', 'max:120'],
            'code' => ['nullable', 'string', 'max:40'],
            'sales_ref_id' => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('users', 'id')->where('tenant_id', $request->user()->tenant_id)->where('role', 'sales_ref')],
            'kyc' => ['nullable', 'array'],
            'kyc.company_name' => ['nullable', 'string', 'max:255'],
            'kyc.business_registration_no' => ['nullable', 'string', 'max:80'],
            'kyc.business_type' => ['nullable', 'string', 'max:40'],
            'kyc.establishment_since' => ['nullable', 'string', 'max:40'],
            'kyc.office_address' => ['nullable', 'string', 'max:255'],
            'kyc.telephone' => ['nullable', 'string', 'max:40'],
            'kyc.mobile' => ['nullable', 'string', 'max:40'],
            'kyc.email' => ['nullable', 'string', 'max:255'],
            'kyc.fax' => ['nullable', 'string', 'max:40'],
            'kyc.owners' => ['nullable', 'array', 'max:3'],
            'kyc.owners.*.name' => ['nullable', 'string', 'max:255'],
            'kyc.owners.*.nic' => ['nullable', 'string', 'max:40'],
            'kyc.manager_name' => ['nullable', 'string', 'max:255'],
            'kyc.manager_designation' => ['nullable', 'string', 'max:120'],
            'kyc.bank_name' => ['nullable', 'string', 'max:120'],
            'kyc.bank_branch' => ['nullable', 'string', 'max:120'],
            'kyc.account_no' => ['nullable', 'string', 'max:40'],
            'kyc.documents' => ['nullable', 'array'],
            'kyc.documents.brc' => ['sometimes', 'boolean'],
            'kyc.documents.vat' => ['sometimes', 'boolean'],
            'kyc.documents.nic' => ['sometimes', 'boolean'],
            'kyc.documents.forms' => ['sometimes', 'boolean'],
            'kyc.total_potential' => ['nullable', 'numeric', 'min:0'],
            'kyc.average_sale_value' => ['nullable', 'numeric', 'min:0'],
        ]);

        if (array_key_exists('name', $data) && trim((string) $data['name']) === '') {
            $data['name'] = 'Walk-in';
        }
        if (! $update && empty($data['name'])) {
            $data['name'] = 'Walk-in';
        }
        if (! $update && ! array_key_exists('sms_opt_in', $data)) {
            $data['sms_opt_in'] = true;
        }
        $type = BusinessTypes::normalizeLegacy((string) ($request->user()->tenant?->business_type ?? ''));
        if (! $update && $type === BusinessTypes::WHOLESALE && ! array_key_exists('payment_terms_days', $data)) {
            $data['payment_terms_days'] = 30;
        }
        if (array_key_exists('credit_limit', $data) && $data['credit_limit'] === '') {
            $data['credit_limit'] = null;
        }

        return $data;
    }

    private function assertWholesale(Request $request): void
    {
        $type = BusinessTypes::normalizeLegacy((string) ($request->user()->tenant?->business_type ?? ''));
        abort_unless($type === BusinessTypes::WHOLESALE, 403, 'This is for wholesale companies.');
    }

    private function statementHtml(Request $request, Customer $customer): string
    {
        $e = fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $money = fn ($value): string => number_format((float) $value, 2);
        $business = $request->user()->tenant?->business_name ?? 'Wholesale';
        $buckets = ['current' => 0.0, '1_30' => 0.0, '31_60' => 0.0, '61_plus' => 0.0];
        $outstanding = 0.0;

        $html = '<html><head><meta charset="utf-8"><style>
            body { font-family: "DejaVu Sans", sans-serif; font-size: 11px; color: #20221f; }
            h1 { font-size: 16px; margin: 0; }
            h2 { font-size: 13px; margin: 16px 0 6px; }
            p.sub { margin: 4px 0 12px; color: #4f544e; }
            table { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
            th, td { border: 1px solid #d7d3c8; padding: 5px 6px; }
            th { background: #167c73; color: #fff; text-align: left; font-size: 9px; text-transform: uppercase; }
            td.num, th.num { text-align: right; white-space: nowrap; }
            tr.total td { font-weight: bold; background: #f3f0e8; }
        </style></head><body>';
        $html .= '<h1>'.$e($business).'</h1>';
        $html .= '<p class="sub">Statement for '.$e($customer->name);
        if ($customer->phone) {
            $html .= ' · '.$e($customer->phone);
        }
        if ($customer->area) {
            $html .= ' · '.$e($customer->area);
        }
        $html .= '<br>'.now()->toDateString().'</p>';

        $html .= '<h2>Bills</h2><table><thead><tr><th>Bill</th><th>Date</th><th>Due</th><th>Status</th><th class="num">Total</th><th class="num">Paid</th><th class="num">Balance</th></tr></thead><tbody>';
        if ($customer->bills->isEmpty()) {
            $html .= '<tr><td colspan="7">No bills yet.</td></tr>';
        }
        foreach ($customer->bills as $bill) {
            $balance = (float) $bill->balance_due;
            $outstanding += $balance;
            if ($balance > 0) {
                $buckets[$this->ageBucket($bill)] += $balance;
            }
            $html .= '<tr><td>'.$e($bill->bill_number).'</td><td>'.$e($bill->admission_date?->toDateString()).'</td><td>'.$e($bill->owe_in_due_date?->toDateString() ?: '—').'</td><td>'.$e($bill->status).'</td><td class="num">'.$money($bill->subtotal).'</td><td class="num">'.$money($bill->amount_paid).'</td><td class="num">'.$money($balance).'</td></tr>';
        }
        $html .= '<tr class="total"><td colspan="6">Outstanding</td><td class="num">'.$money($outstanding).'</td></tr></tbody></table>';

        $html .= '<h2>How old the debt is</h2><table><thead><tr><th>Current</th><th class="num">1–30 days</th><th class="num">31–60 days</th><th class="num">Over 60 days</th></tr></thead><tbody><tr>';
        $html .= '<td class="num">'.$money($buckets['current']).'</td><td class="num">'.$money($buckets['1_30']).'</td><td class="num">'.$money($buckets['31_60']).'</td><td class="num">'.$money($buckets['61_plus']).'</td>';
        $html .= '</tr></tbody></table>';

        $html .= '<h2>Payments</h2><table><thead><tr><th>Date</th><th>Bill</th><th>Method</th><th class="num">Amount</th></tr></thead><tbody>';
        $payments = $customer->bills->flatMap(fn (Bill $bill) => $bill->payments->map(fn ($payment) => [$bill, $payment]));
        if ($payments->isEmpty()) {
            $html .= '<tr><td colspan="4">No payments yet.</td></tr>';
        }
        foreach ($payments as [$bill, $payment]) {
            $html .= '<tr><td>'.$e($payment->paid_at?->toDateString()).'</td><td>'.$e($bill->bill_number).'</td><td>'.$e($payment->method).'</td><td class="num">'.$money($payment->amount).'</td></tr>';
        }
        $html .= '</tbody></table></body></html>';

        return $html;
    }

    private function ageBucket(Bill $bill): string
    {
        $due = $bill->owe_in_due_date ?? $bill->admission_date;
        if (! $due) {
            return 'current';
        }
        $days = (int) $due->copy()->startOfDay()->diffInDays(now()->startOfDay(), false);
        if ($days <= 0) {
            return 'current';
        }
        if ($days <= 30) {
            return '1_30';
        }
        if ($days <= 60) {
            return '31_60';
        }

        return '61_plus';
    }
}
