<?php

namespace Tests\Feature;

use App\Models\Sale;
use App\Models\User;
use App\Services\CheckoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Support\Builds;
use Tests\TestCase;

class WholesaleOverrideTest extends TestCase
{
    use RefreshDatabase, Builds;

    private function sell(User $user, array $options = [], int $qty = 3): Sale
    {
        $this->actingAs($user);
        $shift = $this->openShift($user);
        $p = $this->makeProduct(['retail_price' => 10, 'wholesale_price' => 8]);
        $this->stock($p, 50);

        return app(CheckoutService::class)->checkout([$p->id => $qty], $options, $shift, $user->id);
    }

    public function test_user_with_permission_can_override_to_wholesale_and_it_is_audited(): void
    {
        $this->seedRoles();
        $manager = $this->makeUser('branch_manager');

        $sale = $this->sell($manager, ['wholesale_override' => true]);

        $this->assertMoney(24, $sale->total);
        $this->assertSame('wholesale', $sale->price_level);
        $this->assertEquals($manager->id, $sale->price_override_by);
        $this->assertSame($manager->name, $sale->priceOverrider->name);
    }

    public function test_cashier_cannot_override_and_nothing_is_saved(): void
    {
        $this->seedRoles();
        $cashier = $this->makeUser('cashier');

        try {
            $this->sell($cashier, ['wholesale_override' => true]);
            $this->fail('كان يجب رفض الكاشير بدون صلاحية');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('غير مصرح', $e->getMessage());
        }

        $this->assertSame(0, Sale::count());
    }

    public function test_no_override_means_retail_and_no_audit_trail(): void
    {
        $this->seedRoles();
        $sale = $this->sell($this->makeUser('branch_manager'));

        $this->assertMoney(30, $sale->total);
        $this->assertSame('retail', $sale->price_level);
        $this->assertNull($sale->price_override_by);
    }

    public function test_override_for_a_registered_wholesale_customer_is_not_flagged_as_manual(): void
    {
        $this->seedRoles();
        $manager = $this->makeUser('branch_manager');
        $customer = $this->makeCustomer(['price_level' => 'wholesale']);

        $sale = $this->sell($manager, ['wholesale_override' => true, 'customer_id' => $customer->id]);

        $this->assertMoney(24, $sale->total);
        $this->assertNull($sale->price_override_by);
    }

    public function test_permission_belongs_to_managers_only(): void
    {
        $this->seedRoles();

        $this->assertTrue($this->makeUser('super_admin')->can('pos.wholesale'));
        $this->assertTrue($this->makeUser('branch_manager')->can('pos.wholesale'));
        $this->assertFalse($this->makeUser('cashier')->can('pos.wholesale'));
        $this->assertFalse($this->makeUser('accountant')->can('pos.wholesale'));
    }
}
