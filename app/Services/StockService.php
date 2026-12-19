<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductStock;
use App\Models\StockMovement;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class StockService
{
    public const TYPES = [
        'opening' => 'رصيد افتتاحي / إدخال',
        'purchase' => 'شراء',
        'sale' => 'بيع',
        'sale_return' => 'مرتجع بيع',
        'purchase_return' => 'مرتجع شراء',
        'transfer_in' => 'تحويل وارد',
        'transfer_out' => 'تحويل صادر',
        'adjustment' => 'تسوية / جرد',
    ];

    /** تغيير رصيد صنف في مخزن (الكمية موجبة للزيادة وسالبة للنقصان) */
    public function adjust(
        int $productId,
        int $warehouseId,
        float $qty,
        string $type,
        ?string $reference = null,
        ?string $notes = null,
    ): StockMovement {
        return DB::transaction(function () use ($productId, $warehouseId, $qty, $type, $reference, $notes) {
            ProductStock::firstOrCreate(
                ['product_id' => $productId, 'warehouse_id' => $warehouseId],
                ['quantity' => 0]
            );

            $stock = ProductStock::where('product_id', $productId)
                ->where('warehouse_id', $warehouseId)
                ->lockForUpdate()
                ->first();

            $new = round((float) $stock->quantity + $qty, 3);

            if ($new < 0) {
                $name = Product::whereKey($productId)->value('name');
                $have = rtrim(rtrim(number_format((float) $stock->quantity, 3, '.', ''), '0'), '.');

                $where = Warehouse::whereKey($warehouseId)->value('name');

                throw new RuntimeException("الكمية غير كافية للصنف: {$name} في {$where} (المتوفر {$have})");
            }

            $stock->update(['quantity' => $new]);
            Product::whereKey($productId)->increment('stock', $qty);

            return StockMovement::create([
                'product_id' => $productId,
                'warehouse_id' => $warehouseId,
                'type' => $type,
                'quantity' => $qty,
                'balance_after' => $new,
                'reference' => $reference,
                'notes' => $notes,
                'user_id' => auth()->id(),
            ]);
        });
    }

    /** رصيد صنف في مخزن */
    public function available(int $productId, int $warehouseId): float
    {
        return (float) ProductStock::where('product_id', $productId)->where('warehouse_id', $warehouseId)->value('quantity');
    }

    /**
     * يخصم الكمية من مخزن الصنف، وإن لم تكفِ يُكمل الباقي من مخزن التغذية (إن وُجد وكفى).
     * يرجع الكميتين المسحوبتين ['home' => .., 'feeder' => ..]، ويرمي استثناءً إن لم يكفِ الرصيد الكلي.
     *
     * @return array{home: float, feeder: float}
     */
    public function deductWithFeeder(
        Product $product,
        float $qty,
        int $homeId,
        ?int $feederId,
        string $type,
        ?string $reference = null,
    ): array {
        $homeQty = max(0.0, $this->available($product->id, $homeId));
        $fromHome = round(min($qty, $homeQty), 3);
        $rest = round($qty - $fromHome, 3);

        if ($rest <= 0) {
            $this->adjust($product->id, $homeId, -$qty, $type, $reference);

            return ['home' => $qty, 'feeder' => 0.0];
        }

        if (! $feederId || $feederId === $homeId) {
            $this->adjust($product->id, $homeId, -$qty, $type, $reference);   // يرمي: الكمية غير كافية في مخزن الصنف

            return ['home' => $qty, 'feeder' => 0.0];
        }

        $feederQty = max(0.0, $this->available($product->id, $feederId));

        if ($feederQty + 0.0005 < $rest) {
            $fmt = fn (float $v) => rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.') ?: '0';

            throw new RuntimeException(
                "الكمية غير كافية للصنف: {$product->name}. المتوفر في " . Warehouse::whereKey($homeId)->value('name') . ': ' . $fmt($homeQty)
                . '، وفي مخزن التغذية ' . Warehouse::whereKey($feederId)->value('name') . ': ' . $fmt($feederQty)
            );
        }

        if ($fromHome > 0) {
            $this->adjust($product->id, $homeId, -$fromHome, $type, $reference);
        }

        $this->adjust($product->id, $feederId, -$rest, $type, $reference, 'سحب تلقائي من مخزن التغذية');

        return ['home' => $fromHome, 'feeder' => $rest];
    }

    public function transfer(int $productId, int $fromId, int $toId, float $qty, ?string $notes = null): void
    {
        if ($fromId === $toId) {
            throw new RuntimeException('المخزن المصدر والوجهة متطابقان');
        }

        if ($qty <= 0) {
            throw new RuntimeException('الكمية يجب أن تكون أكبر من صفر');
        }

        DB::transaction(function () use ($productId, $fromId, $toId, $qty, $notes) {
            $this->adjust($productId, $fromId, -$qty, 'transfer_out', "إلى مخزن #{$toId}", $notes);
            $this->adjust($productId, $toId, $qty, 'transfer_in', "من مخزن #{$fromId}", $notes);
        });
    }
}
