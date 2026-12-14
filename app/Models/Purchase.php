<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Purchase extends Model
{
    protected $fillable = [
        'invoice_number', 'supplier_invoice_no', 'supplier_id', 'warehouse_id', 'user_id',
        'purchase_date', 'subtotal', 'discount', 'total', 'paid', 'due_amount',
        'payment_method', 'payment_details', 'notes',
    ];

    protected $casts = [
        'purchase_date' => 'date',
        'subtotal' => 'decimal:2',
        'discount' => 'decimal:2',
        'total' => 'decimal:2',
        'paid' => 'decimal:2',
        'due_amount' => 'decimal:2',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseItem::class);
    }

    /** عدد الملصقات لكل صنف بحسب الكميات المستلمة (الأصناف بالوزن: ملصق واحد) */
    public function labelCopies(): array
    {
        $this->loadMissing('items.product');

        $copies = [];

        foreach ($this->items as $item) {
            if (! $item->product_id) {
                continue;
            }

            $n = $item->product?->sold_by_weight ? 1 : max(1, (int) ceil((float) $item->quantity));
            $copies[$item->product_id] = ($copies[$item->product_id] ?? 0) + $n;
        }

        return $copies;
    }

    public function labelsUrl(): string
    {
        return route('labels.print', [
            'items' => $this->labelCopies(),
            'size' => '50x30',
            'price' => 1,
            'autogen' => 1,
        ]);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
