<?php

namespace App\Http\Controllers;

use App\Models\DeliveryLorry;
use App\Models\DeliveryOrder;
use App\Models\DeliveryRateBand;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DeliveryYardController extends Controller
{
    public function lorries(Request $request): JsonResponse
    {
        $date = $request->date('on')?->toDateString() ?? now()->toDateString();
        $except = $request->integer('except') ?: null;
        $busy = $this->busyMap($date, $except);
        $lorries = DeliveryLorry::query()->orderBy('plate')->get();

        return response()->json([
            'data' => $lorries->map(fn (DeliveryLorry $lorry) => [
                'id' => $lorry->id,
                'plate' => $lorry->plate,
                'body' => $lorry->body,
                'trunk_ft' => $lorry->trunk_ft,
                'capacity_ton' => (float) $lorry->capacity_ton,
                'km_per_litre' => $lorry->km_per_litre !== null ? (float) $lorry->km_per_litre : null,
                'rate_per_km' => (float) $lorry->rate_per_km,
                'status' => $lorry->status,
                'revenue_license_on' => $lorry->revenue_license_on?->toDateString(),
                'insurance_on' => $lorry->insurance_on?->toDateString(),
                'notes' => $lorry->notes,
                'busy_order' => $busy[$lorry->id] ?? null,
            ])->values(),
        ]);
    }

    public function storeLorry(Request $request): JsonResponse
    {
        $lorry = DeliveryLorry::create($this->lorryData($request));

        return response()->json($lorry, 201);
    }

    public function updateLorry(Request $request, DeliveryLorry $lorry): JsonResponse
    {
        $lorry->update($this->lorryData($request, $lorry));

        return response()->json($lorry->refresh());
    }

    public function rates(): JsonResponse
    {
        DeliveryRateBand::seedDefaultsFor((int) auth()->user()->tenant_id);

        return response()->json([
            'data' => DeliveryRateBand::query()->orderBy('sort')->get(),
        ]);
    }

    public function updateRate(Request $request, DeliveryRateBand $band): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'min_km' => ['sometimes', 'integer', 'min:0'],
            'max_km' => ['sometimes', 'integer', 'min:0'],
            'rate_per_km' => ['sometimes', 'numeric', 'min:0'],
            'minimum_charge' => ['sometimes', 'numeric', 'min:0'],
        ]);
        $band->update($data);

        return response()->json($band->refresh());
    }

    /**
     * @return array<string, mixed>
     */
    private function lorryData(Request $request, ?DeliveryLorry $lorry = null): array
    {
        return $request->validate([
            'plate' => [
                $lorry ? 'sometimes' : 'required',
                'string',
                'max:40',
                Rule::unique('delivery_lorries', 'plate')->where('tenant_id', $request->user()->tenant_id)->ignore($lorry),
            ],
            'body' => [$lorry ? 'sometimes' : 'required', Rule::in(DeliveryLorry::BODIES)],
            'trunk_ft' => [$lorry ? 'sometimes' : 'required', 'nullable', Rule::in(DeliveryLorry::TRUNK_LENGTHS)],
            'capacity_ton' => ['nullable', 'numeric', 'min:0'],
            'km_per_litre' => ['nullable', 'numeric', 'min:0'],
            'rate_per_km' => ['nullable', 'numeric', 'min:0'],
            'status' => ['nullable', Rule::in(DeliveryLorry::STATUSES)],
            'revenue_license_on' => ['nullable', 'date'],
            'insurance_on' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
        ]);
    }

    /**
     * @return array<int, array{id: int, number: string}>
     */
    private function busyMap(string $date, ?int $exceptOrderId = null): array
    {
        $orders = DeliveryOrder::query()
            ->with('assignments:id,delivery_order_id,delivery_lorry_id')
            ->whereIn('status', DeliveryOrder::HOLDING)
            ->whereDate('scheduled_on', $date)
            ->when($exceptOrderId, fn ($query) => $query->where('id', '!=', $exceptOrderId))
            ->get();
        $map = [];
        foreach ($orders as $order) {
            foreach ($order->assignments as $assignment) {
                $map[$assignment->delivery_lorry_id] = ['id' => $order->id, 'number' => $order->number];
            }
        }

        return $map;
    }
}
