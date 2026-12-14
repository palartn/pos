<?php

namespace App\Services;

use App\Enums\CashMovementType;
use App\Models\CashierShift;
use App\Models\CashMovement;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** سندات المصروفات والإيرادات: ترقيم تسلسلي، وإلغاء بقيد عكسي (صلاحية cashbox.cancel للمدير العام) */
class CashMovementService
{
    private const LOCKED_CATEGORIES = ['salaries', 'employee_advance'];

    public function record(array $data): CashMovement
    {
        return DB::transaction(function () use ($data) {
            $type = $data['type'] instanceof CashMovementType ? $data['type']->value : (string) $data['type'];

            $data['type'] = $type;
            $data['number'] = app(NumberSequence::class)->next($type === 'income' ? 'income_voucher' : 'expense_voucher');

            return CashMovement::create($data);
        });
    }

    /** يُلغى السند بقيد عكسي مرقّم (يبقى الأصل والعكس ظاهرَين) ويرجع سند العكس */
    public function cancel(CashMovement $movement, string $reason): CashMovement
    {
        $user = auth()->user();

        if (! $user || ! $user->can('cashbox.cancel')) {
            throw new RuntimeException('غير مصرح لك بهذه العملية');
        }

        if (trim($reason) === '') {
            throw new RuntimeException('سبب الإلغاء مطلوب');
        }

        return DB::transaction(function () use ($movement, $reason, $user) {
            $o = CashMovement::whereKey($movement->id)->lockForUpdate()->firstOrFail();

            if ($o->isCancelled()) {
                throw new RuntimeException('السند ملغى مسبقاً');
            }

            if ($o->isReversal()) {
                throw new RuntimeException('لا يمكن إلغاء سند عكس');
            }

            if (in_array($o->category, self::LOCKED_CATEGORIES, true)) {
                throw new RuntimeException('هذا السند مرتبط بالرواتب والسلف، عالجه من شاشة الموظفين');
            }

            // سند خرج من درج وردية: يُسجَّل عكسه في درج وردية مفتوحة
            $shiftId = null;

            if ($o->shift_id) {
                $shift = CashierShift::openFor($user->id);

                if (! $shift) {
                    throw new RuntimeException('افتح وردية أولاً: هذا السند مرتبط بدرج وردية');
                }

                $shiftId = $shift->id;
            }

            $reversal = $this->record([
                'shift_id' => $shiftId,
                'user_id' => $user->id,
                'type' => $o->type === CashMovementType::Income ? 'expense' : 'income',
                'category' => 'reversal',
                'amount' => $o->amount,
                'description' => "عكس السند {$o->number} - {$reason}",
                'occurred_on' => today()->toDateString(),
                'reverses_id' => $o->id,
            ]);

            $o->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancelled_by' => $user->id,
                'cancel_reason' => $reason,
            ]);

            return $reversal;
        });
    }
}
