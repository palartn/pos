<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    protected $fillable = [
        'category_id', 'warehouse_id', 'feeder_warehouse_id', 'name', 'barcode', 'unit', 'sold_by_weight',
        'cost_price', 'retail_price', 'wholesale_price',
        'stock', 'min_stock', 'is_active',
    ];

    protected $casts = [
        'sold_by_weight' => 'boolean',
        'is_active' => 'boolean',
        'cost_price' => 'decimal:2',
        'retail_price' => 'decimal:2',
        'wholesale_price' => 'decimal:2',
        'stock' => 'decimal:3',
        'min_stock' => 'decimal:3',
    ];

    protected static function booted(): void
    {
        // كل صنف مرتبط بمخزن: الافتراضي إن لم يُحدَّد
        static::creating(function (Product $p) {
            if (! $p->warehouse_id) {
                $p->warehouse_id = Warehouse::defaultOrCreate()->id;
            }
        });
    }

    public function feederWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'feeder_warehouse_id');
    }

    /** مخزن التغذية الفعّال: المحدد للصنف، وإلا الخاص بتصنيفه (ويُتجاهل إن طابق مخزن الصنف) */
    public function feederWarehouseId(): ?int
    {
        $id = $this->feeder_warehouse_id ?: $this->category?->feeder_warehouse_id;

        return ($id && (int) $id !== (int) $this->warehouse_id) ? (int) $id : null;
    }

    /** رصيد الصنف في مخزن التغذية (يتطلب تحميل علاقة stocks) */
    public function feederQty(): float
    {
        $id = $this->feederWarehouseId();

        return ($id && $this->relationLoaded('stocks'))
            ? (float) ($this->stocks->firstWhere('warehouse_id', $id)?->quantity ?? 0)
            : 0.0;
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function stocks(): HasMany
    {
        return $this->hasMany(ProductStock::class);
    }

    /** سعر البيع حسب مستوى العميل؛ إن لم يُحدَّد سعر جملة يُستخدم سعر التجزئة */
    public function priceFor(string $level): float
    {
        if ($level === 'wholesale' && (float) $this->wholesale_price > 0) {
            return (float) $this->wholesale_price;
        }

        return (float) $this->retail_price;
    }

    /** إجمالي الكمية في كل المخازن (عمود stock يُحدَّث تلقائياً من StockService) */
    public function isLowStock(): bool
    {
        return (float) $this->stock <= (float) $this->min_stock;
    }

    /** كمية الصنف في مخزنه (تتطلب تحميل علاقة stocks؛ تُستخدم في شاشة POS) */
    public function warehouseQty(): float
    {
        return $this->relationLoaded('stocks')
            ? (float) ($this->stocks->firstWhere('warehouse_id', $this->warehouse_id)?->quantity ?? 0)
            : (float) $this->stock;
    }
}
