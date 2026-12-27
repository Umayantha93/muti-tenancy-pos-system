<?php

namespace App\Http\Controllers;

use App\Models\Bill;
use App\Models\BillItem;
use App\Models\DiscountType;
use App\Models\Expense;
use App\Models\LaborItem;
use App\Models\Part;
use App\Models\ServiceAddon;
use App\Services\BillCalculator;
use App\Services\BranchInventory;
use App\Services\PartSerials;
use App\Support\BusinessTypes;
use App\Support\StockUnit;
use App\Support\WarrantyPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BillItemController extends Controller
{
    public function store(Request $request, Bill $bill, BillCalculator $calculator): JsonResponse
    {
        abort_if($bill->isClosed(), 422, 'Closed bills cannot be edited.');
        abort_if(
            $bill->isOweIn() && $request->input('type') !== 'discount',
            422,
            'Owe-in bills cannot be edited. Record a payment or add a discount.'
        );

        $businessType = $request->user()->tenant?->business_type ?? BusinessTypes::GARAGE;
        $allowed = BusinessTypes::allowedBillItemTypes($businessType);
        $typeMeta = collect(BusinessTypes::billItemTypes($businessType))->keyBy('value');

        $data = $request->validate([
            'type' => ['required', Rule::in($allowed)],
            'section' => ['nullable', Rule::in(['service', 'repair', 'discount'])],
            'part_id' => ['nullable', Rule::exists('parts', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'description' => ['nullable', 'string', 'max:255'],
            'quantity' => ['nullable', 'numeric', 'gt:0'],
            'unit_price' => ['nullable', 'numeric', 'min:0'],
            'purchase_unit_cost' => ['nullable', 'numeric', 'min:0'],
            'service_addon_id' => ['nullable', Rule::exists('service_addons', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'discount_type_id' => ['nullable', Rule::exists('discount_types', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'labor_item_id' => ['nullable', Rule::exists('labor_items', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'employee_id' => ['nullable', 'integer', Rule::exists('employees', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'line_vat' => ['nullable', 'numeric', 'min:0'],
            'line_discount' => ['nullable', 'numeric', 'min:0'],
            'line_extra' => ['nullable', 'numeric', 'min:0'],
            'warranty_months' => ['nullable', 'integer', 'min:0', 'max:120'],
            'warranty_starts_on' => ['nullable', 'date'],
            'warranty_until' => ['nullable', 'date'],
            'serials' => ['nullable', 'array'],
            'serials.*' => ['string', 'max:40'],
            'shop_use' => ['sometimes', 'boolean'],
        ]);

        if (BusinessTypes::usesStoreCounter($businessType) && ($data['type'] ?? '') === 'labor') {
            abort_unless(
                $request->user()->canAccessFeature('repair_bills') && $bill->job_kind === Bill::JOB_KIND_REPAIR,
                422,
                'Repair charges can only be added to a repair bill.'
            );
        }

        if (
            BusinessTypes::normalizeLegacy((string) $businessType) === BusinessTypes::GARAGE
            && $bill->job_kind === Bill::JOB_KIND_PARTS_SALE
        ) {
            $type = (string) ($data['type'] ?? '');
            $customService = $type === 'service_addon' && empty($data['service_addon_id']);
            abort_unless(
                in_array($type, ['part', 'labor', 'discount'], true) || $customService,
                422,
                'Instant bills only accept inventory, custom charges, or discounts.'
            );
            if ($type === 'part') {
                abort_unless(! empty($data['part_id']), 422, 'Pick a stocked inventory item.');
            }
        }

        $data['section'] = $this->resolveSection($bill, $data);
        $data['shop_use'] = $this->resolvedShopUse($request, $bill, $data);
        $this->guardAcServiceAddon($bill, $data);
        $this->assertAssignableTechnician($bill, (string) $data['type'], $data['employee_id'] ?? null);
        $lineCatalog = $this->lineCatalog($request, $bill);
        $data = ServiceAddon::applyToItemPayload($data, (int) $request->user()->tenant_id, $bill->service_vehicle_class_id, $lineCatalog);
        $data = LaborItem::applyToItemPayload($data, (int) $request->user()->tenant_id, null, $lineCatalog);
        if (($data['type'] ?? '') === 'discount' || ! empty($data['discount_type_id'])) {
            $chargeSubtotal = (float) $bill->items()
                ->get()
                ->filter(fn (BillItem $item) => in_array(BusinessTypes::billItemKind($item->type), ['charge', 'stock'], true) && ! $item->is_free && ! $item->shop_use)
                ->sum(fn (BillItem $item) => (float) $item->line_total);
            $data = DiscountType::applyToItemPayload($data, (int) $request->user()->tenant_id, $chargeSubtotal);
        }
        $this->assertLineReady($data, $typeMeta);

        $item = DB::transaction(function () use ($data, $bill, $calculator, $request) {
            $item = $this->createLine($bill, $data, $request);
            if ($bill->isOweIn() && $item->type === 'discount') {
                $max = $this->maxOweInDiscount($bill);
                if ((float) $item->line_total - $max > 0.009) {
                    throw ValidationException::withMessages([
                        'unit_price' => ['Discount cannot be more than the amount still owed ('.number_format($max, 2, '.', '').').'],
                    ]);
                }
            }
            $calculator->recalculate($bill);

            return $item;
        });

        return response()->json(['item' => $item->load('part'), 'bill' => $bill->fresh()], 201);
    }

    public function storePanel(Request $request, Bill $bill, BillCalculator $calculator): JsonResponse
    {
        abort_if($bill->isLockedForEdits(), 422, $bill->isOweIn()
            ? 'Owe-in bills cannot be edited. Record a payment instead.'
            : 'Closed bills cannot be edited.');

        $businessType = (string) ($request->user()->tenant?->business_type ?? BusinessTypes::GARAGE);
        $paintJob = $businessType === BusinessTypes::PAINT
            || ($businessType === BusinessTypes::GARAGE
                && $bill->job_kind === Bill::JOB_KIND_PAINT
                && $request->user()->canAccessFeature('admit_paint'));
        if (! $paintJob) {
            abort(422, 'Panel groups are only available on paint jobs.');
        }

        $tenantId = (int) $request->user()->tenant_id;
        $data = $request->validate([
            'panel_name' => ['required', 'string', 'max:255'],
            'labor' => ['nullable', 'array'],
            'labor.*.labor_item_id' => ['nullable', Rule::exists('labor_items', 'id')->where('tenant_id', $tenantId)],
            'labor.*.description' => ['nullable', 'string', 'max:255'],
            'labor.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'labor.*.quantity' => ['required', 'numeric', 'gt:0'],
            'materials' => ['nullable', 'array'],
            'materials.*.part_id' => ['required', Rule::exists('parts', 'id')->where('tenant_id', $tenantId)],
            'materials.*.quantity' => ['required', 'numeric', 'gt:0'],
            'materials.*.shop_use' => ['sometimes', 'boolean'],
        ]);

        $labor = $data['labor'] ?? [];
        $materials = $data['materials'] ?? [];
        if ($labor === [] && $materials === []) {
            throw ValidationException::withMessages([
                'labor' => ['Add labor or materials for this panel.'],
            ]);
        }

        $typeMeta = collect(BusinessTypes::billItemTypes($businessType))->keyBy('value');
        $panelName = trim($data['panel_name']);
        $groupId = (string) Str::uuid();

        $items = DB::transaction(function () use ($labor, $materials, $bill, $calculator, $request, $tenantId, $typeMeta, $panelName, $groupId, $businessType) {
            $created = [];
            $laborIds = collect($labor)->pluck('labor_item_id')->filter()->unique()->all();
            $laborItems = $laborIds === []
                ? collect()
                : LaborItem::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->whereIn('id', $laborIds)
                    ->get()
                    ->keyBy('id');
            $partIds = collect($materials)->pluck('part_id')->filter()->map(fn ($id) => (int) $id)->unique()->values();
            $parts = $partIds->isEmpty()
                ? collect()
                : Part::query()->whereIn('id', $partIds->all())->lockForUpdate()->get()->keyBy('id');
            $stock = (object) [
                'parts' => $parts,
                'qty' => BranchInventory::partQtys($partIds, $bill->branch_id),
                'required' => PartSerials::requiredMap($parts),
            ];

            foreach ($labor as $index => $row) {
                $catalog = ! empty($row['labor_item_id']) ? $laborItems->get((int) $row['labor_item_id']) : null;
                $payload = LaborItem::applyToItemPayload([
                    'type' => 'labor',
                    'labor_item_id' => $row['labor_item_id'] ?? null,
                    'description' => $row['description'] ?? null,
                    'unit_price' => $row['unit_price'] ?? null,
                    'quantity' => $row['quantity'],
                ], $tenantId, $catalog, 'paint');
                $payload['panel_group_id'] = $groupId;
                $payload['panel_name'] = $panelName;
                if (empty($payload['labor_item_id'])) {
                    if (blank($payload['description'] ?? null) || ! isset($payload['unit_price']) || $payload['unit_price'] === null || $payload['unit_price'] === '') {
                        throw ValidationException::withMessages([
                            "labor.$index.description" => ['Pick labor from the catalog, or enter a description and hourly rate.'],
                        ]);
                    }
                }
                $this->assertLineReady($payload, $typeMeta);
                $created[] = $this->createLine($bill, $payload, $request, $stock);
            }

            foreach ($materials as $row) {
                $payload = [
                    'type' => 'part',
                    'part_id' => $row['part_id'],
                    'quantity' => $row['quantity'],
                    'panel_group_id' => $groupId,
                    'panel_name' => $panelName,
                    'shop_use' => $this->resolvedShopUse($request, $bill, [
                        'type' => 'part',
                        'shop_use' => array_key_exists('shop_use', $row)
                            ? $row['shop_use']
                            : (BusinessTypes::normalizeLegacy($businessType) === BusinessTypes::PAINT),
                    ]),
                ];
                $this->assertLineReady($payload, $typeMeta);
                $created[] = $this->createLine($bill, $payload, $request, $stock);
            }

            $calculator->recalculate($bill);

            return $created;
        });

        return response()->json([
            'items' => (new \Illuminate\Database\Eloquent\Collection($items))->load('part'),
            'bill' => $bill->fresh()->load(['customer', 'vehicle', 'items.part', 'payments']),
        ], 201);
    }

    public function update(Request $request, Bill $bill, BillItem $item, BillCalculator $calculator): JsonResponse
    {
        abort_unless($item->bill_id === $bill->id, 404);
        if ($this->isVatOnlyUpdate($request)) {
            abort_if($bill->isClosed(), 422, 'Closed bills cannot be edited.');

            return $this->saveLineVat($request, $bill, $item, $calculator);
        }
        abort_if($bill->isLockedForEdits(), 422, $bill->isOweIn()
            ? 'Owe-in bills cannot be edited. Record a payment instead.'
            : 'Closed bills cannot be edited.');

        $data = $request->validate([
            'quantity' => ['sometimes', 'numeric', 'gt:0'],
            'unit_price' => ['sometimes', 'numeric', 'min:0'],
            'line_discount' => ['sometimes', 'numeric', 'min:0'],
            'line_extra' => ['sometimes', 'numeric', 'min:0'],
            'is_free' => ['sometimes', 'boolean'],
            'shop_use' => ['sometimes', 'boolean'],
            'employee_id' => ['sometimes', 'nullable', 'integer', Rule::exists('employees', 'id')->where('tenant_id', $request->user()->tenant_id)],
        ]);

        if (
            array_key_exists('shop_use', $data)
            && ! array_key_exists('quantity', $data)
            && ! array_key_exists('unit_price', $data)
            && ! array_key_exists('line_discount', $data)
            && ! array_key_exists('line_extra', $data)
            && ! array_key_exists('is_free', $data)
        ) {
            $shopUse = $this->resolvedShopUse($request, $bill, [
                'type' => $item->type,
                'shop_use' => $data['shop_use'],
            ]);
            abort_if((float) $bill->amount_paid > 0, 422, 'Remove the payment before changing shop use.');

            DB::transaction(function () use ($shopUse, $bill, $item, $calculator) {
                $item->update(['shop_use' => $shopUse]);
                $calculator->recalculate($bill);
            });

            return response()->json([
                'item' => $item->fresh(),
                'bill' => $bill->fresh()->load(['customer', 'vehicle', 'items.part', 'payments', 'employees:id,name,position,commission_percent']),
            ]);
        }

        if (array_key_exists('employee_id', $data) && ! array_key_exists('quantity', $data) && ! array_key_exists('unit_price', $data) && ! array_key_exists('line_discount', $data) && ! array_key_exists('line_extra', $data)) {
            $this->assignLineTechnician($bill, $item, $data['employee_id'] ?? null);

            return response()->json([
                'item' => $item->fresh(),
                'bill' => $bill->fresh()->load(['customer', 'vehicle', 'items.part', 'payments', 'employees:id,name,position,commission_percent']),
            ]);
        }

        if (
            array_key_exists('is_free', $data)
            && ! array_key_exists('quantity', $data)
            && ! array_key_exists('unit_price', $data)
            && ! array_key_exists('line_discount', $data)
            && ! array_key_exists('line_extra', $data)
        ) {
            abort_unless($request->user()->canAccessFeature('free_service'), 403, 'Free lines are not enabled for this account.');
            abort_if(in_array($item->type, ['discount', 'customer_part', 'advance'], true), 422, 'This line cannot be free.');
            abort_if((float) $bill->amount_paid > 0, 422, 'Remove the payment before changing a free line.');

            DB::transaction(function () use ($data, $bill, $item, $calculator) {
                $item->update(['is_free' => (bool) $data['is_free']]);
                $calculator->recalculate($bill);
            });

            return response()->json([
                'item' => $item->fresh(),
                'bill' => $bill->fresh()->load(['customer', 'vehicle', 'items.part', 'payments', 'employees:id,name,position,commission_percent']),
            ]);
        }

        if (array_key_exists('line_discount', $data) && ! array_key_exists('quantity', $data) && ! array_key_exists('unit_price', $data) && ! array_key_exists('line_extra', $data)) {
            abort_unless($request->user()->canAccessFeature('line_discounts'), 403, 'Line discounts are not enabled for this account.');
            abort_if(in_array($item->type, ['discount', 'customer_part', 'advance'], true) || $item->shop_use, 422, 'This line cannot take a discount.');

            DB::transaction(function () use ($data, $bill, $item, $calculator) {
                $item->update($this->pricedLine($item, (float) $item->quantity, (float) $item->unit_price, (float) $data['line_discount']));
                $calculator->recalculate($bill);
            });

            return response()->json([
                'item' => $item->fresh(),
                'bill' => $bill->fresh()->load(['customer', 'vehicle', 'items.part', 'payments', 'employees:id,name,position,commission_percent']),
            ]);
        }

        if (array_key_exists('line_extra', $data) && ! array_key_exists('quantity', $data) && ! array_key_exists('unit_price', $data) && ! array_key_exists('line_discount', $data)) {
            $this->assertCanUseLineExtra($request, $item);

            DB::transaction(function () use ($data, $bill, $item, $calculator) {
                $item->update($this->pricedLine($item, (float) $item->quantity, (float) $item->unit_price, null, null, (float) $data['line_extra']));
                $calculator->recalculate($bill);
            });

            return response()->json([
                'item' => $item->fresh(),
                'bill' => $bill->fresh()->load(['customer', 'vehicle', 'items.part', 'payments', 'employees:id,name,position,commission_percent']),
            ]);
        }

        $shopType = BusinessTypes::normalizeLegacy((string) $bill->tenant?->business_type);
        $editableService = $item->type === 'service_addon'
            && in_array($shopType, [BusinessTypes::GARAGE, BusinessTypes::AC_SERVICE], true);
        if ($item->type !== 'labor' && ! $editableService) {
            abort(422, 'Only labor lines can be updated on this bill.');
        }
        if (array_key_exists('line_extra', $data)) {
            $this->assertCanUseLineExtra($request, $item);
        }

        DB::transaction(function () use ($data, $bill, $item, $calculator) {
            $quantity = (float) ($data['quantity'] ?? $item->quantity);
            $unitPrice = (float) ($data['unit_price'] ?? $item->unit_price);
            $discount = array_key_exists('line_discount', $data) ? (float) $data['line_discount'] : null;
            $extra = array_key_exists('line_extra', $data) ? (float) $data['line_extra'] : null;
            $item->update($this->pricedLine($item, $quantity, $unitPrice, $discount, null, $extra));
            $calculator->recalculate($bill);
        });

        return response()->json(['item' => $item->fresh(), 'bill' => $bill->fresh()->load(['customer', 'vehicle', 'items.part', 'payments'])]);
    }

    public function destroy(Bill $bill, BillItem $item, BillCalculator $calculator): JsonResponse
    {
        abort_unless($item->bill_id === $bill->id, 404);
        abort_if($bill->isClosed(), 422, 'Closed bills cannot be edited.');
        abort_if(
            $bill->isOweIn() && $item->type !== 'discount',
            422,
            'Owe-in bills cannot be edited. Record a payment or add a discount.'
        );
        abort_if($item->commission_amount !== null, 422, 'This line is already included in a deducted commission.');

        DB::transaction(function () use ($bill, $item, $calculator) {
            $lines = $item->panel_group_id
                ? $bill->items()->where('panel_group_id', $item->panel_group_id)->with('part')->get()
                : collect([$item->loadMissing('part')]);

            foreach ($lines as $line) {
                abort_if($line->commission_amount !== null, 422, 'This line is already included in a deducted commission.');
                if ($line->part_id && ! $bill->isQuotation()) {
                    $line->part?->returnStock((float) $line->quantity, $bill->branch_id);
                }
                if ($line->purchase_expense_id) {
                    Expense::whereKey($line->purchase_expense_id)->delete();
                }
                $line->delete();
            }
            $calculator->recalculate($bill);
        });

        return response()->json(['bill' => $bill->fresh()]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  Collection<string, array<string, mixed>>  $typeMeta
     */
    /**
     * @param  array<string, mixed>  $data
     */
    private function assertAssignableTechnician(Bill $bill, string $type, mixed $employeeId): void
    {
        if ($employeeId === null || $employeeId === '') {
            return;
        }
        abort_unless(in_array($type, BillItem::COMMISSION_TYPES, true), 422, 'Only labor and service lines can be assigned.');
        $this->assertTechnicianOnCard($bill, (int) $employeeId);
    }

    private function assignLineTechnician(Bill $bill, BillItem $item, ?int $employeeId): void
    {
        abort_unless($item->earnsCommission(), 422, 'Only labor and service lines can be assigned.');
        abort_if(
            $item->commission_amount !== null || $this->technicianDeducted($bill, $item->employee_id),
            422,
            'This line is already included in a deducted commission.'
        );
        if ($employeeId) {
            $this->assertTechnicianOnCard($bill, $employeeId);
            abort_if($this->technicianDeducted($bill, $employeeId), 422, 'That technician\'s commission is already deducted.');
        }
        $item->update(['employee_id' => $employeeId]);
    }

    private function assertTechnicianOnCard(Bill $bill, int $employeeId): void
    {
        abort_unless(
            $bill->employees()->where('employees.id', $employeeId)->exists(),
            422,
            'Assign this technician to the job card first.'
        );
    }

    private function technicianDeducted(Bill $bill, mixed $employeeId): bool
    {
        if (! $employeeId) {
            return false;
        }
        $assigned = $bill->employees()->where('employees.id', $employeeId)->first();

        return $assigned?->pivot->commission_deducted_at !== null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolvedShopUse(Request $request, Bill $bill, array $data): bool
    {
        $requested = filter_var($data['shop_use'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (! $requested) {
            return false;
        }

        $type = BusinessTypes::normalizeLegacy((string) ($request->user()?->tenant?->business_type ?? ''));
        abort_unless($type === BusinessTypes::PAINT, 422, 'Shop use is only available on paint shops.');
        abort_unless(($data['type'] ?? '') === 'part', 422, 'Shop use is only available on inventory lines.');
        abort_if($bill->job_kind === Bill::JOB_KIND_PARTS_SALE, 422, 'Counter sales cannot be marked as shop use.');

        return true;
    }

    private function lineCatalog(Request $request, Bill $bill): string
    {
        $type = BusinessTypes::normalizeLegacy((string) ($request->user()->tenant?->business_type ?? ''));
        if ($type === BusinessTypes::PAINT || $bill->job_kind === Bill::JOB_KIND_PAINT) {
            return 'paint';
        }
        if ($type === BusinessTypes::AC_SERVICE) {
            return 'ac';
        }
        if ($type === BusinessTypes::CCTV) {
            return 'cctv';
        }

        return 'garage';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function guardAcServiceAddon(Bill $bill, array $data): void
    {
        if (($data['type'] ?? '') !== 'service_addon' || empty($data['service_addon_id'])) {
            return;
        }
        $type = BusinessTypes::normalizeLegacy((string) ($bill->tenant?->business_type ?? ''));
        if ($type !== BusinessTypes::AC_SERVICE) {
            return;
        }
        $bill->loadMissing('vehicle');
        if ($bill->job_kind === Bill::JOB_KIND_SERVICE && $bill->vehicle?->asset_kind === 'appliance') {
            return;
        }
        throw ValidationException::withMessages([
            'service_addon_id' => ['Home AC services are only for appliance service jobs.'],
        ]);
    }

    private function resolveSection(Bill $bill, array $data): string
    {
        $type = (string) $data['type'];
        $derived = match ($type) {
            'discount' => 'discount',
            'service_addon', 'service', 'charge' => 'service',
            'labor' => 'repair',
            default => $bill->job_kind === Bill::JOB_KIND_SERVICE ? 'service' : 'repair',
        };

        if ($bill->job_kind !== Bill::JOB_KIND_BOTH) {
            return $derived;
        }

        $section = in_array($data['section'] ?? null, ['service', 'repair', 'discount'], true)
            ? (string) $data['section']
            : $derived;
        $allowed = match ($section) {
            'service' => ['service_addon', 'service', 'charge', 'part', 'customer_part'],
            'repair' => ['labor', 'part', 'customer_part'],
            default => ['discount'],
        };
        abort_unless(in_array($type, $allowed, true), 422, 'That line does not belong in this section.');

        return $section;
    }

    private function assertLineReady(array $data, $typeMeta): void
    {
        $kind = BusinessTypes::billItemKind($data['type']);
        $allowQty = (bool) ($typeMeta[$data['type']]['allow_qty'] ?? false)
            || $kind === 'stock'
            || $data['type'] === 'service_addon'
            || $data['type'] === 'labor';

        if ($data['type'] === 'customer_part') {
            if (blank($data['description'] ?? null)) {
                throw ValidationException::withMessages(['description' => ['Describe the part received from the customer.']]);
            }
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
        }

        if ($kind !== 'stock' && (! array_key_exists('unit_price', $data) || $data['unit_price'] === null || $data['unit_price'] === '') && $data['type'] !== 'customer_part') {
            if (empty($data['part_id']) && empty($data['labor_item_id'])) {
                throw ValidationException::withMessages(['unit_price' => ['The cost field is required.']]);
            }
        }

        $quantity = (float) ($data['quantity'] ?? 1);
        if (! $allowQty) {
            $quantity = 1;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function lineDiscountAmount(array $data, Request $request, float $gross): float
    {
        if (! isset($data['line_discount']) || $data['line_discount'] === null || $data['line_discount'] === '') {
            return 0.0;
        }
        if (in_array($data['type'] ?? '', ['discount', 'customer_part', 'advance'], true)) {
            abort(422, 'This line cannot take a discount.');
        }
        abort_unless($request->user()?->canAccessFeature('line_discounts'), 403, 'Line discounts are not enabled for this account.');

        return $this->cappedDiscount($gross, (float) $data['line_discount']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function lineExtraAmount(array $data, Request $request): float
    {
        if (! isset($data['line_extra']) || $data['line_extra'] === null || $data['line_extra'] === '') {
            return 0.0;
        }
        $this->assertCanUseLineExtra($request, null, (string) ($data['type'] ?? ''));

        return round(max(0, (float) $data['line_extra']), 2);
    }

    private function assertCanUseLineExtra(Request $request, ?BillItem $item = null, ?string $type = null): void
    {
        $shopType = BusinessTypes::normalizeLegacy((string) ($request->user()?->tenant?->business_type ?? ''));
        abort_unless($shopType === BusinessTypes::CCTV, 403, 'Line extra is only for CCTV shops.');
        abort_unless($request->user()?->canAccessFeature('line_extra'), 403, 'Line extra is not enabled for this account.');
        $lineType = $type ?? (string) ($item?->type ?? '');
        abort_if(in_array($lineType, ['discount', 'customer_part', 'advance'], true), 422, 'This line cannot take extra.');
    }

    /**
     * @return array{quantity: float, unit_price: float, line_vat: float, line_discount: float, line_extra: float, line_total: float}
     */
    private function pricedLine(BillItem $item, float $quantity, float $unitPrice, ?float $lineDiscount = null, ?float $lineVat = null, ?float $lineExtra = null): array
    {
        $gross = round($unitPrice * $quantity, 2);
        $percent = (float) ($item->discount_percent ?? 0);
        if ($percent > 0) {
            $gross = round($gross * (1 - ($percent / 100)), 2);
        }
        $vatAmount = $this->cappedDiscount($gross, $lineVat ?? (float) ($item->line_vat ?? 0), 'VAT');
        $net = round($gross - $vatAmount, 2);
        $discount = $this->cappedDiscount($net, $lineDiscount ?? (float) $item->line_discount);
        $extra = round(max(0, $lineExtra ?? (float) ($item->line_extra ?? 0)), 2);

        return [
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'line_vat' => $vatAmount,
            'line_discount' => $discount,
            'line_extra' => $extra,
            'line_total' => round($net - $discount + $extra, 2),
        ];
    }

    private function isVatOnlyUpdate(Request $request): bool
    {
        return $request->exists('line_vat')
            && ! $request->exists('quantity')
            && ! $request->exists('unit_price')
            && ! $request->exists('line_discount')
            && ! $request->exists('line_extra')
            && ! $request->exists('employee_id')
            && ! $request->exists('is_free')
            && ! $request->exists('shop_use');
    }

    private function saveLineVat(Request $request, Bill $bill, BillItem $item, BillCalculator $calculator): JsonResponse
    {
        abort_unless($request->user()?->canAccessFeature('line_vat'), 403, 'Line VAT is not enabled for this account.');
        abort_if(in_array($item->type, ['discount', 'customer_part', 'advance'], true) || $item->shop_use, 422, 'This line cannot take VAT.');

        $data = $request->validate([
            'line_vat' => ['required', 'numeric', 'min:0'],
        ]);

        DB::transaction(function () use ($data, $bill, $item, $calculator) {
            $item->update($this->pricedLine(
                $item,
                (float) $item->quantity,
                (float) $item->unit_price,
                null,
                (float) $data['line_vat'],
            ));
            $calculator->recalculate($bill);
        });

        return response()->json([
            'item' => $item->fresh(),
            'bill' => $bill->fresh()->load(['customer', 'vehicle', 'items.part', 'payments', 'employees:id,name,position,commission_percent']),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function lineVatAmount(array $data, Request $request, float $gross): float
    {
        if (! isset($data['line_vat']) || $data['line_vat'] === null || $data['line_vat'] === '') {
            return 0.0;
        }
        if (in_array($data['type'] ?? '', ['discount', 'customer_part', 'advance'], true)) {
            abort(422, 'This line cannot take VAT.');
        }
        abort_unless($request->user()?->canAccessFeature('line_vat'), 403, 'Line VAT is not enabled for this account.');

        return $this->cappedDiscount($gross, (float) $data['line_vat'], 'VAT');
    }

    private function maxOweInDiscount(Bill $bill): float
    {
        $rate = ((float) $bill->vat_rate + (float) $bill->sscl_rate) / 100;
        $balance = (float) $bill->balance_due;
        if ($rate <= 0) {
            return round($balance, 2);
        }

        return round($balance / (1 + $rate), 2);
    }

    private function cappedDiscount(float $gross, float $discount, string $label = 'Discount'): float
    {
        if ($discount < 0) {
            abort(422, $label.' cannot be negative.');
        }
        if ($discount - $gross > 0.009) {
            abort(422, $label.' cannot be more than the line.');
        }

        return round($discount, 2);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createLine(Bill $bill, array $data, Request $request, ?object $stock = null): BillItem
    {
        if ($data['type'] === 'customer_part') {
            $data['unit_price'] = 0;
            $data['part_id'] = null;
            $data['purchase_unit_cost'] = null;
        } elseif ($data['type'] !== 'part') {
            $data['purchase_unit_cost'] = null;
        }

        $kind = BusinessTypes::billItemKind($data['type']);
        $typeMeta = collect(BusinessTypes::billItemTypes(
            (string) ($request->user()->tenant?->business_type ?? BusinessTypes::GARAGE)
        ))->keyBy('value');
        $allowQty = (bool) ($typeMeta[$data['type']]['allow_qty'] ?? false)
            || $kind === 'stock'
            || $data['type'] === 'service_addon'
            || $data['type'] === 'labor';

        $quantity = (float) ($data['quantity'] ?? 1);
        if (! $allowQty) {
            $quantity = 1;
        }

        $part = null;
        if (! empty($data['part_id'])) {
            $partId = (int) $data['part_id'];
            $part = $stock?->parts?->get($partId) ?? Part::lockForUpdate()->findOrFail($partId);
        }
        $serials = $data['serials'] ?? [];
        $needsSerial = $part && (
            ($stock !== null && array_key_exists($part->id, $stock->required))
                ? (bool) $stock->required[$part->id]
                : PartSerials::requiredFor($part)
        );
        if ($part && ($needsSerial || $serials !== [])) {
            if ($serials === []) {
                throw ValidationException::withMessages([
                    'serials' => ['This item is sold by IMEI / serial. Scan or enter each unit.'],
                ]);
            }
            $quantity = count($serials);
            $data['description'] = trim(($data['description'] ?? $part->name).' · '.implode(', ', $serials));
        }
        if ($part) {
            $available = $stock !== null && array_key_exists($part->id, $stock->qty)
                ? (float) $stock->qty[$part->id]
                : BranchInventory::partQty($part->id, $bill->branch_id);
            $wholesale = BusinessTypes::normalizeLegacy((string) ($request->user()?->tenant?->business_type ?? '')) === BusinessTypes::WHOLESALE;
            if (! $wholesale && $available < $quantity) {
                throw ValidationException::withMessages(['quantity' => ['Insufficient stock for this part at this shop.']]);
            }
        }

        $businessType = $request->user()?->tenant?->business_type;
        if ($part && ($quantityError = StockUnit::quantityError($part->stock_unit, $quantity, $businessType))) {
            throw ValidationException::withMessages(['quantity' => [$quantityError]]);
        }

        $explicitPrice = array_key_exists('unit_price', $data) && $data['unit_price'] !== null && $data['unit_price'] !== '';
        if ($data['type'] === 'customer_part') {
            $layers = [['quantity' => $quantity, 'unit_price' => 0.0]];
        } elseif ($part && ! $explicitPrice && $serials === []) {
            $layers = $part->salePriceLayers($quantity);
        } else {
            $layers = [[
                'quantity' => $quantity,
                'unit_price' => (float) ($explicitPrice ? $data['unit_price'] : ($part?->price ?? 0)),
            ]];
        }

        $discountPercent = null;
        if ($kind === 'stock' && isset($data['discount_percent']) && $data['discount_percent'] !== null && $data['discount_percent'] !== '') {
            $discountPercent = max(0, min(100, (float) $data['discount_percent']));
        }

        $purchaseUnitCost = $part
            ? (float) $part->cost_price
            : (isset($data['purchase_unit_cost']) && $data['purchase_unit_cost'] !== null
                ? (float) $data['purchase_unit_cost']
                : null);

        $expense = null;
        if ($data['type'] === 'part' && ! $part && $purchaseUnitCost !== null && $purchaseUnitCost > 0 && $quantity > 0) {
            $expense = Expense::create([
                'category' => 'inventory',
                'description' => 'Outside part: '.($data['description'] ?? 'Bought outside').' × '.(int) $quantity,
                'amount' => round($purchaseUnitCost * $quantity, 2),
                'expense_date' => now()->toDateString(),
                'payment_status' => Expense::STATUS_PAID,
                'settled_at' => now(),
                'created_by' => $request->user()->id,
            ]);
        }

        $warranty = $request->user()->canAccessFeature('warranties')
            ? WarrantyPeriod::resolve(
                $data['warranty_starts_on'] ?? null,
                $data['warranty_months'] ?? null,
                $data['warranty_until'] ?? null,
                $bill->admission_date,
            )
            : ['warranty_months' => null, 'warranty_starts_on' => null, 'warranty_until' => null];

        $item = null;
        foreach ($layers as $layer) {
            $layerQty = (float) $layer['quantity'];
            $unitPrice = round((float) $layer['unit_price'], 2);
            $lineTotal = round($unitPrice * $layerQty, 2);
            if ($discountPercent !== null && $discountPercent > 0) {
                $lineTotal = round($lineTotal * (1 - ($discountPercent / 100)), 2);
            }
            $shopUse = filter_var($data['shop_use'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $vatAmount = $shopUse ? 0.0 : $this->lineVatAmount($data, $request, $lineTotal);
            $lineTotal = round($lineTotal - $vatAmount, 2);
            $lineDiscount = $shopUse ? 0.0 : $this->lineDiscountAmount($data, $request, $lineTotal);
            $lineTotal = round($lineTotal - $lineDiscount, 2);
            $lineExtra = $shopUse ? 0.0 : $this->lineExtraAmount($data, $request);
            $lineTotal = round($lineTotal + $lineExtra, 2);
            $created = $bill->items()->create([
                'part_id' => $part?->id,
                'service_addon_id' => $data['service_addon_id'] ?? null,
                'labor_item_id' => $data['labor_item_id'] ?? null,
                'panel_group_id' => $data['panel_group_id'] ?? null,
                'panel_name' => $data['panel_name'] ?? null,
                'type' => $data['type'],
                'section' => $data['section'] ?? null,
                'employee_id' => $data['employee_id'] ?? null,
                'description' => $data['description'] ?? $part?->name ?? BusinessTypes::billItemLabel($data['type']),
                'included_services' => $data['included_services'] ?? null,
                'quantity' => $layerQty,
                'unit_price' => $unitPrice,
                'discount_percent' => $shopUse ? null : $discountPercent,
                'line_vat' => $vatAmount,
                'line_discount' => $lineDiscount,
                'line_extra' => $lineExtra,
                'purchase_unit_cost' => $purchaseUnitCost,
                'purchase_expense_id' => $expense?->id,
                'line_total' => $lineTotal,
                'shop_use' => $shopUse,
                ...$warranty,
            ]);
            $item ??= $created;
        }
        if (! $bill->isQuotation()) {
            $wholesale = BusinessTypes::normalizeLegacy((string) (request()->user()?->tenant?->business_type ?? '')) === BusinessTypes::WHOLESALE;
            $part?->takeStock((float) $quantity, $bill->branch_id, $wholesale);
        }
        if ($stock !== null && $part) {
            $stock->qty[$part->id] = (float) ($stock->qty[$part->id] ?? 0) - (float) $quantity;
        }
        if ($part && $serials !== [] && $item) {
            PartSerials::sell($part, $serials, $item);
        }

        if (! $item) {
            throw ValidationException::withMessages(['quantity' => ['Enter a quantity to sell.']]);
        }

        return $item;
    }
}
