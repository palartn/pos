<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Services\InternalBarcode;
use App\Services\ProductImportService;
use App\Support\Barcode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Builds;
use Tests\TestCase;

class InternalBarcodeTest extends TestCase
{
    use RefreshDatabase, Builds;

    public function test_generated_codes_are_valid_ean13_in_the_internal_range(): void
    {
        $svc = app(InternalBarcode::class);

        $a = $svc->generate();
        $b = $svc->generate();

        $this->assertSame('2000000000015', $a);
        $this->assertMatchesRegularExpression('/^2\d{12}$/', $b);
        $this->assertTrue(Barcode::isEan13($a));
        $this->assertTrue(Barcode::isEan13($b));
        $this->assertNotSame($a, $b);
        $this->assertSame('EAN-13', Barcode::encode($a)['type']);
    }

    public function test_an_existing_code_is_skipped_instead_of_duplicated(): void
    {
        $this->makeProduct(['barcode' => '2000000000015']);

        $this->assertSame('2000000000022', app(InternalBarcode::class)->generate());
    }

    public function test_assign_missing_only_touches_products_without_barcode(): void
    {
        $blank = $this->makeProduct(['barcode' => '']);
        $none = $this->makeProduct(['barcode' => null]);
        $has = $this->makeProduct(['barcode' => 'ABC-1']);

        $n = app(InternalBarcode::class)->assignMissing([$blank, $none, $has]);

        $this->assertSame(2, $n);
        $this->assertStringStartsWith('2', $blank->fresh()->barcode);
        $this->assertStringStartsWith('2', $none->fresh()->barcode);
        $this->assertSame('ABC-1', $has->fresh()->barcode);
        $this->assertNotSame($blank->fresh()->barcode, $none->fresh()->barcode);
    }

    public function test_labels_page_generates_barcodes_only_when_asked(): void
    {
        $this->seedRoles();
        $p = $this->makeProduct(['name' => 'خبز', 'barcode' => null]);
        $user = $this->makeUser('storekeeper');

        $html = $this->actingAs($user)->get(route('labels.print', ['items' => [$p->id => 1]]))->assertOk()->getContent();
        $this->assertSame(0, substr_count($html, 'class="label"'));
        $this->assertNull($p->fresh()->barcode);

        $html = $this->actingAs($user)->get(route('labels.print', ['items' => [$p->id => 2], 'autogen' => 1]))->assertOk()->getContent();
        $this->assertSame(2, substr_count($html, 'class="label"'));
        $this->assertStringStartsWith('2', $p->fresh()->barcode);
    }

    public function test_import_can_generate_barcodes_and_reimport_by_name_keeps_them(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'imp') . '.csv';
        file_put_contents($path, "الاسم,سعر البيع\nخيار,3\nخبز,2\n");

        $r = app(ProductImportService::class)->import($path, true);
        $this->assertSame(2, $r['created']);

        $cucumber = Product::where('name', 'خيار')->first();
        $this->assertStringStartsWith('2', $cucumber->barcode);
        $code = $cucumber->barcode;

        file_put_contents($path, "الاسم,سعر البيع\nخيار,4\n");
        $r = app(ProductImportService::class)->import($path, true);

        $this->assertSame(0, $r['created']);
        $this->assertSame(1, $r['updated']);
        $this->assertSame(2, Product::count());                       // لا نسخة مكررة
        $this->assertSame($code, $cucumber->fresh()->barcode);        // الباركود لم يُمسح
        $this->assertMoney(4, $cucumber->fresh()->retail_price);

        @unlink($path);
    }
}
