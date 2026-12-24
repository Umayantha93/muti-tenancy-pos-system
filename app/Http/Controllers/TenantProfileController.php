<?php

namespace App\Http\Controllers;

use App\Support\BusinessTypes;
use Illuminate\Validation\Rule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class TenantProfileController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json($request->user()->tenant);
    }

    public function update(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;
        abort_unless($tenant, 404);

        foreach (['advance_payment_percent', 'bank_name', 'bank_branch', 'bank_account_name', 'bank_account_number'] as $field) {
            if ($request->exists($field) && trim((string) $request->input($field)) === '') {
                $request->merge([$field => null]);
            }
        }

        $data = $request->validate([
            'business_name' => ['sometimes', 'string', 'max:255'],
            'owner_name' => ['sometimes', 'string', 'max:255'],
            'owner_phone' => ['sometimes', 'regex:/^[0-9+() -]{7,20}$/'],
            'owner_email' => ['sometimes', 'email'],
            'contact_email' => ['nullable', 'email'],
            'contact_phone' => ['nullable', 'regex:/^[0-9+() -]{7,20}$/'],
            'address' => ['nullable', 'string', 'max:255'],
            'logo' => ['nullable', 'image', 'max:5120'],
            'bill_prefix' => ['nullable', 'string', 'max:12'],
            'lock_bill_numbers' => ['sometimes', 'boolean'],
            'half_view' => ['sometimes', 'boolean'],
            'advance_payment_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'bank_name' => ['nullable', 'string', 'max:120'],
            'bank_branch' => ['nullable', 'string', 'max:120'],
            'bank_account_name' => ['nullable', 'string', 'max:160'],
            'bank_account_number' => ['nullable', 'string', 'max:40'],
            'show_bill_signatures' => ['sometimes', 'boolean'],
            'show_advance_payment' => ['sometimes', 'boolean'],
            'show_bank_details' => ['sometimes', 'boolean'],
        ]);

        $advanceFields = ['advance_payment_percent', 'show_advance_payment'];
        $bankFields = ['bank_name', 'bank_branch', 'bank_account_name', 'bank_account_number', 'show_bank_details'];
        if (collect($advanceFields)->contains(fn (string $key) => array_key_exists($key, $data))
            && ! $request->user()->canAccessFeature('advance_payment')) {
            throw ValidationException::withMessages([
                'advance_payment_percent' => 'Advance payment is not enabled for this shop.',
            ]);
        }
        if (collect($bankFields)->contains(fn (string $key) => array_key_exists($key, $data))
            && ! $request->user()->canAccessFeature('bank_details')) {
            throw ValidationException::withMessages([
                'bank_name' => 'Bank details are not enabled for this shop.',
            ]);
        }
        if (array_key_exists('show_bill_signatures', $data)
            && ! $request->user()->canAccessFeature('bill_signatures')) {
            throw ValidationException::withMessages([
                'show_bill_signatures' => 'Bill signatures are not enabled for this shop.',
            ]);
        }
        foreach (['show_bill_signatures', 'show_advance_payment', 'show_bank_details'] as $flag) {
            if (array_key_exists($flag, $data)) {
                $data[$flag] = $request->boolean($flag);
            }
        }
        foreach ([...$advanceFields, ...$bankFields] as $field) {
            if (array_key_exists($field, $data) && ($data[$field] === '' || $data[$field] === null)) {
                $data[$field] = null;
            }
        }

        if ($request->hasFile('logo')) {
            if ($tenant->logo) {
                Storage::disk('public')->delete($tenant->logo);
            }
            $data['logo'] = $request->file('logo')->store('tenants', 'public');
        }

        $lockRequested = $request->boolean('lock_bill_numbers');
        unset($data['lock_bill_numbers']);
        $type = BusinessTypes::normalizeLegacy((string) $tenant->business_type);
        $halfOn = array_key_exists('half_view', $data) ? (bool) $data['half_view'] : (bool) $tenant->half_view;

        if (array_key_exists('half_view', $data) && $type !== BusinessTypes::CLOTHING) {
            throw ValidationException::withMessages([
                'half_view' => 'Half is only for clothing shops.',
            ]);
        }

        if ($tenant->bill_number_locked_at) {
            unset($data['bill_prefix']);
        } elseif (array_key_exists('bill_prefix', $data)) {
            $normalized = strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string) $data['bill_prefix']) ?? '');
            $data['bill_prefix'] = $normalized !== '' ? substr($normalized, 0, 12) : null;
        }

        if ($type === BusinessTypes::CLOTHING && $halfOn && ($lockRequested || $this->billPrefixIsChanging($tenant, $data))) {
            throw ValidationException::withMessages([
                'bill_prefix' => 'Bill numbers stay as they are while Half is on. Turn Half off to change them.',
            ]);
        }

        if ($lockRequested) {
            if (! in_array($type, [BusinessTypes::GARAGE, BusinessTypes::PAINT, BusinessTypes::CLOTHING], true)) {
                throw ValidationException::withMessages([
                    'bill_prefix' => 'Short bill numbers are available for garage, paint, and clothing shops.',
                ]);
            }
            if ($tenant->bill_number_locked_at) {
                throw ValidationException::withMessages([
                    'bill_prefix' => 'Bill numbering is already locked. Ask super-admin to reset it.',
                ]);
            }
            $prefix = $data['bill_prefix'] ?? $tenant->normalizedBillPrefix();
            if (! $prefix) {
                throw ValidationException::withMessages([
                    'bill_prefix' => 'Enter a short prefix (letters and numbers) before locking.',
                ]);
            }
            $data['bill_prefix'] = $prefix;
            $data['bill_number_locked_at'] = now();
            if ((int) $tenant->bill_sequence < 0) {
                $data['bill_sequence'] = 0;
            }
        }

        $tenant->update($data);

        return response()->json($tenant->refresh());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function billPrefixIsChanging(\App\Models\Tenant $tenant, array $data): bool
    {
        if (! array_key_exists('bill_prefix', $data)) {
            return false;
        }

        return $data['bill_prefix'] !== $tenant->normalizedBillPrefix();
    }
}
