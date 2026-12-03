<?php

namespace App\Http\Controllers;

use App\Models\ApplianceType;
use App\Models\Vehicle;
use App\Support\BusinessTypes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class VehicleController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json(Vehicle::with('customer')->withCount('bills')
            ->when($request->filled('asset_kind'), function ($query) use ($request) {
                $kind = $request->string('asset_kind')->toString();
                abort_unless(in_array($kind, ['vehicle', 'device', 'appliance', 'site'], true), 422, 'Unknown subject.');
                if ($kind === 'site') {
                    $type = BusinessTypes::normalizeLegacy((string) ($request->user()->tenant?->business_type ?? ''));
                    abort_unless($type === BusinessTypes::CCTV, 422, 'Site lookup is only for CCTV shops.');
                }
                $query->where('asset_kind', $kind);
            })
            ->when($request->filled('search'), fn ($query) => $query->where(fn ($nested) => $nested
                ->where('number_plate', 'like', '%'.$request->string('search').'%')
                ->orWhere('chassis_number', 'like', '%'.$request->string('search').'%')))
            ->latest()->paginate($request->integer('per_page', 20)));
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json(Vehicle::create($this->validated($request)), 201);
    }

    public function show(Vehicle $vehicle): JsonResponse
    {
        return response()->json($vehicle->load(['customer', 'bills']));
    }

    public function update(Request $request, Vehicle $vehicle): JsonResponse
    {
        $vehicle->update($this->validated($request, $vehicle));
        return response()->json($vehicle->refresh());
    }

    public function destroy(Vehicle $vehicle): JsonResponse
    {
        $vehicle->delete();
        return response()->json(null, 204);
    }

    private function validated(Request $request, ?Vehicle $vehicle = null): array
    {
        $data = $request->validate([
            'customer_id' => [$vehicle ? 'sometimes' : 'required', Rule::exists('customers', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'number_plate' => [$vehicle ? 'sometimes' : 'required', 'string', 'max:30'],
            'chassis_number' => ['nullable', 'string', 'max:100', Rule::unique('vehicles')->where('tenant_id', $request->user()->tenant_id)->ignore($vehicle)],
            'make' => ['nullable', 'string', 'max:100'],
            'model' => ['nullable', 'string', 'max:100'],
            'year' => ['nullable', 'integer', 'between:1900,'.(now()->year + 1)],
            'asset_kind' => ['nullable', Rule::in(['vehicle', 'device', 'appliance', 'site'])],
            'appliance_type' => ['nullable', 'string', 'max:40'],
            'site_type' => ['nullable', Rule::in(['home', 'commercial'])],
            'imei' => ['nullable', 'string', 'max:40'],
            'tyre_size' => ['nullable', 'string', 'max:40'],
            'axle' => ['nullable', 'string', 'max:40'],
            'fault_description' => ['nullable', 'string', 'max:255'],
        ]);

        if (array_key_exists('chassis_number', $data) && ($data['chassis_number'] === null || trim((string) $data['chassis_number']) === '')) {
            $data['chassis_number'] = null;
        } elseif (! empty($data['chassis_number'])) {
            $data['chassis_number'] = strtoupper(trim($data['chassis_number']));
        }

        if (! empty($data['number_plate'])) {
            $data['number_plate'] = strtoupper(trim($data['number_plate']));
        }

        if (($data['asset_kind'] ?? null) === 'appliance') {
            $type = BusinessTypes::normalizeLegacy((string) ($request->user()->tenant?->business_type ?? ''));
            if ($type !== BusinessTypes::AC_SERVICE) {
                throw ValidationException::withMessages([
                    'asset_kind' => ['Appliance admissions are only for A/C repair shops.'],
                ]);
            }
            if (! empty($data['appliance_type'])) {
                ApplianceType::assertAllowed((int) $request->user()->tenant_id, $data['appliance_type']);
            }
        }

        if (($data['asset_kind'] ?? null) === 'site') {
            $type = BusinessTypes::normalizeLegacy((string) ($request->user()->tenant?->business_type ?? ''));
            if ($type !== BusinessTypes::CCTV) {
                throw ValidationException::withMessages([
                    'asset_kind' => ['Site jobs are only for CCTV shops.'],
                ]);
            }
            if (empty($data['site_type'])) {
                throw ValidationException::withMessages([
                    'site_type' => ['Choose home or commercial.'],
                ]);
            }
        }

        return $data;
    }
}
