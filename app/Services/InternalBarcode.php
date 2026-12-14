<?php

namespace App\Services;

use App\Models\DocumentSequence;
use App\Models\Product;
use App\Support\Barcode;
use Illuminate\Support\Facades\DB;

/**
 * باركود داخلي للأصناف التي بلا باركود (خضار، مخبوزات...):
 * EAN-13 صالح يبدأ بالرقم 2 (نطاق مخصص للاستخدام الداخلي عالمياً فلا يتعارض مع باركودات المصانع).
 */
class InternalBarcode
{
    public function generate(): string
    {
        return DB::transaction(function () {
            $seq = DocumentSequence::where('key', 'internal_barcode')->lockForUpdate()->first()
                ?? DocumentSequence::create([
                    'key' => 'internal_barcode', 'label' => 'الباركود الداخلي', 'prefix' => '2',
                    'padding' => 11, 'next_number' => 1,
                ]);

            do {
                $n = $seq->next_number;
                $seq->next_number = $n + 1;

                $body = '2' . str_pad((string) $n, 11, '0', STR_PAD_LEFT);
                $code = $body . Barcode::ean13CheckDigit($body);
            } while (Product::where('barcode', $code)->exists());

            $seq->save();

            return $code;
        });
    }

    /** يعيّن باركوداً داخلياً لكل صنف بلا باركود، ويرجع عددها */
    public function assignMissing(iterable $products): int
    {
        $count = 0;

        foreach ($products as $product) {
            if (trim((string) $product->barcode) === '') {
                $product->update(['barcode' => $this->generate()]);
                $count++;
            }
        }

        return $count;
    }
}
