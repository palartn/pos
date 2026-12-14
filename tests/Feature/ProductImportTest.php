<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\StockMovement;
use App\Services\ProductImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Support\Builds;
use Tests\TestCase;

class ProductImportTest extends TestCase
{
    use RefreshDatabase, Builds;

    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $f) {
            @unlink($f);
        }

        parent::tearDown();
    }

    private function csv(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'imp') . '.csv';
        file_put_contents($path, $content);
        $this->files[] = $path;

        return $path;
    }

    private function import(string $content): array
    {
        return app(ProductImportService::class)->import($this->csv($content));
    }

    public function test_creates_products_categories_and_opening_stock(): void
    {
        $r = $this->import("الاسم,الباركود,التصنيف,الوحدة,بالوزن,سعر الشراء,سعر البيع,سعر الجملة,حد التنبيه,الكمية\n"
            . "حليب,6281,ألبان,قطعة,لا,4,5.5,5,10,60\n"
            . "بندورة,,خضار,,نعم,2.5,3.5,3,5,40\n");

        $this->assertSame(2, $r['created']);
        $this->assertSame(0, $r['skipped']);

        $milk = Product::where('barcode', '6281')->first();
        $this->assertMoney(5.5, $milk->retail_price);
        $this->assertMoney(5, $milk->wholesale_price);
        $this->assertMoney(4, $milk->cost_price);
        $this->assertSame('ألبان', $milk->category->name);
        $this->assertMoney(60, $this->qtyIn($milk));
        $this->assertMoney(60, $milk->fresh()->stock);

        $tomato = Product::where('name', 'بندورة')->first();
        $this->assertTrue($tomato->sold_by_weight);
        $this->assertSame('كغم', $tomato->unit);          // وحدة افتراضية للأصناف بالوزن
        $this->assertMoney(40, $this->qtyIn($tomato));
        $this->assertSame(2, Category::count());
        $this->assertSame(2, StockMovement::where('type', 'opening')->count());
    }

    public function test_reimport_updates_prices_but_never_doubles_stock(): void
    {
        $this->import("name,barcode,price,qty\nحليب,6281,5,60\n");
        $r = $this->import("name,barcode,price,qty\nحليب,6281,6,100\n");

        $this->assertSame(0, $r['created']);
        $this->assertSame(1, $r['updated']);
        $this->assertSame(1, $r['stock_ignored']);

        $p = Product::where('barcode', '6281')->first();
        $this->assertMoney(6, $p->retail_price);
        $this->assertMoney(60, $this->qtyIn($p));         // لم تتغير الكمية
        $this->assertSame(1, Product::count());
    }

    public function test_semicolon_delimiter_decimal_comma_and_arabic_digits(): void
    {
        $r = $this->import("الاسم;الباركود;سعر البيع;سعر الشراء\nجبنة;777;١٢,٥;٨,٢٥\n");

        $this->assertSame(1, $r['created']);
        $p = Product::where('barcode', '777')->first();
        $this->assertMoney(12.5, $p->retail_price);
        $this->assertMoney(8.25, $p->cost_price);
    }

    public function test_bom_and_windows_1256_files_are_supported(): void
    {
        $utf8 = "\xEF\xBB\xBFالاسم,سعر البيع\nشاي,3\n";
        $this->assertSame(1, $this->import($utf8)['created']);

        $ansi = mb_convert_encoding("الاسم,سعر البيع\nقهوة,7\n", 'Windows-1256', 'UTF-8');
        $this->assertSame(1, $this->import($ansi)['created']);

        $this->assertNotNull(Product::where('name', 'قهوة')->first());
    }

    public function test_bad_rows_are_reported_and_good_rows_still_import(): void
    {
        $r = $this->import("name,barcode,price,wholesale\n"
            . ",111,5,\n"                  // اسم فارغ
            . "سكر,222,abc,\n"             // سعر غير رقمي
            . "رز,333,4,5\n"               // جملة أكبر من البيع
            . "زيت,444,9,8\n");            // سليم

        $this->assertSame(1, $r['created']);
        $this->assertSame(3, $r['skipped']);
        $this->assertCount(3, $r['errors']);
        $this->assertStringContainsString('سطر 2', $r['errors'][0]);
        $this->assertNotNull(Product::where('barcode', '444')->first());
        $this->assertNull(Product::where('barcode', '333')->first());
    }

    public function test_new_product_requires_a_price(): void
    {
        $r = $this->import("name,barcode\nملح,555\n");

        $this->assertSame(0, $r['created']);
        $this->assertStringContainsString('سعر البيع مطلوب', $r['errors'][0]);
    }

    public function test_partial_update_keeps_unspecified_fields(): void
    {
        $this->import("name,barcode,price,cost,wholesale\nمعكرونة,888,5,3,4\n");
        $this->import("name,barcode,price\nمعكرونة,888,6\n");

        $p = Product::where('barcode', '888')->first();
        $this->assertMoney(6, $p->retail_price);
        $this->assertMoney(3, $p->cost_price);            // لم يُمسّ
        $this->assertMoney(4, $p->wholesale_price);
    }

    public function test_file_without_name_column_is_rejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->import("barcode,price\n1,2\n");
    }

    public function test_template_is_importable(): void
    {
        $r = $this->import(ProductImportService::template());

        $this->assertSame(2, $r['created']);
        $this->assertSame(0, $r['skipped']);
    }
}
