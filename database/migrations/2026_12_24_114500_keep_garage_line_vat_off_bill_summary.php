<?php

use App\Models\Bill;
use App\Models\Feature;
use App\Services\BillCalculator;
use App\Support\BusinessTypes;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        Feature::query()->where('key', 'line_vat')->update([
            'description' => 'A VAT amount on each bill line, between rate and discount. The amount is taken out of the rate. Garage bills keep that VAT on the line and do not add it to the bill summary. Owe-in bills can still set it. Off until super-admin enables it.',
        ]);

        $calculator = app(BillCalculator::class);

        Bill::withoutGlobalScopes()
            ->where('status', '!=', 'closed')
            ->whereHas('tenant', fn ($query) => $query->where('business_type', BusinessTypes::GARAGE))
            ->whereHas('items', fn ($query) => $query->withoutGlobalScopes()->where('line_vat', '>', 0))
            ->orderBy('id')
            ->each(fn (Bill $bill) => $calculator->recalculate($bill));
    }

    public function down(): void
    {
        Feature::query()->where('key', 'line_vat')->update([
            'description' => 'A VAT amount on each bill line, between rate and discount. The amount is taken out of the rate and added to the bill VAT total. Owe-in bills can still set it. Off until super-admin enables it.',
        ]);
    }
};
