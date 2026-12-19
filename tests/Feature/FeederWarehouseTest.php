<?php

namespace Tests\Feature;

use App\Models\CashierShift;
use App\Models\Category;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CheckoutService;
use App\Services\SaleReturnService;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Support\Builds;
use Tests\TestCase;

class FeederWarehouseTest extends TestCase
{
    use RefreshDatabase, Builds;

    private User $user;
    private CashierShift $shift;
    private Warehouse $home;
    private Warehouse $feeder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->makeUser();
        $this->actingAs($this->user);
        $this->shift = $this->openShift($this->user);
        $this->home = Warehouse::defaultOrCreate();
        $this->feeder = Warehouse::create(['name' => 'مخزن التغذية']);
    }

    private function sell(Product $p, float $qty): Sale
    {
        return app(CheckoutService::class)->checkout([$p->id => $qty], [], $this->shift, $this->user->id);
    }

    private function product(array $attrs = []): Product
    {
        return $this->makeProduct($attrs + ['feeder_warehouse_id' => $this->feeder->id, 'retail_price' => 10]);
    }

    public function test_no_feeding_when_the_product_warehouse_has_enough(): void
    {
        $p = $this->product();
        $this->stock($p, 10);
        $this->stock($p, 10, $this->feeder);

        $item = $this->sell($p, 4)->items()->first();

        $this->assertMoney(6, $this->qtyIn($p));
        $this->assertMoney(10, $this->qtyIn($p, $this->feeder));
        $this->assertMoney(0, $item->feeder_qty);
        $this->assertNull($item->feeder_warehouse_id);
    }

    public function test_the_shortfall_is_drawn_from_the_feeder_warehouse(): void
    {
        $p = $this->product();
        $this->stock($p, 3);
        $this->stock($p, 10, $this->feeder);

        $sale = $this->sell($p, 5);
        $item = $sale->items()->first();

        $this->assertMoney(0, $this->qtyIn($p));
        $this->assertMoney(8, $this->qtyIn($p, $this->feeder));
        $this->assertMoney(8, $p->fresh()->stock);
        $this->assertEquals($this->home->id, $item->warehouse_id);
        $this->assertEquals($this->feeder->id, $item->feeder_warehouse_id);
        $this->assertMoney(2, $item->feeder_qty);
        $this->assertMoney(50, $sale->total);                    // السعر والإجمالي لا يتأثران

        $moves = StockMovement::where('type', 'sale')->where('reference', $sale->invoice_number)->orderBy('id')->get();
        $this->assertCount(2, $moves);
        $this->assertMoney(-3, $moves[0]->quantity);
        $this->assertMoney(-2, $moves[1]->quantity);
        $this->assertEquals($this->feeder->id, $moves[1]->warehouse_id);
    }

    public function test_an_empty_product_warehouse_is_fully_fed(): void
    {
        $p = $this->product();
        $this->stock($p, 10, $this->feeder);

        $sale = $this->sell($p, 4);

        $this->assertMoney(6, $this->qtyIn($p, $this->feeder));
        $this->assertMoney(4, $sale->items()->first()->feeder_qty);
        $this->assertSame(1, StockMovement::where('type', 'sale')->where('reference', $sale->invoice_number)->count());
    }

    public function test_decimal_quantities_are_split_exactly(): void
    {
        $p = $this->product(['sold_by_weight' => true]);
        $this->stock($p, 1.25);
        $this->stock($p, 5, $this->feeder);

        $item = $this->sell($p, 2.5)->items()->first();

        $this->assertMoney(0, $this->qtyIn($p));
        $this->assertMoney(3.75, $this->qtyIn($p, $this->feeder));
        $this->assertMoney(1.25, $item->feeder_qty);
    }

    public function test_when_both_warehouses_are_short_the_error_lists_both_and_nothing_changes(): void
    {
        $p = $this->product();
        $this->stock($p, 1);
        $this->stock($p, 2, $this->feeder);

        try {
            $this->sell($p, 5);
            $this->fail('كان يجب رفض البيع: الرصيد الكلي لا يكفي');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('مخزن التغذية', $e->getMessage());
            $this->assertStringContainsString('المخزن الرئيسي: 1', $e->getMessage());
            $this->assertStringContainsString('مخزن التغذية: 2', $e->getMessage());
        }

        $this->assertSame(0, Sale::count());
        $this->assertMoney(1, $this->qtyIn($p));
        $this->assertMoney(2, $this->qtyIn($p, $this->feeder));
    }

    public function test_without_a_feeder_the_old_behaviour_remains(): void
    {
        $p = $this->makeProduct(['retail_price' => 10]);
        $this->stock($p, 1);
        $this->stock($p, 50, $this->feeder);

        try {
            $this->sell($p, 5);
            $this->fail('كان يجب الرفض: لا مخزن تغذية');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('الكمية غير كافية', $e->getMessage());
            $this->assertStringNotContainsString('مخزن التغذية', $e->getMessage());
        }
    }

    public function test_category_feeder_is_used_and_product_feeder_overrides_it(): void
    {
        $third = Warehouse::create(['name' => 'مخزن ثالث']);
        $cat = Category::create(['name' => 'ألبان', 'feeder_warehouse_id' => $this->feeder->id]);

        $byCategory = $this->makeProduct(['category_id' => $cat->id, 'retail_price' => 10]);
        $this->stock($byCategory, 0.0 + 1);
        $this->stock($byCategory, 10, $this->feeder);

        $this->assertEquals($this->feeder->id, $byCategory->fresh()->feederWarehouseId());
        $this->assertMoney(3, $this->sell($byCategory, 4)->items()->first()->feeder_qty);

        $override = $this->makeProduct(['category_id' => $cat->id, 'feeder_warehouse_id' => $third->id, 'retail_price' => 10]);
        $this->stock($override, 10, $third);

        $this->assertEquals($third->id, $override->fresh()->feederWarehouseId());
        $this->sell($override, 2);
        $this->assertMoney(8, $this->qtyIn($override, $third));
    }

    public function test_a_feeder_equal_to_the_product_warehouse_is_ignored(): void
    {
        $p = $this->makeProduct(['feeder_warehouse_id' => $this->home->id]);

        $this->assertNull($p->feederWarehouseId());
    }

    public function test_a_return_goes_back_to_the_selling_warehouse(): void
    {
        $p = $this->product();
        $this->stock($p, 3);
        $this->stock($p, 10, $this->feeder);
        $sale = $this->sell($p, 5);                              // 3 من المحل + 2 من التغذية

        app(SaleReturnService::class)->process($sale, [$sale->items()->first()->id => 5]);

        $this->assertMoney(5, $this->qtyIn($p));                 // عادت كلها إلى مخزن الصنف (الرف)
        $this->assertMoney(8, $this->qtyIn($p, $this->feeder));
    }

    public function test_available_and_feeder_quantity_helpers(): void
    {
        $p = $this->product();
        $this->stock($p, 3);
        $this->stock($p, 7, $this->feeder);

        $this->assertMoney(7, app(StockService::class)->available($p->id, $this->feeder->id));
        $this->assertMoney(0, app(StockService::class)->available($p->id, Warehouse::create(['name' => 'x'])->id));
        $this->assertMoney(7, Product::with(['stocks', 'category'])->find($p->id)->feederQty());
    }
}
