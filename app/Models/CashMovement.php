<?php

namespace App\Models;

use App\Enums\CashMovementType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CashMovement extends Model
{
    protected $fillable = [
        'shift_id', 'user_id', 'type', 'category', 'amount', 'description', 'occurred_on',
        'number', 'status', 'reverses_id', 'cancelled_at', 'cancelled_by', 'cancel_reason',
    ];

    protected $casts = [
        'type' => CashMovementType::class,
        'amount' => 'decimal:2',
        'occurred_on' => 'date',
        'cancelled_at' => 'datetime',
    ];

    public function isCancelled(): bool
    {
        return $this->status === 'cancelled';
    }

    public function isReversal(): bool
    {
        return $this->category === 'reversal';
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(CashierShift::class, 'shift_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function reversed(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_id');
    }
}
