<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Support\BusinessTypes;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['tenant_id', 'user_id', 'name', 'phone', 'profit_percent', 'is_primary'])]
class TenantPartner extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return [
            'profit_percent' => 'decimal:2',
            'is_primary' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function ensurePrimary(Tenant $tenant, User $owner): void
    {
        if ($tenant->business_type !== BusinessTypes::WHOLESALE) {
            return;
        }
        if (static::withoutGlobalScopes()->where('tenant_id', $tenant->id)->exists()) {
            return;
        }

        static::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $owner->id,
            'name' => $owner->name,
            'phone' => $tenant->owner_phone,
            'profit_percent' => 100,
            'is_primary' => true,
        ]);
    }
}
