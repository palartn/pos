<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SaleItem extends Model
{
    protected $fillable = [
        'sale_id', 'product_id', 'warehouse_id', 'feeder_warehouse_id', 'feeder_qty', 'product_name',
        'quantity', 'unit_price', 'cost_price', 'total',
    ];

    protected $casts = [
        'quantity' => 'decimal:3',
        'feeder_qty' => 'decimal:3',
        'unit_price' => 'decimal:2',
        'cost_price' => 'decimal:2',
        'total' => 'decimal:2',
    ];

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function feederWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'feeder_warehouse_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
