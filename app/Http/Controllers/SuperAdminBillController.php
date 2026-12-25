<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\BillItem;
use App\Models\BillPayment;
use App\Models\CottageStay;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\LaborItem;
use App\Models\Part;
use App\Models\PhotoBooking;
use App\Models\RetailSale;
use App\Models\ServiceAddon;
use App\Models\Tenant;
use App\Models\Vehicle;
use App\Services\BillCalculator;
use App\Services\BranchInventory;
use App\Services\MonetaryView;
use App\Support\BusinessTypes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SuperAdminBillController extends Controller
{
    public function index(Request $request, Tenant $tenant): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string', 'max:50'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $with = ['customer', 'vehicle', 'employees:id,name,position', 'payments:id,bill_id,amount,method,cheque_status,cheque_date'];
        if (MonetaryView::for($request->user())->active()) {
            $with[] = 'items';
        }

        $bills = Bill::query()
            ->where('tenant_id', $tenant->id)
            ->with($with)
            ->when(! empty($data['status']), fn ($query) => $query->where('status', $data['status']))
            ->when(! empty($data['search']), function ($query) use ($data) {
                $search = '%'.$data['search'].'%';
                $query->where(fn ($nested) => $nested->where('bill_number', 'like', $search)
                    ->orWhereHas('vehicle', fn ($vehicle) => $vehicle->where('number_plate', 'like', $search))
                    ->orWhereHas('customer', fn ($customer) => $customer->where('name', 'like', $search)));
            })
            ->when(! empty($data['date_from']), fn ($query) => $query->whereDate('admission_date', '>=', $data['date_from']))
            ->when(! empty($data['date_to']), fn ($query) => $query->whereDate('admission_date', '<=', $data['date_to']))
            ->latest('admission_date')
            ->orderByDesc('id')
            ->paginate($data['per_page'] ?? 30);

        return $this->moneyJson($bills);
    }

    public function show(Tenant $tenant, Bill $bill): JsonResponse
    {
        $this->assertBillTenant($tenant, $bill);

        return $this->moneyJson($bill->load(['customer', 'vehicle', 'items.part', 'payments.receiver', 'creator', 'employees:id,name,position']));
    }

    public function update(Request $request, Tenant $tenant, Bill $bill): JsonResponse
    {
        $this->assertBillTenant($tenant, $bill);

        $data = $request->validate([
            'notes' => ['nullable', 'string'],
            'internal_notes' => ['nullable', 'string'],
            'odometer' => ['nullable', 'integer', 'min:0'],
            'mileage' => ['nullable', 'integer', 'min:0'],
            'next_service_mileage' => ['nullable', 'integer', 'min:0'],
            'customer_id' => [
                'sometimes', 'nullable', 'integer',
                Rule::exists('customers', 'id')->where('tenant_id', $tenant->id),
            ],
            'customer_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'customer_phone' => ['sometimes', 'nullable', 'regex:/^[0-9+() -]{7,20}$/'],
            'customer_address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'number_plate' => ['sometimes', 'nullable', 'string', 'max:30'],
            'make' => ['sometimes', 'nullable', 'string', 'max:100'],
            'model' => ['sometimes', 'nullable', 'string', 'max:100'],
            'admission_date' => ['sometimes', 'required', 'date'],
        ]);
        if (collect(['customer_id', 'customer_name', 'customer_phone', 'customer_address'])->contains(fn (string $key) => array_key_exists($key, $data))) {
            $this->correctCustomer($tenant, $bill, $data);
        }
        if (collect(['number_plate', 'make', 'model'])->contains(fn (string $key) => array_key_exists($key, $data))) {
            $this->correctVehicle($tenant, $bill, $data);
        }
        $this->keepExisting($data, 'mileage', $bill->mileage, 'The mileage cannot be removed.');
        $this->keepExisting($data, 'next_service_mileage', $bill->next_service_mileage, 'The next service km cannot be removed.');
        unset($data['customer_id'], $data['customer_name'], $data['customer_phone'], $data['customer_address'], $data['number_plate'], $data['make'], $data['model']);
        $bill->update([...$data, 'updated_by' => $request->user()->id]);

        return $this->moneyJson($bill->fresh()->load(['customer', 'vehicle', 'items.part', 'payments.receiver', 'creator', 'employees:id,name,position']));
    }

    public function reopen(Request $request, Tenant $tenant, Bill $bill, BillCalculator $calculator): JsonResponse
    {
        $this->assertBillTenant($tenant, $bill);
        abort_unless($bill->isClosed(), 422, 'This bill is not closed.');

        $bill->update([
            'status' => 'open',
            'closed_at' => null,
            'owe_in_due_date' => null,
            'updated_by' => $request->user()->id,
        ]);
        $calculator->recalculate($bill);
        $this->audit($request, $tenant, $bill, 'bill.reopened');

        return $this->moneyJson($bill->fresh()->load(['customer', 'vehicle', 'items.part', 'payments.receiver', 'creator']));
    }

    public function close(Request $request, Tenant $tenant, Bill $bill, BillCalculator $calculator): JsonResponse
    {
        $this->assertBillTenant($tenant, $bill);
        abort_if($bill->isClosed(), 422, 'This bill is already closed.');

        $calculator->recalculate($bill);
        $bill->update([
            'status' => 'closed',
            'closed_at' => $bill->closed_at ?? now(),
            'updated_by' => $request->user()->id,
        ]);
        $this->audit($request, $tenant, $bill, 'bill.closed');

        return $this->moneyJson($bill->fresh()->load(['customer', 'vehicle', 'items.part', 'payments.receiver', 'creator']));
    }

    public function destroy(Request $request, Tenant $tenant, Bill $bill): JsonResponse
    {
        $this->assertBillTenant($tenant, $bill);
        $billNumber = $bill->bill_number;

        DB::transaction(function () use ($bill) {
            $bill->load('items.part');
            foreach ($bill->items as $item) {
                if ($item->part_id) {
                    $item->part?->returnStock((float) $item->quantity, $bill->branch_id);
                }
                if ($item->purchase_expense_id) {
                    Expense::whereKey($item->purchase_expense_id)->delete();
                }
            }
            PhotoBooking::where('bill_id', $bill->id)->update(['bill_id' => null]);
            RetailSale::where('bill_id', $bill->id)->update(['bill_id' => null]);
            CottageStay::where('bill_id', $bill->id)->update(['bill_id' => null]);
            $bill->payments()->delete();
            $bill->items()->delete();
            $bill->delete();
        });

        $this->audit($request, $tenant, null, 'bill.deleted', [
            'bill_id' => $bill->id,
            'bill_number' => $billNumber,
        ]);

        return response()->json(['message' => 'Bill deleted.']);
    }

    public function storeItem(Request $request, Tenant $tenant, Bill $bill, BillCalculator $calculator): JsonResponse
    {
        $this->assertBillTenant($tenant, $bill);

        $businessType = $tenant->business_type ?? BusinessTypes::GARAGE;
        $allowed = BusinessTypes::allowedBillItemTypes($businessType);
        $typeMeta = collect(BusinessTypes::billItemTypes($businessType))->keyBy('value');

        $data = $request->validate([
            'type' => ['required', Rule::in($allowed)],
            'part_id' => ['nullable', Rule::exists('parts', 'id')->where('tenant_id', $tenant->id)],
            'description' => ['nullable', 'string', 'max:255'],
            'quantity' => ['nullable', 'numeric', 'gt:0'],
            'unit_price' => ['nullable', 'numeric', 'min:0'],
            'purchase_unit_cost' => ['nullable', 'numeric', 'min:0'],
            'service_addon_id' => ['nullable', Rule::exists('service_addons', 'id')->where('tenant_id', $tenant->id)],
            'labor_item_id' => ['nullable', Rule::exists('labor_items', 'id')->where('tenant_id', $tenant->id)],
        ]);

        $data = ServiceAddon::applyToItemPayload($data, (int) $tenant->id, $bill->service_vehicle_class_id);
        $data = LaborItem::applyToItemPayload($data, (int) $tenant->id);

        $kind = BusinessTypes::billItemKind($data['type']);
        $allowQty = (bool) ($typeMeta[$data['type']]['allow_qty'] ?? false)
            || $kind === 'stock'
            || $data['type'] === 'service_addon'
            || $data['type'] === 'labor';

        if ($data['type'] === 'customer_part') {
            if (blank($data['description'] ?? null)) {
                throw ValidationException::withMessages(['description' => ['Describe the part received from the customer.']]);
            }
            $data['unit_price'] = 0;
            $data['part_id'] = null;
            $data['purchase_unit_cost'] = null;
        }

        if ($data['type'] === 'part' && empty($data['part_id'])) {
            if (blank($data['description'] ?? null)) {
                throw ValidationException::withMessages(['description' => ['Describe the part bought outside.']]);
            }
            if (! array_key_exists('unit_price', $data) || $data['unit_price'] === null) {
                throw ValidationException::withMessages(['unit_price' => ['Enter the selling price for a part bought outside.']]);
            }
            if (! array_key_exists('purchase_unit_cost', $data) || $data['purchase_unit_cost'] === null) {
                throw ValidationException::withMessages(['purchase_unit_cost' => ['Enter the purchase cost for a part bought outside.']]);
            }
        } elseif ($data['type'] !== 'part') {
            $data['purchase_unit_cost'] = null;
        }

        if ($kind !== 'stock' && (! array_key_exists('unit_price', $data) || $data['unit_price'] === null) && $data['type'] !== 'customer_part') {
            if (empty($data['part_id'])) {
                throw ValidationException::withMessages(['unit_price' => ['The cost field is required.']]);
            }
        }

        $quantity = (float) ($data['quantity'] ?? 1);
        if (! $allowQty) {
            $quantity = 1;
        }

        DB::transaction(function () use ($data, $bill, $calculator, $quantity, $request) {
            $part = ! empty($data['part_id'])
                ? Part::where('tenant_id', $bill->tenant_id)->lockForUpdate()->findOrFail($data['part_id'])
                : null;
            if ($part && BranchInventory::partQty($part->id, $bill->branch_id) < $quantity) {
                throw ValidationException::withMessages(['quantity' => ['Insufficient stock for this part.']]);
            }

            $unitPrice = $data['type'] === 'customer_part'
                ? 0.0
                : (float) ($data['unit_price'] ?? $part?->price ?? 0);

            $purchaseUnitCost = $part
                ? (float) $part->cost_price
                : (isset($data['purchase_unit_cost']) && $data['purchase_unit_cost'] !== null
                    ? (float) $data['purchase_unit_cost']
                    : null);

            $expense = null;
            if ($data['type'] === 'part' && ! $part && $purchaseUnitCost !== null && $purchaseUnitCost > 0 && $quantity > 0) {
                $expense = new Expense;
                $expense->forceFill([
                    'category' => 'inventory',
                    'description' => 'Outside part: '.($data['description'] ?? 'Bought outside').' × '.(int) $quantity,
                    'amount' => round($purchaseUnitCost * $quantity, 2),
                    'expense_date' => now()->toDateString(),
                    'payment_status' => Expense::STATUS_PAID,
                    'settled_at' => now(),
                    'created_by' => $request->user()->id,
                ]);
                $expense->tenant_id = $bill->tenant_id;
                $expense->save();
            }

            $item = $bill->items()->make([
                'part_id' => $part?->id,
                'service_addon_id' => $data['service_addon_id'] ?? null,
                'labor_item_id' => $data['labor_item_id'] ?? null,
                'type' => $data['type'],
                'description' => $data['description'] ?? $part?->name ?? BusinessTypes::billItemLabel($data['type']),
                'included_services' => $data['included_services'] ?? null,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'purchase_unit_cost' => $purchaseUnitCost,
                'purchase_expense_id' => $expense?->id,
                'line_total' => round($unitPrice * $quantity, 2),
            ]);
            $item->tenant_id = $bill->tenant_id;
            $item->save();
            $part?->takeStock((float) $quantity, $bill->branch_id);
            $calculator->recalculate($bill);

            return $item;
        });

        $bill->update(['updated_by' => $request->user()->id]);

        return $this->moneyJson($bill->fresh()->load(['customer', 'vehicle', 'items.part', 'payments.receiver', 'creator']), 201);
    }

    public function updateItem(Request $request, Tenant $tenant, Bill $bill, BillItem $item, BillCalculator $calculator): JsonResponse
    {
        $this->assertBillTenant($tenant, $bill);
        abort_unless($item->bill_id === $bill->id && $item->tenant_id === $tenant->id, 404);

        $data = $request->validate([
            'description' => ['sometimes', 'string', 'max:255'],
            'quantity' => ['sometimes', 'numeric', 'gt:0'],
            'unit_price' => ['sometimes', 'numeric', 'min:0'],
        ]);

        DB::transaction(function () use ($data, $bill, $item, $calculator) {
            if (array_key_exists('quantity', $data) && $item->part_id) {
                $newQty = (float) $data['quantity'];
                $delta = round($newQty - (float) $item->quantity, 3);
                if ($delta > 0) {
                    $part = Part::where('tenant_id', $bill->tenant_id)->lockForUpdate()->findOrFail($item->part_id);
                    if (BranchInventory::partQty($part->id, $bill->branch_id) < $delta) {
                        throw ValidationException::withMessages(['quantity' => ['Insufficient stock for this part.']]);
                    }
                    $part->takeStock($delta, $bill->branch_id);
                } elseif ($delta < 0) {
                    $item->part?->returnStock(abs($delta), $bill->branch_id);
                }
            }

            $quantity = (float) ($data['quantity'] ?? $item->quantity);
            $unitPrice = $item->type === 'customer_part'
                ? 0.0
                : (float) ($data['unit_price'] ?? $item->unit_price);

            $item->update([
                'description' => $data['description'] ?? $item->description,
                ...$this->pricedLine($item, $quantity, $unitPrice),
            ]);
            $calculator->recalculate($bill);
        });

        $bill->update(['updated_by' => $request->user()->id]);

        return $this->moneyJson($bill->fresh()->load(['customer', 'vehicle', 'items.part', 'payments.receiver', 'creator']));
    }

    public function destroyItem(Request $request, Tenant $tenant, Bill $bill, BillItem $item, BillCalculator $calculator): JsonResponse
    {
        $this->assertBillTenant($tenant, $bill);
        abort_unless($item->bill_id === $bill->id && $item->tenant_id === $tenant->id, 404);

        DB::transaction(function () use ($bill, $item, $calculator) {
            if ($item->part_id) {
                $item->part?->returnStock((float) $item->quantity, $bill->branch_id);
            }
            if ($item->purchase_expense_id) {
                Expense::whereKey($item->purchase_expense_id)->delete();
            }
            $item->delete();
            $calculator->recalculate($bill);
        });

        $bill->update(['updated_by' => $request->user()->id]);

        return $this->moneyJson($bill->fresh()->load(['customer', 'vehicle', 'items.part', 'payments.receiver', 'creator']));
    }

    public function storePayment(Request $request, Tenant $tenant, Bill $bill, BillCalculator $calculator): JsonResponse
    {
        $this->assertBillTenant($tenant, $bill);

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'method' => ['required', Rule::in(['cash', 'card', 'bank_transfer', 'other'])],
            'reference' => ['nullable', 'string', 'max:100'],
            'paid_at' => ['nullable', 'date'],
        ]);

        DB::transaction(function () use ($data, $bill, $request, $calculator) {
            $payment = $bill->payments()->make([
                ...$data,
                'paid_at' => $data['paid_at'] ?? now(),
                'received_by' => $request->user()->id,
            ]);
            $payment->tenant_id = $bill->tenant_id;
            $payment->save();
            $calculator->recalculate($bill);
            if ((float) $bill->fresh()->amount_paid > 0 && $bill->hide_amounts) {
                $bill->update(['hide_amounts' => false]);
            }
        });

        $bill->update(['updated_by' => $request->user()->id]);

        return $this->moneyJson($bill->fresh()->load(['customer', 'vehicle', 'items.part', 'payments.receiver', 'creator']), 201);
    }

    public function destroyPayment(Request $request, Tenant $tenant, Bill $bill, BillPayment $payment, BillCalculator $calculator): JsonResponse
    {
        $this->assertBillTenant($tenant, $bill);
        abort_unless($payment->bill_id === $bill->id && $payment->tenant_id === $tenant->id, 404);

        DB::transaction(function () use ($bill, $payment, $calculator) {
            $payment->delete();
            $calculator->recalculate($bill);
        });

        $bill->update(['updated_by' => $request->user()->id]);

        return $this->moneyJson($bill->fresh()->load(['customer', 'vehicle', 'items.part', 'payments.receiver', 'creator']));
    }

    public function parts(Request $request, Tenant $tenant): JsonResponse
    {
        $search = $request->string('search')->toString();

        $parts = Part::query()
            ->where('tenant_id', $tenant->id)
            ->when($search !== '', function ($query) use ($search) {
                $like = '%'.$search.'%';
                $query->where(fn ($nested) => $nested
                    ->where('name', 'like', $like)
                    ->orWhere('sku', 'like', $like)
                    ->orWhere('brand', 'like', $like));
            })
            ->orderBy('name')
            ->limit(50)
            ->get(['id', 'name', 'price', 'stock_qty', 'sku', 'brand']);

        return $this->moneyJson($parts);
    }

    /**
     * @return array{quantity: float, unit_price: float, line_vat: float, line_discount: float, line_extra: float, line_total: float}
     */
    private function pricedLine(BillItem $item, float $quantity, float $unitPrice): array
    {
        $gross = round($unitPrice * $quantity, 2);
        $percent = (float) ($item->discount_percent ?? 0);
        if ($percent > 0) {
            $gross = round($gross * (1 - ($percent / 100)), 2);
        }
        $vat = round(max(0, (float) ($item->line_vat ?? 0)), 2);
        if ($vat - $gross > 0.009) {
            throw ValidationException::withMessages([
                'quantity' => ['VAT on this line is more than the new amount. Lower the VAT first.'],
            ]);
        }
        $net = round($gross - $vat, 2);
        $discount = round(max(0, (float) ($item->line_discount ?? 0)), 2);
        if ($discount - $net > 0.009) {
            throw ValidationException::withMessages([
                'quantity' => ['The discount on this line is more than the new amount. Lower the discount first.'],
            ]);
        }
        $extra = round(max(0, (float) ($item->line_extra ?? 0)), 2);

        return [
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'line_vat' => $vat,
            'line_discount' => $discount,
            'line_extra' => $extra,
            'line_total' => round($net - $discount + $extra, 2),
        ];
    }

    /**
     * Point this job at another customer, or correct the customer already on it.
     * A shared customer is never renamed in place. Status does not block the change.
     *
     * @param  array<string, mixed>  $data
     */
    private function correctCustomer(Tenant $tenant, Bill $bill, array $data): void
    {
        $customer = $bill->customer;
        abort_unless($customer && (int) $customer->tenant_id === (int) $tenant->id, 422, 'This job has no customer to change.');

        $explicitId = ! empty($data['customer_id']);
        $target = null;
        $keepTargetContact = false;

        if ($explicitId) {
            $target = Customer::query()->where('tenant_id', $tenant->id)->find($data['customer_id']);
            abort_unless($target, 422, 'That customer was not found.');
        } elseif (array_key_exists('customer_name', $data)) {
            $name = trim((string) ($data['customer_name'] ?? ''));
            if ($name !== '' && strcasecmp($name, trim((string) $customer->name)) !== 0) {
                $matches = Customer::query()
                    ->where('tenant_id', $tenant->id)
                    ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                    ->whereKeyNot($customer->id)
                    ->get();
                if ($matches->count() > 1) {
                    abort(422, 'More than one customer uses that name. Pick the customer from the list.');
                }
                if ($matches->count() === 1) {
                    $target = $matches->first();
                    $keepTargetContact = true;
                } elseif ($this->customerIsShared($tenant, $bill, $customer)) {
                    $target = $this->customerForNewName($tenant, $customer, $data, $name);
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
                $taken = Customer::query()->where('tenant_id', $tenant->id)->where('phone', $phone)->whereKeyNot($customer->id)->exists();
                abort_if($taken, 422, 'That phone is already used by another customer.');
            }
            $updates['phone'] = $phone !== '' ? $phone : $customer->phone;
        }
        if (array_key_exists('customer_address', $data)) {
            $address = trim((string) ($data['customer_address'] ?? ''));
            $address = $address !== '' ? $address : null;
            $this->refuseCleared($customer->address, $address, 'The customer address cannot be removed.');
            $updates['address'] = $address ?? $customer->address;
        }
        if ($updates !== []) {
            $customer->update($updates);
        }
    }

    /**
     * Correct the vehicle already on this job. Status does not block the change.
     *
     * @param  array<string, mixed>  $data
     */
    private function correctVehicle(Tenant $tenant, Bill $bill, array $data): void
    {
        $vehicle = $bill->vehicle;
        abort_unless($vehicle && (int) $vehicle->tenant_id === (int) $tenant->id, 422, 'This job has no vehicle to change.');

        $updates = [];
        if (array_key_exists('number_plate', $data)) {
            $plate = strtoupper(trim((string) $data['number_plate']));
            abort_if($plate === '', 422, 'Enter the vehicle number.');
            $updates['number_plate'] = $plate;
        }
        if (array_key_exists('make', $data)) {
            $make = trim((string) ($data['make'] ?? ''));
            $make = $make !== '' ? $make : null;
            $this->refuseCleared($vehicle->make, $make, 'The make cannot be removed.');
            $updates['make'] = $make;
        }
        if (array_key_exists('model', $data)) {
            $model = trim((string) ($data['model'] ?? ''));
            $model = $model !== '' ? $model : null;
            $this->refuseCleared($vehicle->model, $model, 'The model cannot be removed.');
            $updates['model'] = $model;
        }
        if ($updates !== []) {
            $vehicle->update($updates);
        }
    }

    private function keepExisting(array $data, string $key, mixed $current, string $message): void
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

    private function customerIsShared(Tenant $tenant, Bill $bill, Customer $customer): bool
    {
        $otherBills = Bill::query()
            ->where('tenant_id', $tenant->id)
            ->where('customer_id', $customer->id)
            ->whereKeyNot($bill->id)
            ->exists();
        $otherVehicles = Vehicle::query()
            ->where('tenant_id', $tenant->id)
            ->where('customer_id', $customer->id)
            ->when($bill->vehicle_id, fn ($query) => $query->whereKeyNot($bill->vehicle_id))
            ->exists();

        return $otherBills || $otherVehicles;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function customerForNewName(Tenant $tenant, Customer $customer, array $data, string $name): Customer
    {
        $phone = trim((string) ($data['customer_phone'] ?? ''));
        if ($phone !== '' && $phone === trim((string) $customer->phone)) {
            $phone = '';
        }
        if ($phone !== '') {
            abort_if(
                Customer::query()->where('tenant_id', $tenant->id)->where('phone', $phone)->exists(),
                422,
                'That phone is already used by another customer.',
            );
        }

        $created = new Customer([
            'name' => $name,
            'phone' => $phone !== '' ? $phone : null,
            'address' => array_key_exists('customer_address', $data)
                ? (trim((string) $data['customer_address']) !== '' ? trim((string) $data['customer_address']) : $customer->address)
                : $customer->address,
        ]);
        $created->tenant_id = $tenant->id;
        $created->save();

        return $created;
    }

    private function refuseCleared(mixed $current, mixed $next, string $message): void
    {
        $had = trim((string) ($current ?? '')) !== '';
        $has = trim((string) ($next ?? '')) !== '';
        abort_if($had && ! $has, 422, $message);
    }

    private function assertBillTenant(Tenant $tenant, Bill $bill): void
    {
        abort_unless($bill->tenant_id === $tenant->id, 404);
    }

    private function audit(Request $request, Tenant $tenant, ?Bill $bill, string $action, array $metadata = []): void
    {
        AuditLog::create([
            'user_id' => $request->user()->id,
            'tenant_id' => $tenant->id,
            'action' => $action,
            'subject_type' => Bill::class,
            'subject_id' => $bill?->id ?? ($metadata['bill_id'] ?? null),
            'metadata' => array_filter([
                'bill_number' => $bill?->bill_number,
                ...$metadata,
            ]),
            'ip_address' => $request->ip(),
        ]);
    }
}
