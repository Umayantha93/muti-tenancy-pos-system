<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Part;
use App\Models\Product;
use App\Support\BranchContext;
use Illuminate\Validation\ValidationException;

class BranchInventory
{
    public static bool $mutating = false;

    public static function partQty(int $partId, ?int $branchId = null): float
    {
        $branchId ??= BranchContext::id() ?? Branch::defaultIdFor(Part::withoutGlobalScopes()->find($partId)?->tenant_id);

        if (! $branchId) {
            return self::qty(Part::withoutGlobalScopes()->find($partId)?->getRawOriginal('stock_qty') ?? 0);
        }

        return self::qty(BranchStock::query()
            ->where('branch_id', $branchId)
            ->where('part_id', $partId)
            ->value('qty') ?? 0);
    }

    public static function productQty(int $productId, ?int $branchId = null): int
    {
        $branchId ??= BranchContext::id() ?? Branch::defaultIdFor(Product::withoutGlobalScopes()->find($productId)?->tenant_id);

        if (! $branchId) {
            return (int) (Product::withoutGlobalScopes()->find($productId)?->getRawOriginal('stock_qty') ?? 0);
        }

        return (int) (BranchStock::query()
            ->where('branch_id', $branchId)
            ->where('product_id', $productId)
            ->value('qty') ?? 0);
    }

    public static function takePart(Part $part, float|int $quantity, ?int $branchId = null, bool $allowShort = false): void
    {
        $quantity = self::qty($quantity);
        if ($quantity <= 0) {
            return;
        }
        $branchId ??= BranchContext::id() ?? Branch::defaultIdFor($part->tenant_id);
        abort_unless($branchId, 422, 'Select a shop before taking stock.');

        self::$mutating = true;
        try {
            $row = self::lockPartRow($part, $branchId);
            if (! $allowShort && self::qty($row->qty) + 0.0001 < $quantity) {
                throw ValidationException::withMessages(['quantity' => ['Insufficient stock for this part at this shop.']]);
            }
            $row->decrement('qty', $quantity);
            self::syncPartTotal($part);
            $part->refresh();
            $part->applyPendingPriceIfDue();
        } finally {
            self::$mutating = false;
        }
    }

    public static function returnPart(Part $part, float|int $quantity, ?int $branchId = null): void
    {
        $quantity = self::qty($quantity);
        if ($quantity <= 0) {
            return;
        }
        $branchId ??= BranchContext::id() ?? Branch::defaultIdFor($part->tenant_id);
        if (! $branchId) {
            $part->increment('stock_qty', $quantity);
            $part->refresh();

            return;
        }

        self::$mutating = true;
        try {
            $row = self::lockPartRow($part, $branchId);
            $row->increment('qty', $quantity);
            self::syncPartTotal($part);
            $part->refresh();
        } finally {
            self::$mutating = false;
        }
    }

    public static function addPart(Part $part, float|int $quantity, ?int $branchId = null): void
    {
        self::returnPart($part, $quantity, $branchId);
    }

    public static function takeProduct(Product $product, int $quantity, ?int $branchId = null): void
    {
        if ($quantity <= 0) {
            return;
        }
        $branchId ??= BranchContext::id() ?? Branch::defaultIdFor($product->tenant_id);
        abort_unless($branchId, 422, 'Select a shop before taking stock.');

        self::$mutating = true;
        try {
            $row = self::lockProductRow($product, $branchId);
            if ((int) $row->qty < $quantity) {
                throw ValidationException::withMessages(['quantity' => ["Insufficient stock for {$product->name} at this shop."]]);
            }
            $row->decrement('qty', $quantity);
            self::syncProductTotal($product);
            $product->refresh();
        } finally {
            self::$mutating = false;
        }
    }

    public static function returnProduct(Product $product, int $quantity, ?int $branchId = null): void
    {
        if ($quantity <= 0) {
            return;
        }
        $branchId ??= BranchContext::id() ?? Branch::defaultIdFor($product->tenant_id);
        if (! $branchId) {
            $product->increment('stock_qty', $quantity);
            $product->refresh();

            return;
        }

        self::$mutating = true;
        try {
            $row = self::lockProductRow($product, $branchId);
            $row->increment('qty', $quantity);
            self::syncProductTotal($product);
            $product->refresh();
        } finally {
            self::$mutating = false;
        }
    }

    public static function setPartQty(Part $part, float|int $quantity, ?int $branchId = null): void
    {
        $branchId ??= BranchContext::id() ?? Branch::defaultIdFor($part->tenant_id);
        if (! $branchId) {
            $part->update(['stock_qty' => self::qty($quantity)]);
            $part->applyPendingPriceIfDue();

            return;
        }

        self::$mutating = true;
        try {
            $row = self::lockPartRow($part, $branchId);
            $row->update(['qty' => self::qty($quantity)]);
            self::syncPartTotal($part);
            $part->refresh();
            $part->applyPendingPriceIfDue();
        } finally {
            self::$mutating = false;
        }
    }

    public static function setProductQty(Product $product, int $quantity, ?int $branchId = null): void
    {
        $branchId ??= BranchContext::id() ?? Branch::defaultIdFor($product->tenant_id);
        if (! $branchId) {
            $product->update(['stock_qty' => $quantity]);

            return;
        }

        self::$mutating = true;
        try {
            $row = self::lockProductRow($product, $branchId);
            $row->update(['qty' => $quantity]);
            self::syncProductTotal($product);
            $product->refresh();
        } finally {
            self::$mutating = false;
        }
    }

    public static function transferPart(Part $part, int $fromBranchId, int $toBranchId, float|int $quantity): void
    {
        $quantity = self::qty($quantity);
        abort_if($fromBranchId === $toBranchId, 422, 'Choose two different shops.');
        abort_if($quantity <= 0, 422, 'Transfer quantity must be greater than zero.');

        self::$mutating = true;
        try {
            $from = self::lockPartRow($part, $fromBranchId);
            if (self::qty($from->qty) + 0.0001 < $quantity) {
                throw ValidationException::withMessages(['quantity' => ['Not enough stock at the sending shop.']]);
            }
            $to = self::lockPartRow($part, $toBranchId);
            $from->decrement('qty', $quantity);
            $to->increment('qty', $quantity);
            self::syncPartTotal($part);
        } finally {
            self::$mutating = false;
        }
    }

    public static function dispatchPart(Part $part, int $fromBranchId, float|int $quantity): void
    {
        $quantity = self::qty($quantity);
        abort_if($quantity <= 0, 422, 'Transfer quantity must be greater than zero.');

        self::$mutating = true;
        try {
            $from = self::lockPartRow($part, $fromBranchId);
            if (self::qty($from->qty) + 0.0001 < $quantity) {
                throw ValidationException::withMessages(['quantity' => ['Not enough stock at the sending shop.']]);
            }
            $from->decrement('qty', $quantity);
            self::syncPartTotal($part);
        } finally {
            self::$mutating = false;
        }
    }

    public static function receivePart(Part $part, int $toBranchId, float|int $quantity): void
    {
        $quantity = self::qty($quantity);
        abort_if($quantity <= 0, 422, 'Transfer quantity must be greater than zero.');

        self::$mutating = true;
        try {
            $to = self::lockPartRow($part, $toBranchId);
            $to->increment('qty', $quantity);
            self::syncPartTotal($part);
        } finally {
            self::$mutating = false;
        }
    }

    public static function transferProduct(Product $product, int $fromBranchId, int $toBranchId, int $quantity): void
    {
        abort_if($fromBranchId === $toBranchId, 422, 'Choose two different shops.');
        abort_if($quantity <= 0, 422, 'Transfer quantity must be greater than zero.');

        self::$mutating = true;
        try {
            $from = self::lockProductRow($product, $fromBranchId);
            if ((int) $from->qty < $quantity) {
                throw ValidationException::withMessages(['quantity' => ['Not enough stock at the sending shop.']]);
            }
            $to = self::lockProductRow($product, $toBranchId);
            $from->decrement('qty', $quantity);
            $to->increment('qty', $quantity);
            self::syncProductTotal($product);
        } finally {
            self::$mutating = false;
        }
    }

    public static function dispatchProduct(Product $product, int $fromBranchId, int $quantity): void
    {
        abort_if($quantity <= 0, 422, 'Transfer quantity must be greater than zero.');

        self::$mutating = true;
        try {
            $from = self::lockProductRow($product, $fromBranchId);
            if ((int) $from->qty < $quantity) {
                throw ValidationException::withMessages(['quantity' => ['Not enough stock at the sending shop.']]);
            }
            $from->decrement('qty', $quantity);
            self::syncProductTotal($product);
        } finally {
            self::$mutating = false;
        }
    }

    public static function receiveProduct(Product $product, int $toBranchId, int $quantity): void
    {
        abort_if($quantity <= 0, 422, 'Transfer quantity must be greater than zero.');

        self::$mutating = true;
        try {
            $to = self::lockProductRow($product, $toBranchId);
            $to->increment('qty', $quantity);
            self::syncProductTotal($product);
        } finally {
            self::$mutating = false;
        }
    }

    public static function seedPart(Part $part, float|int $quantity, ?int $branchId = null): void
    {
        $branchId ??= BranchContext::id() ?? Branch::defaultIdFor($part->tenant_id);
        if (! $branchId || ! $part->tenant_id) {
            return;
        }

        self::$mutating = true;
        try {
            BranchStock::query()->firstOrCreate(
                ['branch_id' => $branchId, 'part_id' => $part->id],
                ['tenant_id' => $part->tenant_id, 'qty' => max(0, self::qty($quantity))],
            );
            self::syncPartTotal($part);
        } finally {
            self::$mutating = false;
        }
    }

    public static function seedProduct(Product $product, int $quantity, ?int $branchId = null): void
    {
        $branchId ??= BranchContext::id() ?? Branch::defaultIdFor($product->tenant_id);
        if (! $branchId || ! $product->tenant_id) {
            return;
        }

        self::$mutating = true;
        try {
            BranchStock::query()->firstOrCreate(
                ['branch_id' => $branchId, 'product_id' => $product->id],
                ['tenant_id' => $product->tenant_id, 'qty' => max(0, $quantity)],
            );
            self::syncProductTotal($product);
        } finally {
            self::$mutating = false;
        }
    }

    public static function overlayPart(Part $part): Part
    {
        self::overlayParts([$part]);

        return $part;
    }

    /**
     * @param  iterable<Part>  $parts
     */
    public static function overlayParts(iterable $parts): void
    {
        $parts = collect($parts);
        $branchId = BranchContext::id();
        if (! $branchId || $parts->isEmpty()) {
            return;
        }

        $qtys = BranchStock::query()
            ->where('branch_id', $branchId)
            ->whereIn('part_id', $parts->pluck('id')->all())
            ->pluck('qty', 'part_id');

        foreach ($parts as $part) {
            $part->setAttribute('stock_qty', self::qty($qtys[$part->id] ?? 0));
        }
    }

    public static function overlayProduct(Product $product): Product
    {
        self::overlayProducts([$product]);

        return $product;
    }

    /**
     * @param  iterable<Product>  $products
     */
    public static function overlayProducts(iterable $products): void
    {
        $products = collect($products);
        $branchId = BranchContext::id();
        if (! $branchId || $products->isEmpty()) {
            return;
        }

        $qtys = BranchStock::query()
            ->where('branch_id', $branchId)
            ->whereIn('product_id', $products->pluck('id')->all())
            ->pluck('qty', 'product_id');

        foreach ($products as $product) {
            $product->setAttribute('stock_qty', (int) ($qtys[$product->id] ?? 0));
        }
    }

    /**
     * @param  iterable<int>  $partIds
     * @return array<int, float>
     */
    public static function partQtys(iterable $partIds, ?int $branchId = null): array
    {
        $partIds = collect($partIds)->filter()->map(fn ($id) => (int) $id)->unique()->values();
        if ($partIds->isEmpty()) {
            return [];
        }

        $branchId ??= BranchContext::id();
        if (! $branchId) {
            $sample = Part::withoutGlobalScopes()->find($partIds->first());
            $branchId = Branch::defaultIdFor($sample?->tenant_id);
        }

        if (! $branchId) {
            return Part::withoutGlobalScopes()
                ->whereIn('id', $partIds->all())
                ->pluck('stock_qty', 'id')
                ->map(fn ($qty) => self::qty($qty))
                ->all();
        }

        $stored = BranchStock::query()
            ->where('branch_id', $branchId)
            ->whereIn('part_id', $partIds->all())
            ->pluck('qty', 'part_id');

        $qtys = [];
        foreach ($partIds as $partId) {
            $qtys[$partId] = self::qty($stored[$partId] ?? 0);
        }

        return $qtys;
    }

    private static function lockPartRow(Part $part, int $branchId): BranchStock
    {
        $row = BranchStock::query()
            ->where('branch_id', $branchId)
            ->where('part_id', $part->id)
            ->lockForUpdate()
            ->first();

        if ($row) {
            return $row;
        }

        return BranchStock::query()->create([
            'tenant_id' => $part->tenant_id,
            'branch_id' => $branchId,
            'part_id' => $part->id,
            'qty' => 0,
        ]);
    }

    private static function lockProductRow(Product $product, int $branchId): BranchStock
    {
        $row = BranchStock::query()
            ->where('branch_id', $branchId)
            ->where('product_id', $product->id)
            ->lockForUpdate()
            ->first();

        if ($row) {
            return $row;
        }

        return BranchStock::query()->create([
            'tenant_id' => $product->tenant_id,
            'branch_id' => $branchId,
            'product_id' => $product->id,
            'qty' => 0,
        ]);
    }

    private static function syncPartTotal(Part $part): void
    {
        $total = self::qty(BranchStock::query()->where('part_id', $part->id)->sum('qty'));
        Part::withoutGlobalScopes()->whereKey($part->id)->update(['stock_qty' => $total]);
    }

    private static function syncProductTotal(Product $product): void
    {
        $total = (int) BranchStock::query()->where('product_id', $product->id)->sum('qty');
        Product::withoutGlobalScopes()->whereKey($product->id)->update(['stock_qty' => $total]);
    }

    private static function qty(mixed $value): float
    {
        return round((float) $value, 3);
    }
}
