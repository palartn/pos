<?php

namespace Tests\Feature;

use App\Filament\Pages\Reports\ProfitReport;
use App\Models\CashMovement;
use App\Models\User;
use App\Services\CashMovementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Support\Builds;
use Tests\TestCase;

class CashVoucherTest extends TestCase
{
    use RefreshDatabase, Builds;

    private User $gm;
    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedRoles();
        $this->gm = $this->makeUser('super_admin');
        $this->manager = $this->makeUser('branch_manager');
    }

    private function svc(): CashMovementService
    {
        return app(CashMovementService::class);
    }

    private function record(string $type = 'expense', float $amount = 100, array $extra = []): CashMovement
    {
        return $this->svc()->record($extra + [
            'shift_id' => null, 'user_id' => null, 'type' => $type, 'category' => $type === 'income' ? 'other_income' : 'rent',
            'amount' => $amount, 'description' => 'اختبار', 'occurred_on' => today()->toDateString(),
        ]);
    }

    public function test_expense_and_income_have_separate_sequential_numbers(): void
    {
        $this->assertSame('EV-000001', $this->record('expense')->number);
        $this->assertSame('IV-000001', $this->record('income')->number);
        $this->assertSame('EV-000002', $this->record('expense')->number);
    }

    public function test_only_the_general_manager_can_cancel(): void
    {
        $m = $this->record('expense', 100);

        $this->actingAs($this->manager);
        try {
            $this->svc()->cancel($m, 'محاولة');
            $this->fail('كان يجب رفض الإلغاء لغير المدير العام');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('غير مصرح', $e->getMessage());
        }

        $this->assertSame('active', $m->fresh()->status);

        $this->actingAs($this->gm);
        $reversal = $this->svc()->cancel($m, 'خطأ في الإدخال');

        $m = $m->fresh();
        $this->assertSame('cancelled', $m->status);
        $this->assertEquals($this->gm->id, $m->cancelled_by);
        $this->assertSame('income', $reversal->type->value);
        $this->assertSame('reversal', $reversal->category);
        $this->assertMoney(100, $reversal->amount);
        $this->assertEquals($m->id, $reversal->reverses_id);
        $this->assertSame('IV-000001', $reversal->number);
    }

    public function test_cancelling_an_income_creates_an_expense_reversal(): void
    {
        $this->actingAs($this->gm);

        $reversal = $this->svc()->cancel($this->record('income', 50), 'خطأ');

        $this->assertSame('expense', $reversal->type->value);
        $this->assertSame('EV-000001', $reversal->number);
    }

    public function test_cancel_needs_reason_and_cannot_repeat_or_cancel_a_reversal(): void
    {
        $this->actingAs($this->gm);
        $m = $this->record('expense');

        try {
            $this->svc()->cancel($m, ' ');
            $this->fail('كان يجب طلب السبب');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('سبب', $e->getMessage());
        }

        $reversal = $this->svc()->cancel($m, 'خطأ');

        foreach ([[$m, 'مرة ثانية', 'مسبقاً'], [$reversal, 'عكس العكس', 'سند عكس']] as [$target, $reason, $expected]) {
            try {
                $this->svc()->cancel($target, $reason);
                $this->fail('كان يجب الرفض');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($expected, $e->getMessage());
            }
        }
    }

    public function test_payroll_linked_movements_cannot_be_cancelled_here(): void
    {
        $this->actingAs($this->gm);

        foreach (['salaries', 'employee_advance'] as $category) {
            $m = $this->record('expense', 10, ['category' => $category]);

            try {
                $this->svc()->cancel($m, 'خطأ');
                $this->fail('كان يجب الرفض');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('الرواتب', $e->getMessage());
            }
        }
    }

    public function test_cancelling_in_the_same_shift_restores_the_drawer(): void
    {
        $this->actingAs($this->gm);
        $shift = $this->openShift($this->gm, 100);
        $m = $this->record('expense', 12, ['shift_id' => $shift->id]);

        $this->assertMoney(88, $shift->summary()['expected_cash']);

        $this->svc()->cancel($m, 'خطأ');

        $this->assertMoney(100, $shift->summary()['expected_cash']);
    }

    public function test_drawer_movement_cancel_needs_an_open_shift_and_is_booked_in_the_current_one(): void
    {
        $this->actingAs($this->gm);
        $a = $this->openShift($this->gm, 100);
        $m = $this->record('expense', 12, ['shift_id' => $a->id]);
        $a->closeWith(88);

        try {
            $this->svc()->cancel($m, 'خطأ');
            $this->fail('كان يجب طلب وردية مفتوحة');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('وردية', $e->getMessage());
        }

        $b = $this->openShift($this->gm, 0);
        $reversal = $this->svc()->cancel($m, 'خطأ');

        $this->assertEquals($b->id, $reversal->shift_id);
        $this->assertMoney(12, $b->summary()['expected_cash']);       // عاد المبلغ إلى الوردية الحالية
        $this->assertMoney(88, (float) $a->fresh()->expected_cash);   // الوردية المغلقة لم تتغير
    }

    public function test_main_treasury_movement_can_be_cancelled_without_a_shift(): void
    {
        $this->actingAs($this->gm);

        $reversal = $this->svc()->cancel($this->record('expense', 40), 'خطأ');

        $this->assertNull($reversal->shift_id);
    }

    public function test_profit_report_ignores_cancelled_movements_and_reversals(): void
    {
        $this->actingAs($this->gm);
        $this->svc()->cancel($this->record('expense', 100), 'خطأ');
        $this->record('expense', 40);
        $this->svc()->cancel($this->record('income', 30), 'خطأ');

        $today = today()->toDateString();
        $stats = collect(ProfitReport::printData(['from' => $today, 'until' => $today])['report']['stats']);

        $this->assertSame('₪40.00', $stats->firstWhere('label', 'المصروفات')['value']);
        $this->assertSame('₪0.00', $stats->firstWhere('label', 'إيرادات أخرى')['value']);
    }

    public function test_print_access_and_cancel_permission(): void
    {
        $m = $this->record('expense', 75);
        $url = route('cash-vouchers.show', $m);

        $this->get($url)->assertForbidden();
        $this->actingAs($this->makeUser('cashier'))->get($url)->assertForbidden();
        $this->actingAs($this->makeUser('accountant'))->get($url)->assertOk()->assertSee('EV-000001')->assertSee('سند صرف مصروف');

        $this->assertTrue($this->gm->can('cashbox.cancel'));
        $this->assertFalse($this->manager->can('cashbox.cancel'));
        $this->assertFalse($this->makeUser('accountant')->can('cashbox.cancel'));
    }
}
