<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'code', 'phone', 'address', 'sms_opt_in', 'is_vip', 'credit_limit', 'payment_terms_days', 'area', 'sales_ref_id', 'kyc'])]
class Customer extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return [
            'sms_opt_in' => 'boolean',
            'is_vip' => 'boolean',
            'credit_limit' => 'decimal:2',
            'payment_terms_days' => 'integer',
            'kyc' => 'array',
        ];
    }

    public function salesRef(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sales_ref_id');
    }

    public static function resolveFromIntake(?string $name, ?string $phone, ?string $address = null): self
    {
        $name = trim((string) $name) ?: 'Walk-in';
        $phone = trim((string) $phone) ?: null;
        $address = $address !== null && trim($address) !== '' ? trim($address) : null;

        if ($phone) {
            $customer = static::firstOrCreate(
                ['phone' => $phone],
                ['name' => $name, 'address' => $address],
            );
            $updates = [];
            if ($name !== 'Walk-in') {
                $updates['name'] = $name;
            }
            if ($address !== null) {
                $updates['address'] = $address;
            }
            if ($updates) {
                $customer->update($updates);
            }

            return $customer;
        }

        return static::create([
            'name' => $name,
            'phone' => null,
            'address' => $address,
        ]);
    }

    public function vehicles(): HasMany
    {
        return $this->hasMany(Vehicle::class);
    }

    public function bills(): HasMany
    {
        return $this->hasMany(Bill::class);
    }
}
