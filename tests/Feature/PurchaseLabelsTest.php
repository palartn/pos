<?php

namespace Tests\Feature;

use App\Models\Warehouse;
use App\Services\PurchaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Builds;
use Tests\TestCase;

class PurchaseLabelsTest extends TestCase
{
    use RefreshDatabase, Builds;

    private function purchase(array $items)
    {
        $this->actingAs($this->makeUser());

        return app(PurchaseService::class)->receive([
            'supplier_id' => $this->makeSupplier()->id,
            'warehouse_id' => Warehouse::defaultOrCreate()->id,
            'purchase_date' => '2026-11-24',
            'discount' => 0,
            'paid' => 0,
            'items' => array_map(fn ($i) => ['product_id' => $i[0]->id, 'quantity' => $i[1], 'unit_cost' => 1], $items),
        ]);
    }

    public function test_label_copies_follow_received_quantities(): void
    {
        $unit = $this->makeProduct();
        $weighed = $this->makeProduct(['sold_by_weight' => true, 'unit' => 'كغم']);

        $p = $this->purchase([[$unit, 10.2], [$weighed, 3.5], [$unit, 2]]);

        $copies = $p->labelCopies();

        $this->assertSame(13, $copies[$unit->id]);        // 11 (تقريب 10.2) + 2
        $this->assertSame(1, $copies[$weighed->id]);      // الصنف بالوزن: ملصق واحد
    }

    public function test_labels_url_prints_all_labels_and_generates_missing_barcodes(): void
    {
        $this->seedRoles();
        $a = $this->makeProduct(['barcode' => '4006381333931']);
        $b = $this->makeProduct(['barcode' => null]);
        $p = $this->purchase([[$a, 3], [$b, 2]]);

        $this->assertStringContainsString('autogen=1', $p->labelsUrl());

        $html = $this->actingAs($this->makeUser('storekeeper'))->get($p->labelsUrl())->assertOk()->getContent();

        $this->assertSame(5, substr_count($html, 'class="label"'));
        $this->assertStringStartsWith('2', $b->fresh()->barcode);
    }

    public function test_labels_require_product_management_permission(): void
    {
        $this->seedRoles();
        $p = $this->purchase([[$this->makeProduct(['barcode' => '4006381333931']), 1]]);

        $this->actingAs($this->makeUser('cashier'))->get($p->labelsUrl())->assertForbidden();
    }
}
