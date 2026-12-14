<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\Setting;
use App\Services\InternalBarcode;
use App\Support\Barcode;
use Illuminate\Http\Request;
use InvalidArgumentException;

/** صفحة طباعة ملصقات الباركود (ملصق لكل نسخة مطلوبة) */
class LabelController extends Controller
{
    /** أحجام الملصقات المتاحة (مم) */
    public const SIZES = [
        '50x30' => ['w' => 50, 'h' => 30, 'cols' => 1, 'fs' => 9, 'name' => '50 × 30 مم (رول)'],
        '40x25' => ['w' => 40, 'h' => 25, 'cols' => 1, 'fs' => 7.5, 'name' => '40 × 25 مم (رول)'],
        '60x40' => ['w' => 60, 'h' => 40, 'cols' => 1, 'fs' => 11, 'name' => '60 × 40 مم (رول)'],
        'a4' => ['w' => 70, 'h' => 37, 'cols' => 3, 'fs' => 10, 'name' => 'ورقة A4 (24 ملصقاً: 3 × 8)'],
    ];

    public const MAX_LABELS = 2000;

    public function show(Request $request)
    {
        abort_unless($request->user()?->can('products.manage'), 403);

        $raw = $request->input('items', []);
        abort_unless(is_array($raw) && $raw, 404);

        $items = collect($raw)->mapWithKeys(fn ($copies, $id) => [(int) $id => max(1, min(200, (int) $copies))]);

        $products = Product::whereIn('id', $items->keys())->get()->keyBy('id');

        // توليد باركود داخلي للأصناف التي بلا باركود (اختياري)
        if ($request->boolean('autogen')) {
            app(InternalBarcode::class)->assignMissing($products);
        }

        $labels = [];
        $skipped = [];

        foreach ($items as $id => $copies) {
            $p = $products->get($id);

            if (! $p) {
                continue;
            }

            try {
                $bc = Barcode::render((string) $p->barcode);
            } catch (InvalidArgumentException) {
                $skipped[] = $p->name . ((string) $p->barcode === '' ? ' (بلا باركود)' : ' (باركود غير مدعوم)');

                continue;
            }

            for ($i = 0; $i < $copies && count($labels) < self::MAX_LABELS; $i++) {
                $labels[] = [
                    'name' => $p->name,
                    'price' => (float) $p->retail_price,
                    'svg' => $bc['svg'],
                    'text' => $bc['text'],
                ];
            }
        }

        $sizeKey = array_key_exists((string) $request->input('size'), self::SIZES) ? (string) $request->input('size') : '50x30';

        return view('labels', [
            'labels' => $labels,
            'skipped' => $skipped,
            'size' => self::SIZES[$sizeKey],
            'sizeKey' => $sizeKey,
            'showPrice' => $request->boolean('price', true),
            'store' => $request->boolean('store') ? Setting::get('store_name', '') : '',
        ]);
    }
}
