<?php

namespace App\Http\Controllers;

use App\Models\ApplianceType;
use App\Models\Bill;
use App\Models\BillItem;
use App\Models\BillPayment;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\EmployeePayment;
use App\Models\Part;
use App\Models\Vehicle;
use App\Services\BillCalculator;
use App\Services\Commission\CommissionSchemes;
use App\Support\BranchQuery;
use App\Support\BusinessTypes;
use App\Support\JobCardAlerts;
use App\Support\StockUnit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BillController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(['open', 'partially_paid', 'paid', 'closed', 'owe_in', 'cheque', 'quotation', 'rejected'])],
            'closed_kind' => ['nullable', Rule::in(['free', 'refunded'])],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'job_kind' => ['nullable', Rule::in([Bill::JOB_KIND_SERVICE, Bill::JOB_KIND_REPAIR, Bill::JOB_KIND_BOTH, Bill::JOB_KIND_PAINT, Bill::JOB_KIND_PARTS_SALE, Bill::JOB_KIND_INSTALLATION])],
            'subject' => ['nullable', Rule::in(['vehicle', 'appliance'])],
            'assigned_to_me' => ['nullable', 'boolean'],
            'open_only' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $bills = Bill::query()
            ->with(['customer', 'vehicle', 'items', 'payments', 'employees:id,name,position,commission_percent', 'branch:id,name,code,address,phone'])
            ->when(! empty($data['status']), function ($query) use ($data) {
                if ($data['status'] === 'cheque') {
                    $query->whereHas('payments', fn ($payments) => $payments->pendingCheques());

                    return;
                }

                $query->where('status', $data['status'])
                    ->whereDoesntHave('payments', fn ($payments) => $payments->pendingCheques());
            })
            ->when(($data['status'] ?? null) === 'closed' && ($data['closed_kind'] ?? null) === 'free', fn ($query) => $query->where('is_free', true))
            ->when(($data['status'] ?? null) === 'closed' && ($data['closed_kind'] ?? null) === 'refunded', fn ($query) => $query->where('amount_refunded', '>', 0))
            ->when(! empty($data['job_kind']), fn ($query) => $query->where('job_kind', $data['job_kind']))
            ->when(($data['subject'] ?? null) === 'appliance', fn ($query) => $query->whereHas('vehicle', fn ($vehicle) => $vehicle->where('asset_kind', 'appliance')))
            ->when(($data['subject'] ?? null) === 'vehicle', fn ($query) => $query->where(function ($nested) {
                $nested->whereDoesntHave('vehicle', fn ($vehicle) => $vehicle->where('asset_kind', 'appliance'));
            }))
            ->when($request->boolean('assigned_to_me'), function ($query) use ($request) {
                $employeeId = $request->user()->employee_id;
                abort_unless($employeeId, 422, 'This login is not linked to a team member.');
                $query->whereHas('employees', fn ($employees) => $employees->where('employees.id', $employeeId));
            })
            ->when($request->boolean('open_only'), fn ($query) => $query->whereIn('status', ['open', 'partially_paid', 'owe_in', 'quotation', 'rejected']))
            ->when(! empty($data['search']), function ($query) use ($data) {
                $search = '%'.$data['search'].'%';
                $query->where(fn ($nested) => $nested->where('bill_number', 'like', $search)
                    ->orWhere('notes', 'like', $search)
                    ->orWhereHas('vehicle', fn ($vehicle) => $vehicle->where('number_plate', 'like', $search))
                    ->orWhereHas('customer', fn ($customer) => $customer->where('name', 'like', $search)->orWhere('phone', 'like', $search)));
            })
            ->when(! empty($data['date_from']), fn ($query) => $query->whereDate('admission_date', '>=', $data['date_from']))
            ->when(! empty($data['date_to']), fn ($query) => $query->whereDate('admission_date', '<=', $data['date_to']))
            ->queued()
            ->tap(fn ($query) => BranchQuery::constrain($query))
            ->paginate($data['per_page'] ?? 15);

        $bills->getCollection()->each->hideRejectionCommentUnlessVisible($request->user());

        return $this->moneyJson($bills);
    }

    public function store(Request $request): JsonResponse
    {
        $type = BusinessTypes::normalizeLegacy((string) ($request->user()->tenant?->business_type ?? BusinessTypes::GARAGE));

        if (! BusinessTypes::usesVehicleJobs($type) && ! BusinessTypes::usesSiteJobs($type)) {
            return $this->storeGeneric($request, $type);
        }

        $data = $request->validate([
            'customer_name' => ['nullable', 'string', 'max:255'],
            'customer_phone' => ['nullable', 'regex:/^[0-9+() -]{7,20}$/'],
            'customer_address' => ['nullable', 'string', 'max:255'],
            ...$this->driverRules(),
            'number_plate' => ['required', 'string', 'max:30'],
            'chassis_number' => ['nullable', 'string', 'max:100'],
            'make' => ['nullable', 'string', 'max:100'],
            'model' => ['nullable', 'string', 'max:100'],
            'year' => ['nullable', 'integer', 'between:1900,'.(now()->year + 1)],
            'odometer' => ['nullable', 'integer', 'min:0'],
            'mileage' => ['nullable', 'integer', 'min:0'],
            'next_service_mileage' => ['nullable', 'integer', 'min:0'],
            'next_service_due_on' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
            'internal_notes' => ['nullable', 'string'],
            'additional_note_color' => ['nullable', Rule::in(['blue', 'red'])],
            'admission_date' => ['nullable', 'date'],
            'job_kind' => ['nullable', Rule::in([Bill::JOB_KIND_REPAIR, Bill::JOB_KIND_SERVICE, Bill::JOB_KIND_BOTH, Bill::JOB_KIND_PAINT, Bill::JOB_KIND_INSTALLATION])],
            'paint_mode' => ['nullable', Rule::in([Bill::PAINT_MODE_PANEL, Bill::PAINT_MODE_PACKAGE])],
            'tyre_size' => ['nullable', 'string', 'max:40'],
            'axle' => ['nullable', 'string', 'max:40'],
            'imei' => ['nullable', 'string', 'max:40'],
            'fault_description' => ['nullable', 'string', 'max:255'],
            'asset_kind' => ['nullable', Rule::in(['vehicle', 'device', 'appliance', 'site'])],
            'appliance_type' => ['nullable', 'string', 'max:40'],
            'site_type' => ['nullable', Rule::in(['home', 'commercial'])],
            'service_place' => ['nullable', Rule::in(['workshop', 'on_site'])],
            ...$this->employeeIdsRules($request),
        ]);
        if ($type === BusinessTypes::CCTV) {
            $data['asset_kind'] = 'site';
            $data['service_place'] = 'on_site';
        }
        $this->guardSiteAdmit($request, $type, $data['asset_kind'] ?? 'vehicle', $data['site_type'] ?? null, $data);
        $this->guardApplianceAdmit($request, $type, $data['asset_kind'] ?? 'vehicle', $data['appliance_type'] ?? null);
        if (($data['asset_kind'] ?? 'vehicle') === 'appliance' && empty($data['service_place'])) {
            $data['service_place'] = 'workshop';
        }

        $bill = DB::transaction(function () use ($data, $request) {
            $customer = Customer::resolveFromIntake(
                $data['customer_name'] ?? null,
                $data['customer_phone'] ?? null,
                $data['customer_address'] ?? null,
            );

            $chassisRaw = isset($data['chassis_number']) ? strtoupper(trim((string) $data['chassis_number'])) : '';
            $chassis = $chassisRaw !== '' ? $chassisRaw : null;
            $plate = strtoupper($data['number_plate']);
            $assetKind = $data['asset_kind'] ?? 'vehicle';
            $vehicleAttrs = [
                'customer_id' => $customer->id,
                'number_plate' => $plate,
                'make' => $data['make'] ?? null,
                'model' => $data['model'] ?? null,
                'year' => $data['year'] ?? null,
                'asset_kind' => $assetKind,
                'appliance_type' => $assetKind === 'appliance' ? ($data['appliance_type'] ?? null) : null,
                'site_type' => $assetKind === 'site' ? ($data['site_type'] ?? null) : null,
                'imei' => $data['imei'] ?? null,
                'tyre_size' => $data['tyre_size'] ?? null,
                'axle' => $data['axle'] ?? null,
                'fault_description' => $data['fault_description'] ?? null,
            ];

            if ($chassis) {
                $vehicle = Vehicle::updateOrCreate(
                    ['chassis_number' => $chassis],
                    $vehicleAttrs,
                );
            } else {
                $vehicle = Vehicle::query()
                    ->where('number_plate', $plate)
                    ->where('customer_id', $customer->id)
                    ->where('asset_kind', $assetKind)
                    ->first();

                if ($vehicle) {
                    $vehicle->update($vehicleAttrs);
                } else {
                    $vehicle = Vehicle::create([...$vehicleAttrs, 'chassis_number' => null]);
                }
            }

            $jobKind = $data['job_kind'] ?? null;
            if ($jobKind && ! BusinessTypes::jobKindAllowed($request->user(), $jobKind)) {
                abort(403, 'This job kind is not enabled for this account.');
            }

            return $this->openBill($request, $customer->id, $data, $this->jobType($request), $vehicle->id);
        });

        JobCardAlerts::notifyDesk($bill, $request->user());

        return response()->json($bill, 201);
    }

    public function storeFromVehicle(Request $request): JsonResponse
    {
        $data = $request->validate([
            'vehicle_id' => ['required', Rule::exists('vehicles', 'id')->where('tenant_id', $request->user()->tenant_id)],
            ...$this->driverRules(),
            'odometer' => ['nullable', 'integer', 'min:0'],
            'mileage' => ['nullable', 'integer', 'min:0'],
            'next_service_mileage' => ['nullable', 'integer', 'min:0'],
            'next_service_due_on' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
            'internal_notes' => ['nullable', 'string'],
            'additional_note_color' => ['nullable', Rule::in(['blue', 'red'])],
            'admission_date' => ['nullable', 'date'],
            'job_kind' => ['nullable', Rule::in([Bill::JOB_KIND_REPAIR, Bill::JOB_KIND_SERVICE, Bill::JOB_KIND_BOTH, Bill::JOB_KIND_PAINT, Bill::JOB_KIND_INSTALLATION])],
            'paint_mode' => ['nullable', Rule::in([Bill::PAINT_MODE_PANEL, Bill::PAINT_MODE_PACKAGE])],
            'service_place' => ['nullable', Rule::in(['workshop', 'on_site'])],
            ...$this->employeeIdsRules($request),
        ]);

        $vehicle = Vehicle::with('customer')->findOrFail($data['vehicle_id']);
        if ($vehicle->asset_kind === 'appliance') {
            $this->guardApplianceAdmit($request, $this->jobType($request), 'appliance', $vehicle->appliance_type);
            if (empty($data['service_place'])) {
                $data['service_place'] = 'workshop';
            }
        }
        if ($vehicle->asset_kind === 'site') {
            $this->guardSiteAdmit($request, $this->jobType($request), 'site', $vehicle->site_type);
            $data['service_place'] = 'on_site';
        }
        if (! empty($data['job_kind']) && ! BusinessTypes::jobKindAllowed($request->user(), $data['job_kind'])) {
            abort(403, 'This job kind is not enabled for this account.');
        }
        $bill = $this->openBill($request, $vehicle->customer_id, $data, $this->jobType($request), $vehicle->id);
        JobCardAlerts::notifyDesk($bill, $request->user());

        return response()->json($bill, 201);
    }

    /**
     * Walk-in / counter bill: same billing workspace as a job card, without registering a vehicle.
     */
    public function storeInstant(Request $request, BillCalculator $calculator): JsonResponse
    {
        $type = BusinessTypes::normalizeLegacy((string) ($request->user()->tenant?->business_type ?? BusinessTypes::GARAGE));
        $isGarage = $type === BusinessTypes::GARAGE;

        $data = $request->validate([
            'customer_name' => ['nullable', 'string', 'max:255'],
            'customer_phone' => ['nullable', 'regex:/^[0-9+() -]{7,20}$/'],
            'customer_address' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
            'internal_notes' => ['nullable', 'string'],
            'additional_note_color' => ['nullable', Rule::in(['blue', 'red'])],
            'admission_date' => ['nullable', 'date', 'before_or_equal:today'],
            'payment_method' => ['nullable', 'string', 'max:50'],
            'payment_amount' => ['nullable', 'numeric', 'min:0'],
            'items' => ['nullable', 'array'],
            'items.*.part_id' => ['nullable', Rule::exists('parts', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.type' => ['nullable', Rule::in(['part', 'labor'])],
            'items.*.description' => ['nullable', 'string', 'max:255'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            ...($isGarage ? [] : $this->employeeIdsRules($request)),
        ]);

        foreach ($data['items'] ?? [] as $index => $line) {
            $lineType = $line['type'] ?? (! empty($line['part_id']) ? 'part' : 'labor');
            if ($lineType === 'part' && empty($line['part_id'])) {
                throw ValidationException::withMessages([
                    "items.$index.part_id" => ['Pick a stocked inventory item.'],
                ]);
            }
            if ($lineType === 'labor' && (blank($line['description'] ?? null) || ! isset($line['unit_price']))) {
                throw ValidationException::withMessages([
                    "items.$index.description" => ['Enter a description and amount for the custom item.'],
                ]);
            }
        }

        $bill = DB::transaction(function () use ($data, $request, $calculator, $isGarage) {
            $customer = Customer::resolveFromIntake(
                $data['customer_name'] ?? null,
                $data['customer_phone'] ?? null,
                $data['customer_address'] ?? null,
            );

            $admissionDate = $data['admission_date'] ?? today()->toDateString();
            $bill = Bill::create([
                'bill_number' => $request->user()->tenant?->claimNextBillNumber()
                    ?? ('INST-'.now()->format('Ymd').'-'.strtoupper(str()->random(6))),
                'vehicle_id' => null,
                'customer_id' => $customer->id,
                'admission_date' => $admissionDate,
                'notes' => $data['notes'] ?? null,
                'internal_notes' => $data['internal_notes'] ?? null,
                'additional_note_color' => $data['additional_note_color'] ?? null,
                'job_kind' => Bill::JOB_KIND_PARTS_SALE,
                'created_by' => $request->user()->id,
            ]);

            if (! $isGarage) {
                $this->syncBillEmployees($bill, $data['employee_ids'] ?? []);
            }

            $partIds = collect($data['items'] ?? [])
                ->filter(fn ($line) => ($line['type'] ?? (! empty($line['part_id']) ? 'part' : 'labor')) === 'part')
                ->pluck('part_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();
            $parts = $partIds->isEmpty()
                ? collect()
                : Part::query()->whereIn('id', $partIds->all())->lockForUpdate()->get()->keyBy('id');

            foreach ($data['items'] ?? [] as $line) {
                $lineType = $line['type'] ?? (! empty($line['part_id']) ? 'part' : 'labor');
                $qty = (float) $line['quantity'];

                if ($lineType === 'part') {
                    $part = $parts->get((int) $line['part_id']) ?? Part::query()->whereKey($line['part_id'])->lockForUpdate()->firstOrFail();
                    if ($quantityError = StockUnit::quantityError($part->stock_unit, $qty, $request->user()?->tenant?->business_type)) {
                        throw ValidationException::withMessages(['quantity' => [$quantityError]]);
                    }
                    $explicitPrice = array_key_exists('unit_price', $line) && $line['unit_price'] !== null && $line['unit_price'] !== '';
                    $layers = $explicitPrice
                        ? [['quantity' => $qty, 'unit_price' => (float) $line['unit_price']]]
                        : $part->salePriceLayers($qty);
                    foreach ($layers as $layer) {
                        $layerQty = (float) $layer['quantity'];
                        $unitPrice = round((float) $layer['unit_price'], 2);
                        BillItem::create([
                            'bill_id' => $bill->id,
                            'type' => 'part',
                            'part_id' => $part->id,
                            'description' => $part->name,
                            'quantity' => $layerQty,
                            'unit_price' => $unitPrice,
                            'line_total' => round($unitPrice * $layerQty, 2),
                            'purchase_unit_cost' => $part->cost_price,
                        ]);
                    }
                    $part->takeStock($qty);

                    continue;
                }

                $unitPrice = (float) $line['unit_price'];
                BillItem::create([
                    'bill_id' => $bill->id,
                    'type' => $isGarage ? 'service_addon' : 'labor',
                    'description' => trim((string) $line['description']),
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'line_total' => round($unitPrice * $qty, 2),
                ]);
            }

            if (! empty($data['items'])) {
                $calculator->recalculate($bill);
                $payAmount = array_key_exists('payment_amount', $data)
                    ? (float) $data['payment_amount']
                    : (float) $bill->fresh()->balance_due;
                if ($payAmount > 0) {
                    BillPayment::create([
                        'bill_id' => $bill->id,
                        'amount' => $payAmount,
                        'method' => $data['payment_method'] ?? 'cash',
                        'paid_at' => $this->paymentMoment($admissionDate),
                        'received_by' => $request->user()->id,
                    ]);
                    $calculator->recalculate($bill->fresh());
                }
            }

            return $bill->fresh()->load(['customer', 'vehicle', 'items', 'payments', 'employees:id,name,position,commission_percent']);
        });

        return response()->json($bill, 201);
    }

    public function storeQuick(Request $request, BillCalculator $calculator): JsonResponse
    {
        $type = BusinessTypes::normalizeLegacy((string) ($request->user()->tenant?->business_type ?? BusinessTypes::GARAGE));
        abort_unless(BusinessTypes::usesStoreCounter($type), 422, 'Quick bills are for store tenants.');

        $data = $request->validate([
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'min:0'],
            'quantity' => ['nullable', 'numeric', 'gt:0'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'customer_phone' => ['nullable', 'regex:/^[0-9+() -]{7,20}$/'],
            'payment_method' => ['nullable', Rule::in(['cash', 'card', 'bank_transfer', 'other'])],
            'payment_amount' => ['nullable', 'numeric', 'min:0'],
        ]);

        $bill = DB::transaction(function () use ($data, $request, $calculator) {
            $name = trim((string) ($data['customer_name'] ?? ''));
            $phone = trim((string) ($data['customer_phone'] ?? ''));
            if ($phone !== '') {
                $customer = Customer::resolveFromIntake($name !== '' ? $name : null, $phone);
            } elseif ($name !== '') {
                $customer = Customer::resolveFromIntake($name, null);
            } else {
                $customer = Customer::firstOrCreate(
                    ['phone' => '0000000000'],
                    ['name' => 'Walk-in customer'],
                );
            }

            $quantity = (float) ($data['quantity'] ?? 1);
            $unitPrice = (float) $data['amount'];
            $lineTotal = round($unitPrice * $quantity, 2);

            $bill = Bill::create([
                'bill_number' => 'QCK-'.now()->format('Ymd').'-'.strtoupper(str()->random(6)),
                'customer_id' => $customer->id,
                'admission_date' => today(),
                'notes' => $data['description'],
                'job_kind' => Bill::JOB_KIND_PARTS_SALE,
                'created_by' => $request->user()->id,
            ]);

            BillItem::create([
                'bill_id' => $bill->id,
                'type' => 'charge',
                'description' => $data['description'],
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'line_total' => $lineTotal,
            ]);
            $calculator->recalculate($bill);

            $payAmount = array_key_exists('payment_amount', $data)
                ? (float) $data['payment_amount']
                : $lineTotal;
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

            return $bill->fresh()->load(['customer', 'items', 'payments']);
        });

        return $this->moneyJson($bill, 201);
    }

    public function show(Bill $bill): JsonResponse
    {
        $bill->ensureShareToken();

        $bill->load([
            'customer',
            'vehicle',
            'serviceVehicleClass:id,name',
            'items.part',
            'items.employee:id,name',
            'payments.receiver',
            'refunds.items.billItem',
            'refunds.creator:id,name',
            'creator',
            'salesRef:id,name,phone',
            'returnInvoices.items.billItem',
            'employees:id,name,position,commission_percent',
            'branch:id,name,code,address,phone',
        ]);

        $type = BusinessTypes::normalizeLegacy((string) (request()->user()?->tenant?->business_type ?? ''));
        if ($type === BusinessTypes::GARAGE && ! $bill->isClosed()) {
            app(BillCalculator::class)->recalculate($bill);
            $bill->load(['items.part', 'items.employee:id,name', 'payments.receiver']);
        }
        if ($type === BusinessTypes::WHOLESALE) {
            \App\Support\WholesaleBillView::attach($bill);
        }
        if ($type === BusinessTypes::DELIVERY) {
            $monthBill = \App\Models\DeliveryMonthBill::query()->where('bill_id', $bill->id)->first();
            if ($monthBill) {
                $bill->setAttribute('delivery_month', [
                    'customer_id' => $monthBill->customer_id,
                    'lorry_id' => $monthBill->delivery_lorry_id,
                    'year' => $monthBill->year,
                    'month' => $monthBill->month,
                ]);
            }
        }

        $bill->hideRejectionCommentUnlessVisible(request()->user());

        return $this->moneyJson($bill);
    }

    public function update(Request $request, Bill $bill): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['open', 'partially_paid', 'paid', 'closed', 'owe_in', 'quotation', 'rejected'])],
            'notes' => ['nullable', 'string'],
            'internal_notes' => ['nullable', 'string'],
            'additional_note_color' => ['nullable', Rule::in(['blue', 'red'])],
            ...$this->driverRules(),
            'customer_id' => [
                'sometimes', 'nullable', 'integer',
                Rule::exists('customers', 'id')->where('tenant_id', $request->user()->tenant_id),
            ],
            'customer_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'customer_phone' => ['sometimes', 'nullable', 'regex:/^[0-9+() -]{7,20}$/'],
            'customer_address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'number_plate' => ['sometimes', 'required', 'string', 'max:30'],
            'chassis_number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'make' => ['sometimes', 'nullable', 'string', 'max:100'],
            'model' => ['sometimes', 'nullable', 'string', 'max:100'],
            'year' => ['sometimes', 'nullable', 'integer', 'between:1900,'.(now()->year + 1)],
            'appliance_type' => ['sometimes', 'nullable', 'string', 'max:40'],
            'site_type' => ['sometimes', 'nullable', Rule::in(['home', 'commercial'])],
            'fault_description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'service_place' => ['sometimes', 'nullable', Rule::in(['workshop', 'on_site'])],
            'admission_date' => ['sometimes', 'required', 'date'],
            'odometer' => ['nullable', 'integer', 'min:0'],
            'mileage' => ['nullable', 'integer', 'min:0'],
            'next_service_mileage' => ['nullable', 'integer', 'min:0'],
            'next_service_due_on' => ['nullable', 'date'],
            'hide_amounts' => ['sometimes', 'boolean'],
            'service_vehicle_class_id' => [
                'nullable',
                'integer',
                Rule::exists('service_vehicle_classes', 'id')->where('tenant_id', $request->user()->tenant_id),
            ],
            ...$this->employeeIdsRules($request),
        ]);

        $employeeIds = $data['employee_ids'] ?? null;
        unset($data['employee_ids']);

        if (array_key_exists('hide_amounts', $data)) {
            $isGarage = $request->user()->tenant?->business_type === BusinessTypes::GARAGE;
            abort_unless($isGarage, 422, 'Repair notes are only available on garage jobs.');
            if ($data['hide_amounts'] && (float) $bill->amount_paid > 0) {
                abort(422, 'Amounts cannot be hidden after a payment is recorded.');
            }
        }

        $staffOnly = collect($data)->except([
            'notes', 'internal_notes', 'additional_note_color', 'hide_amounts',
            'driver_name', 'driver_phone', 'customer_id', 'customer_name', 'customer_phone', 'customer_address',
            'number_plate', 'chassis_number', 'make', 'model', 'year',
            'appliance_type', 'site_type', 'fault_description', 'service_place', 'admission_date',
            'mileage', 'next_service_mileage', 'next_service_due_on',
        ])->isEmpty();
        $dateOnly = array_key_exists('admission_date', $data)
            && collect($data)->except(['admission_date'])->isEmpty();
        if ($bill->isClosed() && ! $dateOnly) {
            abort(422, 'Closed bills cannot be edited.');
        }
        if (! $staffOnly) {
            abort_if($bill->isOweIn(), 422, 'Owe-in bills cannot be edited. Record a payment instead.');
        }

        if (($data['status'] ?? null) === 'closed' && ! $this->isPaidBill($bill)) {
            abort(422, 'Only paid bills can be closed.');
        }
        if (($data['status'] ?? null) === 'owe_in') {
            abort(422, 'Use the Owe In action to mark a bill on credit.');
        }
        $this->keepExistingDetail($data, 'driver_name', $bill->driver_name, 'The driver name cannot be removed.');
        $this->keepExistingDetail($data, 'driver_phone', $bill->driver_phone, 'The driver phone cannot be removed.');
        $this->keepExistingDetail($data, 'mileage', $bill->mileage, 'The mileage cannot be removed.');
        $this->keepExistingDetail($data, 'next_service_mileage', $bill->next_service_mileage, 'The next service km cannot be removed.');
        $this->keepExistingDetail($data, 'next_service_due_on', $bill->next_service_due_on, 'The next service date cannot be removed.');
        if (collect(['customer_id', 'customer_name', 'customer_phone', 'customer_address'])->contains(fn (string $key) => array_key_exists($key, $data))) {
            $this->correctCustomer($bill, $data);
        }
        $hasVehicleIdentity = collect(['chassis_number', 'make', 'model', 'year', 'appliance_type', 'site_type', 'fault_description'])
            ->contains(fn (string $key) => array_key_exists($key, $data));
        if ($hasVehicleIdentity) {
            $this->correctVehicleIdentity($bill, $data);
        } elseif (array_key_exists('number_plate', $data)) {
            $this->correctVehicleNumber($bill, (string) $data['number_plate']);
        }
        unset(
            $data['number_plate'],
            $data['chassis_number'],
            $data['make'],
            $data['model'],
            $data['year'],
            $data['appliance_type'],
            $data['site_type'],
            $data['fault_description'],
            $data['customer_id'],
            $data['customer_name'],
            $data['customer_phone'],
            $data['customer_address'],
        );
        $bill->update([...$data, 'updated_by' => $request->user()->id]);
        if ($employeeIds !== null) {
            $this->syncBillEmployees($bill, $employeeIds);
        }

        return response()->json($bill->refresh()->load(['customer', 'vehicle', 'items.part',
            'items.employee:id,name', 'payments', 'employees:id,name,position,commission_percent']));
    }

    public function syncEmployees(Request $request, Bill $bill): JsonResponse
    {
        abort_if($bill->isClosed(), 422, 'Closed bills cannot be edited.');

        $data = $request->validate($this->employeeIdsRules($request));
        $this->syncBillEmployees($bill, $data['employee_ids'] ?? []);

        return $this->moneyJson($bill->fresh()->load(['customer', 'vehicle', 'items.part',
            'items.employee:id,name', 'payments.receiver', 'creator', 'employees:id,name,position,commission_percent']));
    }

    public function deductCommission(Request $request, Bill $bill, Employee $employee): JsonResponse
    {
        abort_unless($request->user()->canAccessFeature('job_commissions'), 403, 'Job commission is not enabled for this account.');
        abort_unless(
            CommissionSchemes::for($request->user()->tenant)->supportsJobDeduction(),
            422,
            'This commission is calculated for the month from paid jobs. It is not deducted on the job card.',
        );

        $assigned = $bill->employees()->where('employees.id', $employee->id)->first();
        abort_unless($assigned, 422, 'Assign this employee to the job card first.');
        abort_if($assigned->pivot->commission_deducted_at, 422, 'Commission is already deducted.');

        $percent = (float) $employee->commission_percent;
        abort_if($percent <= 0, 422, 'Set a commission percent on this employee first.');

        $bill->loadMissing('items');
        $lines = $bill->items->filter(
            fn (BillItem $item) => (int) $item->employee_id === (int) $employee->id && $item->earnsCommission()
        );
        $amount = round($lines->sum(function (BillItem $item) use ($percent) {
            if ($item->commission_amount !== null) {
                return (float) $item->commission_amount;
            }

            return round((float) $item->line_total * $percent / 100, 2);
        }), 2);
        abort_if($amount <= 0, 422, 'There is no labor or service amount to commission yet.');

        DB::transaction(function () use ($request, $bill, $employee, $lines, $percent, $amount) {
            foreach ($lines as $item) {
                if ($item->commission_amount !== null) {
                    continue;
                }
                $item->update([
                    'commission_amount' => round((float) $item->line_total * $percent / 100, 2),
                ]);
            }
            $payment = EmployeePayment::create([
                'employee_id' => $employee->id,
                'bill_id' => $bill->id,
                'kind' => EmployeePayment::KIND_COMMISSION,
                'amount' => $amount,
                'paid_on' => now()->toDateString(),
                'created_by' => $request->user()->id,
                'branch_id' => $bill->branch_id,
            ]);
            $bill->employees()->updateExistingPivot($employee->id, [
                'commission_amount' => $amount,
                'commission_deducted_at' => now(),
                'employee_payment_id' => $payment->id,
            ]);
        });

        return $this->moneyJson($bill->fresh()->load(['customer', 'vehicle', 'items.part',
            'items.employee:id,name', 'payments.receiver', 'creator', 'employees:id,name,position,commission_percent']));
    }

    public function close(Request $request, Bill $bill): JsonResponse
    {
        abort_if($bill->isClosed(), 422, 'This bill is already closed.');
        abort_if($bill->hasPendingCheques(), 422, 'Clear or bounce pending cheques before closing this bill.');
        abort_unless($this->isPaidBill($bill), 422, 'Only paid bills can be closed.');

        $bill->update([
            'status' => 'closed',
            'closed_at' => $bill->closed_at ?? now(),
            'updated_by' => $request->user()->id,
        ]);

        return $this->moneyJson($bill->fresh()->load(['customer', 'vehicle', 'items.part',
            'items.employee:id,name', 'payments.receiver', 'creator']));
    }

    public function markFree(Request $request, Bill $bill): JsonResponse
    {
        abort_unless($request->user()->canAccessFeature('free_service'), 403, 'Free service is not enabled for this account.');

        $data = $request->validate([
            'is_free' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        $reason = trim((string) ($data['reason'] ?? ''));
        if ($data['is_free'] && $reason === '') {
            abort(422, 'Write a reason for the free service.');
        }

        abort_if($bill->isClosed(), 422, 'A closed job stays marked as it was closed.');
        abort_unless($bill->status === 'open', 422, 'Free service can change only while the job is open and nothing has been paid.');
        abort_if((float) $bill->amount_paid > 0, 422, 'Remove the payment before changing free service.');

        $bill->update([
            'is_free' => $data['is_free'],
            'free_reason' => $data['is_free'] ? $reason : null,
            'updated_by' => $request->user()->id,
        ]);
        app(BillCalculator::class)->recalculate($bill);

        return $this->moneyJson($bill->fresh()->load([
            'customer',
            'vehicle',
            'items.part',
            'items.employee:id,name',
            'payments.receiver',
            'creator',
            'employees:id,name,position,commission_percent',
        ]));
    }

    public function markComeback(Request $request, Bill $bill): JsonResponse
    {
        abort_unless($request->user()->canAccessFeature('comeback_repair'), 403, 'Comeback repair is not enabled for this account.');

        $data = $request->validate([
            'is_comeback' => ['required', 'boolean'],
        ]);

        abort_if($bill->isClosed(), 422, 'A closed job stays marked as it was closed.');
        abort_if($bill->isOweIn(), 422, 'Clear the owe-in before marking this as a comeback repair.');
        abort_if((float) $bill->amount_paid > 0, 422, 'Remove the payment before changing comeback repair.');

        $bill->update([
            'is_comeback' => $data['is_comeback'],
            'updated_by' => $request->user()->id,
        ]);
        app(BillCalculator::class)->recalculate($bill);

        return $this->moneyJson($bill->fresh()->load([
            'customer',
            'vehicle',
            'items.part',
            'items.employee:id,name',
            'payments.receiver',
            'creator',
            'employees:id,name,position,commission_percent',
        ]));
    }

    public function oweIn(Request $request, Bill $bill): JsonResponse
    {
        abort_if($bill->isClosed(), 422, 'Closed bills cannot be marked owe in.');
        abort_if($bill->isQuotation(), 422, 'Approve the quotation before putting this sale on credit.');
        abort_if($bill->isOweIn(), 422, 'This bill is already on owe in.');
        abort_if($this->isPaidBill($bill), 422, 'This bill is fully paid. Close it instead.');
        abort_if((float) $bill->subtotal <= 0, 422, 'Add charges before marking this bill owe in.');

        $data = $request->validate([
            'due_date' => ['required', 'date', 'after_or_equal:today'],
        ]);

        $bill->update([
            'status' => 'owe_in',
            'owe_in_due_date' => $data['due_date'],
            'updated_by' => $request->user()->id,
        ]);

        return $this->moneyJson($bill->fresh()->load(['customer', 'vehicle', 'items.part',
            'items.employee:id,name', 'payments.receiver', 'creator']));
    }

    public function moveBranch(Request $request, Bill $bill): JsonResponse
    {
        abort_unless($request->user()->role === 'business_owner', 403);
        $data = $request->validate([
            'branch_id' => ['required', Rule::exists('branches', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);
        abort_if((int) $bill->branch_id === (int) $data['branch_id'], 422, 'This bill is already in that shop.');

        $fromId = (int) $bill->branch_id;
        $toId = (int) $data['branch_id'];

        DB::transaction(function () use ($bill, $fromId, $toId) {
            $bill->load('items.part');
            foreach ($bill->items as $item) {
                if (! $item->part_id || ! $item->part) {
                    continue;
                }
                $qty = (int) $item->quantity;
                $item->part->returnStock($qty, $fromId);
                $item->part->takeStock($qty, $toId);
            }
            $bill->update(['branch_id' => $toId, 'updated_by' => auth()->id()]);
            if ($bill->source_type && $bill->source_id) {
                $source = $bill->source;
                if ($source && isset($source->branch_id)) {
                    $source->update(['branch_id' => $toId]);
                }
            }
        });

        return $this->moneyJson($bill->fresh()->load(['customer', 'vehicle', 'items.part',
            'items.employee:id,name', 'payments', 'branch:id,name,code,address,phone']));
    }

    private function storeGeneric(Request $request, string $type): JsonResponse
    {
        $data = $request->validate([
            'customer_name' => ['nullable', 'string', 'max:255'],
            'customer_phone' => ['nullable', 'regex:/^[0-9+() -]{7,20}$/'],
            'customer_address' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
            'internal_notes' => ['nullable', 'string'],
            'additional_note_color' => ['nullable', Rule::in(['blue', 'red'])],
            'admission_date' => ['nullable', 'date'],
            'job_kind' => ['nullable', Rule::in([Bill::JOB_KIND_REPAIR, Bill::JOB_KIND_PARTS_SALE])],
            ...$this->employeeIdsRules($request),
        ]);

        if (($data['job_kind'] ?? null) === Bill::JOB_KIND_REPAIR) {
            abort_unless(
                $request->user()->canAccessFeature('repair_bills'),
                422,
                'Repair bills are not enabled for this shop.'
            );
        }

        $bill = DB::transaction(function () use ($data, $request, $type) {
            $customer = Customer::resolveFromIntake(
                $data['customer_name'] ?? null,
                $data['customer_phone'] ?? null,
                $data['customer_address'] ?? null,
            );

            return $this->openBill($request, $customer->id, $data, $type);
        });

        return response()->json($bill, 201);
    }

    private function openBill(Request $request, int $customerId, array $data, string $type, ?int $vehicleId = null, ?string $sourceType = null, ?int $sourceId = null): Bill
    {
        $jobKind = $data['job_kind']
            ?? BusinessTypes::defaultJobKind($request->user(), $type);
        if (! BusinessTypes::jobKindAllowed($request->user(), $jobKind)) {
            abort(403, 'This job kind is not enabled for this account.');
        }
        $this->guardAcVehicleJob($type, $jobKind, $vehicleId);
        $this->guardInstallationJob($type, $jobKind, $vehicleId);
        $paintMode = $jobKind === Bill::JOB_KIND_PAINT
            ? ($data['paint_mode'] ?? Bill::PAINT_MODE_PANEL)
            : null;
        $prefix = BusinessTypes::usesStoreCounter($type) && $jobKind === Bill::JOB_KIND_REPAIR
            ? 'REP'
            : BusinessTypes::billPrefix($type);

        $tenant = $request->user()->tenant;
        $billNumber = $tenant?->claimNextBillNumber();
        if (! $billNumber) {
            $billNumber = $prefix.'-'.now()->format('Ymd').'-'.strtoupper(str()->random(6));
        }

        $bill = Bill::create([
            'bill_number' => $billNumber,
            'vehicle_id' => $vehicleId,
            'customer_id' => $customerId,
            'driver_name' => $data['driver_name'] ?? null,
            'driver_phone' => $data['driver_phone'] ?? null,
            'admission_date' => $data['admission_date'] ?? today(),
            'odometer' => $data['odometer'] ?? null,
            'mileage' => $data['mileage'] ?? null,
            'next_service_mileage' => $data['next_service_mileage'] ?? null,
            'next_service_due_on' => $data['next_service_due_on'] ?? null,
            'notes' => $data['notes'] ?? null,
            'job_kind' => $jobKind,
            'service_place' => $data['service_place'] ?? null,
            'paint_mode' => $paintMode,
            'floor_status' => $data['floor_status'] ?? 'waiting',
            'internal_notes' => $data['internal_notes'] ?? null,
            'additional_note_color' => $data['additional_note_color'] ?? null,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'created_by' => $request->user()->id,
        ]);
        $this->syncBillEmployees($bill, $data['employee_ids'] ?? []);

        return $bill->load(['customer', 'vehicle', 'items', 'payments', 'employees:id,name,position,commission_percent']);
    }

    /**
     * @return array<string, list<string>>
     */
    private function correctVehicleNumber(Bill $bill, string $numberPlate): void
    {
        abort_unless($bill->vehicle, 422, 'This job has no vehicle number to change.');
        $plate = strtoupper(trim($numberPlate));
        abort_if($plate === '', 422, match ($bill->vehicle->asset_kind) {
            'appliance' => 'Enter the serial.',
            'site' => 'Enter the site name.',
            default => 'Enter the vehicle number.',
        });
        if (strcasecmp((string) $bill->vehicle->number_plate, $plate) === 0) {
            return;
        }

        $existing = Vehicle::query()
            ->where('number_plate', $plate)
            ->whereKeyNot($bill->vehicle_id)
            ->first();
        if ($existing) {
            $bill->vehicle_id = $existing->id;

            return;
        }

        $bill->vehicle->update(['number_plate' => $plate]);
    }

    /**
     * Correct the vehicle already on this job: plate, chassis, make, model, and year.
     *
     * @param  array<string, mixed>  $data
     */
    private function correctVehicleIdentity(Bill $bill, array $data): void
    {
        abort_unless($bill->vehicle, 422, 'This job has no vehicle to change.');
        $vehicle = $bill->vehicle;
        $updates = [];

        if (array_key_exists('number_plate', $data)) {
            $plate = strtoupper(trim((string) $data['number_plate']));
            abort_if($plate === '', 422, match ($vehicle->asset_kind) {
                'appliance' => 'Enter the serial.',
                'site' => 'Enter the site name.',
                default => 'Enter the vehicle number.',
            });
            $updates['number_plate'] = $plate;
        }
        if (array_key_exists('chassis_number', $data)) {
            $chassis = strtoupper(trim((string) ($data['chassis_number'] ?? '')));
            $chassis = $chassis !== '' ? $chassis : null;
            $this->refuseCleared($vehicle->chassis_number, $chassis, 'The chassis number cannot be removed.');
            if ($chassis) {
                $taken = Vehicle::query()->where('chassis_number', $chassis)->whereKeyNot($vehicle->id)->exists();
                abort_if($taken, 422, 'That chassis number is already on another vehicle.');
            }
            $updates['chassis_number'] = $chassis;
        }
        if (array_key_exists('make', $data)) {
            $make = $this->nullableText($data['make']);
            $this->refuseCleared($vehicle->make, $make, 'The make cannot be removed.');
            $updates['make'] = $make;
        }
        if (array_key_exists('model', $data)) {
            $model = $this->nullableText($data['model']);
            $this->refuseCleared($vehicle->model, $model, 'The model cannot be removed.');
            $updates['model'] = $model;
        }
        if (array_key_exists('year', $data)) {
            $year = $data['year'] === null || $data['year'] === '' ? null : (int) $data['year'];
            $this->refuseCleared($vehicle->year, $year, 'The vehicle year cannot be removed.');
            $updates['year'] = $year;
        }
        if (array_key_exists('appliance_type', $data)) {
            $applianceType = $data['appliance_type'] ?: null;
            if ($vehicle->asset_kind === 'appliance' && $applianceType === null) {
                abort(422, 'Choose the appliance.');
            }
            if ($applianceType !== null) {
                ApplianceType::assertAllowed((int) $bill->tenant_id, $applianceType);
            }
            $updates['appliance_type'] = $applianceType;
        }
        if (array_key_exists('site_type', $data) && $vehicle->asset_kind === 'site') {
            if (! in_array($data['site_type'], ['home', 'commercial'], true)) {
                abort(422, 'Choose home or commercial.');
            }
            $updates['site_type'] = $data['site_type'];
        }
        if (array_key_exists('fault_description', $data)) {
            $updates['fault_description'] = $this->nullableText($data['fault_description']);
        }
        if ($updates !== []) {
            $vehicle->update($updates);
        }
    }

    private function nullableText(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text !== '' ? $text : null;
    }

    /**
     * Point this job at another company, or correct the company already on it.
     * A shared company (other vehicles or job cards) is never renamed in place.
     *
     * @param  array<string, mixed>  $data
     */
    private function correctCustomer(Bill $bill, array $data): void
    {
        $customer = $bill->customer;
        abort_unless($customer, 422, 'This job has no customer to change.');

        $explicitId = ! empty($data['customer_id']);
        $target = null;
        $keepTargetContact = false;

        if ($explicitId) {
            $target = Customer::query()->find($data['customer_id']);
            abort_unless($target, 422, 'That customer was not found.');
        } elseif (array_key_exists('customer_name', $data)) {
            $name = trim((string) ($data['customer_name'] ?? ''));
            if ($name !== '' && strcasecmp($name, trim((string) $customer->name)) !== 0) {
                $matches = Customer::query()
                    ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                    ->whereKeyNot($customer->id)
                    ->get();
                if ($matches->count() > 1) {
                    abort(422, 'More than one customer uses that name. Pick the customer from the list.');
                }
                if ($matches->count() === 1) {
                    $target = $matches->first();
                    $keepTargetContact = true;
                } elseif ($this->customerIsShared($bill, $customer)) {
                    $target = $this->customerForNewName($customer, $data, $name);
                    $keepTargetContact = true;
                }
            }
        }

        if ($target && (int) $target->id !== (int) $customer->id) {
            $bill->customer_id = $target->id;
            if ($bill->vehicle && (int) $bill->vehicle->customer_id !== (int) $target->id) {
                $bill->vehicle->update(['customer_id' => $target->id]);
            }
            $customer = $target;
            if ($keepTargetContact) {
                return;
            }
        }

        $updates = [];
        if (array_key_exists('customer_name', $data)) {
            $name = trim((string) ($data['customer_name'] ?? ''));
            $this->refuseCleared($customer->name, $name !== '' ? $name : null, 'The customer name cannot be removed.');
            if ($name !== '') {
                $updates['name'] = $name;
            }
        }
        if (array_key_exists('customer_phone', $data)) {
            $phone = trim((string) ($data['customer_phone'] ?? ''));
            $this->refuseCleared($customer->phone, $phone !== '' ? $phone : null, 'The customer phone cannot be removed.');
            if ($phone !== '' && $phone !== (string) $customer->phone) {
                $taken = Customer::query()->where('phone', $phone)->whereKeyNot($customer->id)->exists();
                abort_if($taken, 422, 'That phone is already used by another customer.');
            }
            $updates['phone'] = $phone !== '' ? $phone : $customer->phone;
        }
        if (array_key_exists('customer_address', $data)) {
            $address = $this->nullableText($data['customer_address']);
            $this->refuseCleared($customer->address, $address, 'The customer address cannot be removed.');
            $updates['address'] = $address ?? $customer->address;
        }
        if ($updates !== []) {
            $customer->update($updates);
        }
    }

    private function customerIsShared(Bill $bill, Customer $customer): bool
    {
        $otherBills = Bill::query()->where('customer_id', $customer->id)->whereKeyNot($bill->id)->exists();
        $otherVehicles = Vehicle::query()
            ->where('customer_id', $customer->id)
            ->when($bill->vehicle_id, fn ($query) => $query->whereKeyNot($bill->vehicle_id))
            ->exists();

        return $otherBills || $otherVehicles;
    }

    /**
     * A new company name on a shared customer opens a separate customer for this job only.
     *
     * @param  array<string, mixed>  $data
     */
    private function customerForNewName(Customer $customer, array $data, string $name): Customer
    {
        $phone = trim((string) ($data['customer_phone'] ?? ''));
        if ($phone !== '' && $phone === trim((string) $customer->phone)) {
            $phone = '';
        }
        if ($phone !== '') {
            abort_if(
                Customer::query()->where('phone', $phone)->exists(),
                422,
                'That phone is already used by another customer.',
            );
        }

        return Customer::create([
            'name' => $name,
            'phone' => $phone !== '' ? $phone : null,
            'address' => array_key_exists('customer_address', $data)
                ? $this->nullableText($data['customer_address'])
                : $customer->address,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function keepExistingDetail(array $data, string $key, mixed $current, string $message): void
    {
        if (! array_key_exists($key, $data)) {
            return;
        }
        $next = $data[$key];
        if (is_string($next)) {
            $next = trim($next) !== '' ? trim($next) : null;
        }
        $this->refuseCleared($current, $next, $message);
    }

    private function refuseCleared(mixed $current, mixed $next, string $message): void
    {
        $had = trim((string) ($current ?? '')) !== '';
        $has = trim((string) ($next ?? '')) !== '';
        abort_if($had && ! $has, 422, $message);
    }

    private function driverRules(): array
    {
        return [
            'driver_name' => ['nullable', 'string', 'max:255'],
            'driver_phone' => ['nullable', 'regex:/^[0-9+() -]{7,20}$/'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function employeeIdsRules(Request $request): array
    {
        return [
            'employee_ids' => ['nullable', 'array'],
            'employee_ids.*' => ['integer', Rule::exists('employees', 'id')->where('tenant_id', $request->user()->tenant_id)],
        ];
    }

    /**
     * @param  list<int|string>|null  $employeeIds
     */
    private function syncBillEmployees(Bill $bill, ?array $employeeIds): void
    {
        $ids = collect($employeeIds ?? [])
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values();

        $validIds = $ids->isEmpty()
            ? []
            : Employee::query()->whereIn('id', $ids)->pluck('id')->all();

        $existing = $bill->employees()->get()->keyBy('id');
        $locked = $existing->filter(fn (Employee $employee) => $employee->pivot->commission_deducted_at !== null)->keys();
        $removed = $locked->diff($validIds);
        abort_if($removed->isNotEmpty(), 422, 'An employee with deducted commission has to stay on this job card.');

        $dropped = $existing->keys()->map(fn ($id) => (int) $id)->diff(collect($validIds)->map(fn ($id) => (int) $id));
        if ($dropped->isNotEmpty()) {
            $bill->items()->whereIn('employee_id', $dropped->all())->update(['employee_id' => null]);
        }

        $bill->employees()->sync(
            collect($validIds)->mapWithKeys(function (int $id) use ($bill, $existing) {
                $row = $existing->get($id);

                return [$id => [
                    'tenant_id' => $bill->tenant_id,
                    'commission_amount' => $row?->pivot->commission_amount,
                    'commission_deducted_at' => $row?->pivot->commission_deducted_at,
                    'employee_payment_id' => $row?->pivot->employee_payment_id,
                ]];
            })->all()
        );
    }

    private function guardAcVehicleJob(string $type, string $jobKind, ?int $vehicleId): void
    {
        if ($type !== BusinessTypes::AC_SERVICE || $jobKind !== Bill::JOB_KIND_SERVICE || ! $vehicleId) {
            return;
        }
        $assetKind = Vehicle::query()->whereKey($vehicleId)->value('asset_kind');
        if ($assetKind === 'appliance') {
            return;
        }
        throw ValidationException::withMessages([
            'job_kind' => ['Vehicle jobs are repairs only.'],
        ]);
    }

    private function guardInstallationJob(string $type, string $jobKind, ?int $vehicleId): void
    {
        if ($jobKind !== Bill::JOB_KIND_INSTALLATION) {
            return;
        }
        $assetKind = $vehicleId ? Vehicle::query()->whereKey($vehicleId)->value('asset_kind') : null;
        if ($type === BusinessTypes::CCTV) {
            if ($assetKind !== 'site') {
                throw ValidationException::withMessages([
                    'job_kind' => ['Installation is only for site jobs.'],
                ]);
            }

            return;
        }
        if ($type !== BusinessTypes::AC_SERVICE) {
            throw ValidationException::withMessages([
                'job_kind' => ['Installation jobs are only for A/C repair shops.'],
            ]);
        }
        if ($assetKind !== 'appliance') {
            throw ValidationException::withMessages([
                'job_kind' => ['Installation is only for appliance jobs.'],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>|null  $intake
     */
    private function guardSiteAdmit(Request $request, string $type, string $assetKind, ?string $siteType, ?array $intake = null): void
    {
        if ($assetKind !== 'site' && $type !== BusinessTypes::CCTV) {
            return;
        }
        if ($type !== BusinessTypes::CCTV || $assetKind !== 'site') {
            throw ValidationException::withMessages([
                'asset_kind' => ['Site jobs are only for CCTV shops.'],
            ]);
        }
        abort_unless($request->user()->canAccessFeature('admit_site'), 403, 'Site jobs are not enabled for this account.');
        if (! in_array($siteType, ['home', 'commercial'], true)) {
            throw ValidationException::withMessages([
                'site_type' => ['Choose home or commercial.'],
            ]);
        }
        if ($intake === null) {
            return;
        }
        $required = [
            'customer_name' => 'Enter the customer name.',
            'customer_phone' => 'Enter the phone number.',
            'customer_address' => 'Enter the site address.',
            'number_plate' => 'Enter a short site name.',
        ];
        foreach ($required as $key => $message) {
            if (trim((string) ($intake[$key] ?? '')) === '') {
                throw ValidationException::withMessages([$key => [$message]]);
            }
        }
    }

    private function guardApplianceAdmit(Request $request, string $type, string $assetKind, ?string $applianceType): void
    {
        if ($assetKind !== 'appliance') {
            return;
        }
        if ($type !== BusinessTypes::AC_SERVICE) {
            throw ValidationException::withMessages([
                'asset_kind' => ['Appliance admissions are only for A/C repair shops.'],
            ]);
        }
        abort_unless($request->user()->canAccessFeature('admit_appliance'), 403, 'Appliance admissions are not enabled for this account.');
        if ($applianceType === null || $applianceType === '') {
            throw ValidationException::withMessages([
                'appliance_type' => ['Choose the appliance.'],
            ]);
        }
        ApplianceType::assertAllowed((int) $request->user()->tenant_id, $applianceType);
    }

    private function jobType(Request $request): string
    {
        return BusinessTypes::normalizeLegacy((string) ($request->user()->tenant?->business_type ?? BusinessTypes::GARAGE));
    }

    private function isPaidBill(Bill $bill): bool
    {
        if ((float) $bill->balance_due > 0.009) {
            return false;
        }
        if ($bill->customerChargeWaived() || (float) $bill->amount_paid > 0) {
            return true;
        }

        $charges = $bill->items()->whereIn('type', BusinessTypes::chargeItemTypes())->where('shop_use', false);

        return (clone $charges)->where('is_free', true)->exists()
            && ! (clone $charges)->where('is_free', false)->where('line_total', '>', 0)->exists();
    }

    private function paymentMoment(string $date): Carbon
    {
        $day = Carbon::parse($date);
        if ($day->isSameDay(now())) {
            return now();
        }

        return $day->setTimeFrom(now());
    }
}
