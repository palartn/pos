<?php

namespace Tests\Feature;

use App\Http\Controllers\ReportPrintController;
use App\Services\CheckoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Builds;
use Tests\TestCase;
use ZipArchive;

class ReportsAndLabelsHttpTest extends TestCase
{
    use RefreshDatabase, Builds;

    private function manager()
    {
        $this->seedRoles();

        return $this->makeUser('branch_manager');
    }

    public function test_every_report_exports_and_prints_without_errors(): void
    {
        $manager = $this->manager();

        foreach (array_keys(ReportPrintController::REPORTS) as $key) {
            $this->actingAs($manager)
                ->get(route('reports.export', ['report' => $key, 'from' => '2026-01-01', 'until' => '2026-12-31']))
                ->assertOk()->assertDownload();

            $this->actingAs($manager)
                ->get(route('reports.print', ['report' => $key]))
                ->assertOk();
        }
    }

    public function test_export_is_a_valid_xlsx_with_report_data(): void
    {
        $manager = $this->manager();
        $this->actingAs($manager);
        $shift = $this->openShift($manager);
        $p = $this->makeProduct(['retail_price' => 10]);
        $this->stock($p, 10);
        app(CheckoutService::class)->checkout([$p->id => 3], [], $shift, $manager->id);

        $response = $this->get(route('reports.export', ['report' => 'sales']))->assertOk()->assertDownload();

        $path = $response->baseResponse->getFile()->getPathname();
        $this->assertSame('PK', substr(file_get_contents($path), 0, 2));

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path));
        $workbook = $zip->getFromName('xl/workbook.xml');
        $this->assertStringContainsString('الملخص', $workbook);
        $this->assertStringContainsString('حسب طريقة الدفع', $workbook);
        $this->assertStringContainsString('<v>30</v>', $zip->getFromName('xl/worksheets/sheet1.xml'));   // إجمالي المبيعات 30
    }

    public function test_export_and_print_require_reports_permission(): void
    {
        $this->seedRoles();
        $url = route('reports.export', ['report' => 'sales']);

        $this->get($url)->assertForbidden();
        $this->actingAs($this->makeUser('cashier'))->get($url)->assertForbidden();
        $this->actingAs($this->makeUser('cashier'))->get(route('reports.print', ['report' => 'sales']))->assertForbidden();
        $this->actingAs($this->makeUser('branch_manager'))->get(route('reports.export', ['report' => 'nope']))->assertNotFound();
    }

    public function test_labels_require_product_management_permission(): void
    {
        $this->seedRoles();
        $p = $this->makeProduct(['barcode' => '4006381333931']);
        $url = route('labels.print', ['items' => [$p->id => 1]]);

        $this->get($url)->assertForbidden();
        $this->actingAs($this->makeUser('cashier'))->get($url)->assertForbidden();
        $this->actingAs($this->makeUser('storekeeper'))->get($url)->assertOk();
    }

    public function test_labels_are_repeated_per_copy_and_show_barcode_and_price(): void
    {
        $this->seedRoles();
        $p = $this->makeProduct(['name' => 'حليب الصباح', 'barcode' => '4006381333931', 'retail_price' => 5.5]);

        $html = $this->actingAs($this->makeUser('storekeeper'))
            ->get(route('labels.print', ['items' => [$p->id => 3], 'size' => '50x30', 'price' => 1]))
            ->assertOk()->assertSee('حليب الصباح')->assertSee('4006381333931')->assertSee('₪5.50')
            ->getContent();

        $this->assertSame(3, substr_count($html, 'class="label"'));
        $this->assertSame(3, substr_count($html, '<svg'));
    }

    public function test_products_without_a_usable_barcode_are_skipped_with_a_notice(): void
    {
        $this->seedRoles();
        $none = $this->makeProduct(['name' => 'بلا باركود', 'barcode' => null]);
        $arabic = $this->makeProduct(['name' => 'باركود عربي', 'barcode' => 'منتج']);
        $ok = $this->makeProduct(['name' => 'سليم', 'barcode' => '12345678']);

        $html = $this->actingAs($this->makeUser('storekeeper'))
            ->get(route('labels.print', ['items' => [$none->id => 2, $arabic->id => 1, $ok->id => 1]]))
            ->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'class="label"'));
        $this->assertStringContainsString('بلا باركود (بلا باركود)', $html);
        $this->assertStringContainsString('باركود عربي (باركود غير مدعوم)', $html);
    }

    public function test_price_and_sheet_options(): void
    {
        $this->seedRoles();
        $p = $this->makeProduct(['barcode' => '4006381333931', 'retail_price' => 9]);
        $user = $this->makeUser('storekeeper');

        $this->actingAs($user)->get(route('labels.print', ['items' => [$p->id => 1], 'price' => 0]))
            ->assertOk()->assertDontSee('₪9.00');

        $this->actingAs($user)->get(route('labels.print', ['items' => [$p->id => 1], 'size' => 'a4']))
            ->assertOk()->assertSee('repeat(3, 70mm)', false);
    }
}
