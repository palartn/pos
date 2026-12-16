<?php

namespace Tests\Feature;

use App\Models\Purchase;
use App\Models\PurchaseReturn;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Services\PurchaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Support\Builds;
use Tests\TestCase;

class PurchaseWarehouseTest extends TestCase
{
    use RefreshDatabase, Builds;

    private Warehouse $w2;
    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs($this->makeUser());
        $this->w2 = Warehouse::create(['name' => 'مخزن 2']);
        $this->supplier = $this->makeSupplier();
    }

    /** @param array<int, array{0:\App\Models\Product,1:float,2?:float,3?:?int}> $lines */
    private function data(array $lines, array $extra = []): array
    {
        return $extra + [
            'supplier_id' => $this->supplier->id,
            'purchase_date' => '2026-11-24',
            'return_date' => '2026-11-24',
            'discount' => 0,
            'paid' => 0,
            'items' => array_map(fn ($l) => array_filter([
                'product_id' => $l[0]->id, 'quantity' => $l[1], 'unit_cost' => $l[2] ?? 2, 'warehouse_id' => $l[3] ?? null,
            ], fn ($v) => $v !== null), $lines),
        ];
    }

    public function test_without_any_warehouse_info_each_product_is_received_in_its_own_warehouse(): void
    {
        $a = $this->makeProduct();                                      // مخزنه الافتراضي
        $b = $this->makeProduct(['warehouse_id' => $this->w2->id]);

        $purchase = app(PurchaseService::class)->receive($this->data([[$a, 10], [$b, 5]]));

        $this->assertMoney(10, $this->qtyIn($a));
        $this->assertMoney(5, $this->qtyIn($b, $this->w2));
        $this->assertMoney(0, $this->qtyIn($b));
        $this->assertEquals(Warehouse::defaultOrCreate()->id, $purchase->items()->where('product_id', $a->id)->value('warehouse_id'));
        $this->assertEquals($this->w2->id, $purchase->items()->where('product_id', $b->id)->value('warehouse_id'));
        $this->assertEquals(Warehouse::defaultOrCreate()->id, $purchase->warehouse_id);   // مخزن أول سطر في الرأس
    }

    public function test_a_line_warehouse_beats_the_product_and_the_header(): void
    {
        $a = $this->makeProduct();

        app(PurchaseService::class)->receive($this->data([[$a, 10, 2, $this->w2->id]], ['warehouse_id' => Warehouse::defaultOrCreate()->id]));

        $this->assertMoney(10, $this->qtyIn($a, $this->w2));
        $this->assertMoney(0, $this->qtyIn($a));
    }

    public function test_the_header_warehouse_is_used_when_a_line_has_none(): void
    {
        $a = $this->makeProduct();       // مخزنه الافتراضي

        $purchase = app(PurchaseService::class)->receive($this->data([[$a, 4]], ['warehouse_id' => $this->w2->id]));

        $this->assertMoney(4, $this->qtyIn($a, $this->w2));
        $this->assertEquals($this->w2->id, $purchase->warehouse_id);
    }

    public function test_an_unknown_warehouse_is_rejected_and_nothing_is_saved(): void
    {
        $a = $this->makeProduct();

        try {
            app(PurchaseService::class)->receive($this->data([[$a, 4, 2, 99999]]));
            $this->fail('كان يجب رفض مخزن غير موجود');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('المخزن غير موجود', $e->getMessage());
        }

        $this->assertSame(0, Purchase::count());
        $this->assertMoney(0, $a->fresh()->stock);
    }

    public function test_return_takes_goods_out_of_the_line_warehouse(): void
    {
        $a = $this->makeProduct();
        app(PurchaseService::class)->receive($this->data([[$a, 10, 2, $this->w2->id]]));

        $return = app(PurchaseService::class)->returnToSupplier($this->data([[$a, 4, 2, $this->w2->id]]));

        $this->assertMoney(6, $this->qtyIn($a, $this->w2));
        $this->assertEquals($this->w2->id, $return->items()->first()->warehouse_id);
    }

    public function test_return_without_warehouse_uses_the_product_warehouse(): void
    {
        $a = $this->makeProduct(['warehouse_id' => $this->w2->id]);
        app(PurchaseService::class)->receive($this->data([[$a, 10]]));

        app(PurchaseService::class)->returnToSupplier($this->data([[$a, 3]]));

        $this->assertMoney(7, $this->qtyIn($a, $this->w2));
    }

    public function test_return_from_a_warehouse_without_enough_stock_names_it_and_rolls_back(): void
    {
        $a = $this->makeProduct();       // مخزنه الافتراضي
        app(PurchaseService::class)->receive($this->data([[$a, 10, 2, $this->w2->id]]));   // الرصيد في مخزن 2

        try {
            app(PurchaseService::class)->returnToSupplier($this->data([[$a, 4]]));          // يبحث في مخزن الصنف: لا رصيد
            $this->fail('كان يجب رفض الإرجاع');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('الكمية غير كافية', $e->getMessage());
            $this->assertStringContainsString('المخزن الرئيسي', $e->getMessage());
        }

        $this->assertSame(0, PurchaseReturn::count());
        $this->assertMoney(10, $this->qtyIn($a, $this->w2));
    }
}
