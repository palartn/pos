<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductStock;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;

class ProductWarehouseService
{
    /**
     * ينقل ارتباط الصنف إلى مخزن آخر (المخزن الذي يُباع منه).
     * إن طُلب نقل الرصيد يُحوَّل رصيده في مخزنه القديم إلى الجديد بحركات تحويل موثّقة.
     * يرجع الكمية التي نُقلت.
     */
    public function move(Product $product, Warehouse $to, bool $withStock = true): float
    {
        return DB::transaction(function () use ($product, $to, $withStock) {
            $p = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            $from = $p->warehouse_id ? (int) $p->warehouse_id : null;

            if ($from === (int) $to->id) {
                return 0.0;
            }

            $moved = 0.0;

            if ($withStock && $from) {
                $qty = (float) ProductStock::where('product_id', $p->id)->where('warehouse_id', $from)->value('quantity');

                if ($qty > 0) {
                    app(StockService::class)->transfer($p->id, $from, $to->id, $qty, 'نقل الصنف إلى ' . $to->name);
                    $moved = $qty;
                }
            }

            $p->update(['warehouse_id' => $to->id]);

            return $moved;
        });
    }
}
