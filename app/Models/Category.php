<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Category extends Model
{
    protected $fillable = ['name', 'feeder_warehouse_id'];

    public function feederWarehouse(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'feeder_warehouse_id');
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }
}
