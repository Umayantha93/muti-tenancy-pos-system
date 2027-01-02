<?php

namespace App\Http\Controllers;

use App\Models\Bill;
use App\Models\BillItem;
use App\Models\BillPhoto;
use App\Models\BillVideo;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\DeliveryLorry;
use App\Models\DeliveryMonthBill;
use App\Support\BusinessTypes;
use App\Support\DeliveryMonthSheet;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BillShareController extends Controller
{
    public function show(string $token): JsonResponse
    {
        $bill = $this->resolveBill($token, [
            'customer' => fn ($query) => $query->withoutGlobalScopes()->select(['id', 'name', 'phone', 'address', 'area', 'code']),
            'salesRef' => fn ($query) => $query->withoutGlobalScopes()->select(['id', 'name', 'phone']),
            'vehicle' => fn ($query) => $query->withoutGlobalScopes()->select(['id', 'tenant_id', 'number_plate', 'make', 'model', 'chassis_number', 'imei', 'tyre_size', 'axle', 'fault_description', 'asset_kind', 'appliance_type']),
            'items' => fn ($query) => $query->withoutGlobalScopes()->select([
                'id', 'bill_id', 'type', 'description', 'included_services', 'quantity', 'unit_price', 'line_discount', 'line_extra', 'line_total', 'is_free', 'shop_use',
                'panel_group_id', 'panel_name', 'employee_id', 'warranty_months', 'warranty_starts_on', 'warranty_until',
            ]),
            'payments' => fn ($query) => $query->withoutGlobalScopes()->select(['id', 'bill_id', 'amount', 'method', 'paid_at']),
            'photos' => fn ($query) => $query->withoutGlobalScopes()->where(function ($photos) {
                $photos->where('kind', BillPhoto::KIND_JOB)->orWhereNull('kind');
            })->latest(),
            'videos' => fn ($query) => $query->withoutGlobalScopes()->latest(),
            'tenant:id,business_name,business_type,logo,address,tin,contact_email,contact_phone,contact_phones,owner_name,owner_email,owner_phone,owner_phones,advance_payment_percent,bank_name,bank_branch,bank_account_name,bank_account_number,show_bill_signatures,show_advance_payment,show_bank_details',
            'branch:id,name,address,phone,code',
        ]);

        $bill->tenant?->setAppends(['logo_url']);
        $bill->vehicle?->makeHidden(['tenant_id']);
        $isPaint = BusinessTypes::usesPaintWorkspace((string) $bill->tenant?->business_type, $bill->job_kind);
        $isGarage = (string) $bill->tenant?->business_type === BusinessTypes::GARAGE;
        if ($isGarage && ! $bill->isClosed()) {
            app(\App\Services\BillCalculator::class)->recalculate($bill);
        }
        $repairNote = $isGarage && $bill->isRepairNote();
        $showTechnicians = $this->tenantFeatureEnabled((int) $bill->tenant_id, 'show_bill_technicians');
        $showSignatures = $this->tenantFeatureEnabled((int) $bill->tenant_id, 'bill_signatures')
            && (bool) $bill->tenant?->show_bill_signatures;
        $showAdvance = $this->tenantFeatureEnabled((int) $bill->tenant_id, 'advance_payment')
            && (bool) $bill->tenant?->show_advance_payment;
        $showBank = $this->tenantFeatureEnabled((int) $bill->tenant_id, 'bank_details')
            && (bool) $bill->tenant?->show_bank_details;
        if ($bill->tenant && ! $showAdvance) {
            $bill->tenant->advance_payment_percent = null;
        }
        if ($bill->tenant && ! $showBank) {
            $bill->tenant->bank_name = null;
            $bill->tenant->bank_branch = null;
            $bill->tenant->bank_account_name = null;
            $bill->tenant->bank_account_number = null;
        }
        if ($showTechnicians) {
            $bill->load(['items.employee' => fn ($query) => $query->withoutGlobalScopes()->select(['id', 'name'])]);
        }

        $deliverySheet = null;
        if ((string) $bill->tenant?->business_type === BusinessTypes::DELIVERY
            && $bill->source_type === DeliveryMonthBill::class) {
            $monthBill = DeliveryMonthBill::withoutGlobalScopes()->find($bill->source_id);
            $customer = $monthBill
                ? Customer::withoutGlobalScopes()->find($monthBill->customer_id)
                : null;
            if ($monthBill && $customer) {
                $deliverySheet = DeliveryMonthSheet::forCustomer(
                    $customer,
                    (int) $monthBill->year,
                    (int) $monthBill->month,
                    true,
                    $monthBill->delivery_lorry_id ? (int) $monthBill->delivery_lorry_id : null
                );
                $lorry = $monthBill->delivery_lorry_id
                    ? DeliveryLorry::withoutGlobalScopes()->find($monthBill->delivery_lorry_id)
                    : null;
                $vehicle = collect($deliverySheet['vehicles'])->first();
                $deliverySheet['header'] = DeliveryMonthSheet::header(
                    $bill->tenant,
                    $customer,
                    (int) $monthBill->year,
                    (int) $monthBill->month,
                    $lorry,
                    $bill->bill_number,
                    $vehicle['drivers'] ?? [],
                );
            }
        }

        return response()->json([
            'bill_number' => $bill->bill_number,
            'delivery_sheet' => $deliverySheet,
            'admission_date' => $bill->admission_date?->format('Y-m-d'),
            'quotation_date' => $bill->quotation_date?->format('Y-m-d'),
            'delivery_date' => $bill->delivery_date?->format('Y-m-d'),
            'sales_ref' => $bill->salesRef,
            'customer_outstanding' => $this->customerOutstanding($bill),
            'status' => $bill->status,
            'is_free' => (bool) $bill->is_free,
            'is_comeback' => (bool) $bill->is_comeback,
            'free_reason' => $bill->is_free ? $bill->free_reason : null,
            'hide_amounts' => $repairNote,
            'subtotal' => $repairNote ? null : $bill->subtotal,
            'total_deductions' => $repairNote ? null : $bill->total_deductions,
            'vat_rate' => $repairNote ? null : $bill->vat_rate,
            'sscl_rate' => $repairNote ? null : $bill->sscl_rate,
            'vat_amount' => $repairNote ? null : $bill->vat_amount,
            'sscl_amount' => $repairNote ? null : $bill->sscl_amount,
            'amount_paid' => $repairNote ? null : $bill->amount_paid,
            'balance_due' => $repairNote ? null : $bill->balance_due,
            'customer_balance' => $repairNote ? null : $bill->customer_balance,
            'driver_name' => $bill->driver_name,
            'driver_phone' => $bill->driver_phone,
            'mileage' => $bill->mileage,
            'next_service_mileage' => $bill->next_service_mileage,
            'warranty_months' => $bill->warranty_months,
            'warranty_starts_on' => $bill->warranty_starts_on?->toDateString(),
            'warranty_until' => $bill->warranty_until?->toDateString(),
            'additional_note' => $isGarage ? $bill->internal_notes : null,
            'additional_note_color' => $isGarage ? $bill->additional_note_color : null,
            'customer' => $bill->customer,
            'vehicle' => $bill->vehicle,
            'items' => $isPaint
                ? $this->paintCustomerItems($bill->items, $repairNote, $showTechnicians)
                : $bill->items
                    ->reject(fn ($item) => (bool) $item->shop_use)
                    ->map(fn ($item) => $this->shareItem($item, $item->type === 'labor', $repairNote, $showTechnicians))
                    ->values(),
            'payments' => $repairNote ? [] : $bill->payments,
            'photos' => $bill->photos->map(fn (BillPhoto $photo) => [
                'id' => $photo->id,
                'original_name' => $photo->original_name,
                'size_bytes' => $photo->size_bytes,
            ])->values(),
            'videos' => $bill->videos->map(fn (BillVideo $video) => [
                'id' => $video->id,
                'original_name' => $video->original_name,
                'duration_seconds' => $video->duration_seconds,
                'size_bytes' => $video->size_bytes,
            ])->values(),
            'tenant' => $bill->tenant,
            'show_bill_signatures' => $showSignatures,
            'show_advance_payment' => $showAdvance,
            'show_bank_details' => $showBank,
            'branch' => $bill->branch,
            'show_shop' => Branch::withoutGlobalScopes()
                ->where('tenant_id', $bill->tenant_id)
                ->where('status', 'active')
                ->count() > 1,
        ]);
    }

    public function photo(string $token, BillPhoto $photo): StreamedResponse
    {
        $bill = $this->resolveBill($token);
        abort_unless($photo->bill_id === $bill->id, 404);
        abort_unless(Storage::disk('local')->exists($photo->path), 404);

        return Storage::disk('local')->response($photo->path, $photo->original_name ?: 'job-photo.jpg', [
            'Content-Type' => 'image/jpeg',
        ]);
    }

    public function video(string $token, BillVideo $video): StreamedResponse
    {
        $bill = $this->resolveBill($token);
        abort_unless($video->bill_id === $bill->id, 404);
        abort_unless(Storage::disk('local')->exists($video->path), 404);

        return Storage::disk('local')->response($video->path, $video->original_name ?: 'job-video.mp4', [
            'Content-Type' => 'video/mp4',
        ]);
    }

    /**
     * @param  array<int|string, mixed>  $with
     */
    /**
     * @return list<array<string, mixed>>
     */
    private function customerOutstanding(Bill $bill): array
    {
        if (! $bill->customer_id) {
            return [];
        }

        return Bill::withoutGlobalScopes()
            ->where('customer_id', $bill->customer_id)
            ->where('balance_due', '>', 0)
            ->whereNotIn('status', ['quotation', 'rejected'])
            ->orderBy('admission_date')
            ->orderBy('id')
            ->get(['id', 'bill_number', 'admission_date', 'owe_in_due_date', 'subtotal', 'amount_paid', 'amount_returned', 'balance_due', 'status'])
            ->map(fn (Bill $row) => [
                'id' => $row->id,
                'bill_number' => $row->bill_number,
                'date' => $row->admission_date?->toDateString(),
                'due_date' => $row->owe_in_due_date?->toDateString(),
                'amount' => round((float) $row->subtotal, 2),
                'paid' => round((float) $row->amount_paid, 2),
                'returned' => round((float) $row->amount_returned, 2),
                'balance_due' => round((float) $row->balance_due, 2),
                'status' => $row->status,
            ])
            ->values()
            ->all();
    }

    private function resolveBill(string $token, array $with = []): Bill
    {
        $token = Bill::normalizeShareToken($token);
        abort_unless(strlen($token) >= 8, 404);

        return Bill::withoutGlobalScopes()
            ->where('share_token', $token)
            ->with($with)
            ->firstOrFail();
    }

    /**
     * @param  Collection<int, \App\Models\BillItem>  $items
     * @return list<array<string, mixed>>
     */
    private function paintCustomerItems(Collection $items, bool $hideAmounts = false, bool $showTechnicians = false): array
    {
        $seen = [];
        $rows = [];

        foreach ($items as $item) {
            if ($item->shop_use) {
                continue;
            }
            $groupId = $item->panel_group_id;
            if ($groupId) {
                if (isset($seen[$groupId])) {
                    continue;
                }
                $seen[$groupId] = true;
                $members = $items->where('panel_group_id', $groupId)->reject(fn ($line) => (bool) $line->shop_use);
                $first = $members->first();
                if (! $first) {
                    continue;
                }
                $total = round((float) $members->sum(fn ($line) => $line->is_free ? 0 : (float) $line->line_total), 2);
                $row = [
                    'id' => $first->id,
                    'bill_id' => $first->bill_id,
                    'type' => 'labor',
                    'description' => $first->panel_name ?: $first->description,
                    'included_services' => null,
                    'quantity' => null,
                    'unit_price' => null,
                    'line_total' => $hideAmounts ? null : number_format($total, 2, '.', ''),
                    'hide_hours' => true,
                    'hide_amounts' => $hideAmounts,
                ];
                $names = $showTechnicians
                    ? $members
                        ->filter(fn ($line) => in_array($line->type, BillItem::COMMISSION_TYPES, true))
                        ->map(fn ($line) => $line->employee?->name)
                        ->filter()
                        ->unique()
                        ->values()
                    : collect();
                if ($names->count() === 1) {
                    $row['technician_name'] = $names->first();
                }
                $rows[] = $row;

                continue;
            }

            $rows[] = $this->shareItem($item, $item->type === 'labor', $hideAmounts, $showTechnicians);
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function shareItem($item, bool $hideHours, bool $hideAmounts = false, bool $showTechnicians = false): array
    {
        $hideRate = $hideHours || $hideAmounts;
        $row = [
            'id' => $item->id,
            'bill_id' => $item->bill_id,
            'type' => $item->type,
            'description' => $item->description,
            'included_services' => $item->included_services,
            'quantity' => $hideHours ? null : $item->quantity,
            'unit_price' => $hideRate ? null : ($item->extraAmount() > 0 ? number_format($item->customerUnitPrice(), 2, '.', '') : $item->unit_price),
            'line_discount' => $hideAmounts ? null : $item->line_discount,
            'is_free' => (bool) $item->is_free,
            'line_total' => $hideAmounts ? null : ($item->is_free ? '0.00' : $item->line_total),
            'hide_hours' => $hideHours,
            'hide_amounts' => $hideAmounts,
            'warranty_months' => $item->warranty_months,
            'warranty_starts_on' => $item->warranty_starts_on
                ? \Illuminate\Support\Carbon::parse($item->warranty_starts_on)->toDateString()
                : null,
            'warranty_until' => $item->warranty_until
                ? \Illuminate\Support\Carbon::parse($item->warranty_until)->toDateString()
                : null,
        ];
        if ($showTechnicians && in_array($item->type, BillItem::COMMISSION_TYPES, true) && $item->employee?->name) {
            $row['technician_name'] = $item->employee->name;
        }

        return $row;
    }

    private function tenantFeatureEnabled(int $tenantId, string $key): bool
    {
        return DB::table('tenant_features')
            ->join('features', 'features.id', '=', 'tenant_features.feature_id')
            ->where('tenant_features.tenant_id', $tenantId)
            ->where('tenant_features.is_enabled', true)
            ->where('features.key', $key)
            ->exists();
    }
}
