<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['key', 'name', 'min_km', 'max_km', 'rate_per_km', 'minimum_charge', 'sort'])]
class DeliveryRateBand extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return [
            'min_km' => 'integer',
            'max_km' => 'integer',
            'rate_per_km' => 'decimal:2',
            'minimum_charge' => 'decimal:2',
            'sort' => 'integer',
        ];
    }

    public static function seedDefaultsFor(int $tenantId): void
    {
        $bands = [
            ['key' => 'city', 'name' => 'City', 'min_km' => 0, 'max_km' => 20, 'rate_per_km' => 550, 'minimum_charge' => 4500, 'sort' => 1],
            ['key' => 'regional', 'name' => 'Regional', 'min_km' => 21, 'max_km' => 80, 'rate_per_km' => 380, 'minimum_charge' => 0, 'sort' => 2],
            ['key' => 'outstation', 'name' => 'Outstation', 'min_km' => 81, 'max_km' => 200, 'rate_per_km' => 420, 'minimum_charge' => 0, 'sort' => 3],
            ['key' => 'long_haul', 'name' => 'Long haul', 'min_km' => 201, 'max_km' => 600, 'rate_per_km' => 360, 'minimum_charge' => 0, 'sort' => 4],
        ];

        foreach ($bands as $band) {
            $exists = static::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('key', $band['key'])
                ->exists();
            if ($exists) {
                continue;
            }
            $row = new static;
            $row->forceFill($band);
            $row->tenant_id = $tenantId;
            $row->save();
        }
    }

    public function covers(float $km): bool
    {
        return $km >= $this->min_km && $km <= $this->max_km;
    }
}
