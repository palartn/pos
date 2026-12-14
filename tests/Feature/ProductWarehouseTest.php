<?php

namespace Tests\Feature;

use App\Models\CashierShift;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CheckoutService;
use App\Services\ProductImportService;
use App\Services\ProductWarehouseService;
use App\Services\SaleReturnService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Support\Builds;
use Tests\TestCase;

class ProductWarehouseTest extends TestCase
{
    use RefreshDatabase, Builds;

    private User $user;
    private CashierShift $shift;
    private Warehouse $second;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->makeUser();
        $this->actingAs($this->user);
        $this->shift = $this->openShift($this->user);
        $this->second = Warehouse::create(['name' => 'مخزن 2']);
    }

    private function sell(array $q): Sale
    {
        return app(CheckoutService::class)->checkout($q, [], $this->shift, $this->user->id);
    }

    public function test_every_product_is_linked_to_a_warehouse(): void
    {
        $default = Warehouse::defaultOrCreate();

        $this->assertEquals($default->id, $this->makeProduct()->warehouse_id);
        $this->assertEquals($this->second->id, $this->makeProduct(['warehouse_id' => $this->second->id])->warehouse_id);
    }

    public function test_a_sale_deducts_from_the_products_own_warehouse(): void
    {
        $p = $this->makeProduct(['warehouse_id' => $this->second->id, 'retail_price' => 10]);
        $this->stock($p, 10, $this->second);
        $this->stock($p, 5);                                   // رصيد آخر في المخزن الافتراضي

        $sale = $this->sell([$p->id => 3]);

        $this->assertMoney(7, $this->qtyIn($p, $this->second));
        $this->assertMoney(5, $this->qtyIn($p));               // لم يُمسّ
        $this->assertEquals($this->second->id, $sale->items()->first()->warehouse_id);
        $this->assertMoney(12, $p->fresh()->stock);            // الإجمالي: 7 + 5
    }

    public function test_stock_elsewhere_does_not_cover_a_sale_and_the_error_names_the_warehouse(): void
    {
        $p = $this->makeProduct(['warehouse_id' => $this->second->id]);
        $this->stock($p, 10);                                  // الرصيد في المخزن الافتراضي فقط

        try {
            $this->sell([$p->id => 1]);
            $this->fail('كان يجب رفض البيع: لا رصيد في مخزن الصنف');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('الكمية غير كافية', $e->getMessage());
            $this->assertStringContainsString('مخزن 2', $e->getMessage());
        }

        $this->assertSame(0, Sale::count());
        $this->assertMoney(10, $this->qtyIn($p));
    }

    public function test_a_return_goes_back_to_the_warehouse_the_item_came_from(): void
    {
        $p = $this->makeProduct(['warehouse_id' => $this->second->id]);
        $this->stock($p, 10, $this->second);
        $sale = $this->sell([$p->id => 3]);

        app(SaleReturnService::class)->process($sale, [$sale->items()->first()->id => 1]);

        $this->assertMoney(8, $this->qtyIn($p, $this->second));   // 10 - 3 + 1
        $this->assertMoney(0, $this->qtyIn($p));
    }

    public function test_warehouse_quantity_shown_is_the_stock_of_its_own_warehouse(): void
    {
        $p = $this->makeProduct(['warehouse_id' => $this->second->id]);
        $this->stock($p, 7, $this->second);
        $this->stock($p, 5);

        $loaded = Product::with('stocks')->find($p->id);

        $this->assertMoney(7, $loaded->warehouseQty());
    }

    public function test_moving_a_product_with_its_stock_transfers_the_balance(): void
    {
        $p = $this->makeProduct();
        $this->stock($p, 12);

        $moved = app(ProductWarehouseService::class)->move($p, $this->second, true);

        $this->assertMoney(12, $moved);
        $this->assertMoney(0, $this->qtyIn($p));
        $this->assertMoney(12, $this->qtyIn($p, $this->second));
        $this->assertMoney(12, $p->fresh()->stock);
        $this->assertEquals($this->second->id, $p->fresh()->warehouse_id);
        $this->assertSame(2, StockMovement::whereIn('type', ['transfer_out', 'transfer_in'])->count());
    }

    public function test_moving_without_stock_changes_only_the_link(): void
    {
        $p = $this->makeProduct();
        $this->stock($p, 12);

        $moved = app(ProductWarehouseService::class)->move($p, $this->second, false);

        $this->assertMoney(0, $moved);
        $this->assertMoney(12, $this->qtyIn($p));
        $this->assertEquals($this->second->id, $p->fresh()->warehouse_id);
    }

    public function test_moving_to_the_same_warehouse_does_nothing(): void
    {
        $p = $this->makeProduct();
        $this->stock($p, 12);
        $before = StockMovement::count();

        $this->assertSame(0.0, app(ProductWarehouseService::class)->move($p, Warehouse::defaultOrCreate(), true));
        $this->assertSame($before, StockMovement::count());
    }

    public function test_import_assigns_the_warehouse_and_opening_stock_goes_there(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'imp') . '.csv';
        file_put_contents($path, "name,price,qty,warehouse\nخيار,3,5,مخزن 2\nجبنة,9,4,\n");

        $r = app(ProductImportService::class)->import($path);

        $this->assertSame(2, $r['created']);

        $cucumber = Product::where('name', 'خيار')->first();
        $this->assertEquals($this->second->id, $cucumber->warehouse_id);
        $this->assertMoney(5, $this->qtyIn($cucumber, $this->second));
        $this->assertMoney(0, $this->qtyIn($cucumber));

        $cheese = Product::where('name', 'جبنة')->first();            // بلا قيمة في عمود المخزن: الافتراضي
        $this->assertEquals(Warehouse::defaultOrCreate()->id, $cheese->warehouse_id);
        $this->assertMoney(4, $this->qtyIn($cheese));

        @unlink($path);
    }

    public function test_import_rejects_an_unknown_warehouse_row_but_keeps_the_rest(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'imp') . '.csv';
        file_put_contents($path, "name,price,warehouse\nأ,3,مخزن غير موجود\nب,4,مخزن 2\n");

        $r = app(ProductImportService::class)->import($path);

        $this->assertSame(1, $r['created']);
        $this->assertSame(1, $r['skipped']);
        $this->assertStringContainsString('المخزن غير موجود', $r['errors'][0]);
        $this->assertNull(Product::where('name', 'أ')->first());

        @unlink($path);
    }

    public function test_warehouse_with_linked_products_is_recognised(): void
    {
        $this->makeProduct(['warehouse_id' => $this->second->id]);

        $this->assertTrue($this->second->products()->exists());
        $this->assertFalse(Warehouse::create(['name' => 'فارغ'])->products()->exists());
    }
}
