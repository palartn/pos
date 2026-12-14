<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Product;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * استيراد الأصناف من ملف CSV (يمكن حفظ ملف Excel بصيغة CSV UTF-8).
 * يقبل رؤوس أعمدة عربية أو إنجليزية، وفاصلة أو فاصلة منقوطة أو Tab.
 * الصنف الموجود (بالباركود، أو بالاسم إن لم يكن له باركود) يُحدَّث، وغير الموجود يُنشأ.
 * الكمية تُسجَّل رصيداً افتتاحياً للأصناف الجديدة فقط، فلا تتضاعف الأرصدة عند إعادة الاستيراد.
 */
class ProductImportService
{
    /** اسم الحقل => أسماء الأعمدة المقبولة (بعد التوحيد: أحرف صغيرة بلا مسافات أو _ أو -) */
    private const ALIASES = [
        'name' => ['name', 'الاسم', 'اسمالصنف', 'الصنف', 'product'],
        'barcode' => ['barcode', 'الباركود', 'باركود'],
        'category' => ['category', 'التصنيف', 'القسم'],
        'unit' => ['unit', 'الوحدة'],
        'by_weight' => ['byweight', 'weighed', 'بالوزن', 'وزن'],
        'cost_price' => ['cost', 'costprice', 'سعرالشراء', 'التكلفة', 'سعرالتكلفة'],
        'retail_price' => ['price', 'retail', 'retailprice', 'سعرالبيع', 'سعرالتجزئة', 'السعر'],
        'wholesale_price' => ['wholesale', 'wholesaleprice', 'سعرالجملة'],
        'min_stock' => ['minstock', 'min', 'حدالتنبيه', 'الحدالأدنى', 'الحدالادنى'],
        'warehouse' => ['warehouse', 'المخزن', 'مخزن'],
        'qty' => ['qty', 'quantity', 'stock', 'openingqty', 'الكمية', 'الرصيد', 'رصيدافتتاحي'],
    ];

    public static function template(): string
    {
        $rows = [
            ['الاسم', 'الباركود', 'التصنيف', 'الوحدة', 'بالوزن', 'سعر الشراء', 'سعر البيع', 'سعر الجملة', 'حد التنبيه', 'الكمية', 'المخزن'],
            ['حليب 1 لتر', '6281000000011', 'ألبان', 'قطعة', 'لا', '4', '5.5', '5', '10', '60', 'المخزن الرئيسي'],
            ['بندورة', '', 'خضار', 'كغم', 'نعم', '2.5', '3.5', '3', '5', '40', 'المخزن الرئيسي'],
        ];

        $out = "\xEF\xBB\xBF";   // BOM ليفتحه Excel بالعربية صحيحاً

        foreach ($rows as $r) {
            $out .= implode(',', array_map(fn ($c) => '"' . str_replace('"', '""', $c) . '"', $r)) . "\r\n";
        }

        return $out;
    }

    private function normalize(string $header): string
    {
        $h = mb_strtolower(trim(str_replace("\xEF\xBB\xBF", '', $header)));

        return str_replace([' ', '_', '-', '.'], '', $h);
    }

    private function number(?string $v): ?float
    {
        if ($v === null) {
            return null;
        }

        $v = trim($v);

        if ($v === '') {
            return null;
        }

        $v = strtr($v, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٫' => '.']);
        $v = str_replace(['₪', ' ', "\u{00A0}"], '', $v);

        if (str_contains($v, ',') && ! str_contains($v, '.')) {
            $v = str_replace(',', '.', $v);       // 3,5 => 3.5
        } else {
            $v = str_replace(',', '', $v);        // 1,250.50 => 1250.50
        }

        return is_numeric($v) ? (float) $v : NAN;
    }

    private function bool(?string $v): bool
    {
        return in_array(mb_strtolower(trim((string) $v)), ['1', 'yes', 'y', 'true', 'نعم', 'وزن', 'x'], true);
    }

    /** @return array{created:int,updated:int,skipped:int,stock_ignored:int,errors:array<int,string>} */
    public function import(string $path, bool $generateBarcodes = false): array
    {
        if (! is_file($path)) {
            throw new RuntimeException('ملف الاستيراد غير موجود');
        }

        $content = (string) file_get_contents($path);
        $content = str_replace("\xEF\xBB\xBF", '', $content);

        if (! mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1256');   // CSV المحفوظ من Excel عربي قديم
        }

        $firstLine = strtok($content, "\r\n") ?: '';
        $delimiter = collect([',', ';', "\t"])->sortByDesc(fn ($d) => substr_count($firstLine, $d))->first();

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $content);
        rewind($stream);

        $headerRow = fgetcsv($stream, 0, $delimiter);

        if (! $headerRow) {
            throw new RuntimeException('الملف فارغ');
        }

        $columns = [];

        foreach ($headerRow as $i => $h) {
            $n = $this->normalize((string) $h);

            foreach (self::ALIASES as $field => $aliases) {
                if (in_array($n, array_map(fn ($a) => $this->normalize($a), $aliases), true) && ! isset($columns[$field])) {
                    $columns[$field] = $i;
                }
            }
        }

        if (! isset($columns['name'])) {
            throw new RuntimeException('لم أجد عمود اسم الصنف (الاسم / name) في الصف الأول من الملف');
        }

        $result = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'stock_ignored' => 0, 'errors' => []];
        $warehouse = Warehouse::defaultOrCreate();
        $line = 1;

        while (($row = fgetcsv($stream, 0, $delimiter)) !== false) {
            $line++;

            if (count(array_filter($row, fn ($c) => trim((string) $c) !== '')) === 0) {
                continue;   // صف فارغ
            }

            $get = fn (string $f) => isset($columns[$f]) ? trim((string) ($row[$columns[$f]] ?? '')) : '';

            try {
                $outcome = DB::transaction(fn () => $this->row($get, isset($columns['qty']), $warehouse->id, $generateBarcodes));
            } catch (RuntimeException $e) {
                $result['skipped']++;

                if (count($result['errors']) < 30) {
                    $result['errors'][] = "سطر {$line}: " . $e->getMessage();
                }

                continue;
            } catch (Throwable $e) {
                $result['skipped']++;

                if (count($result['errors']) < 30) {
                    $result['errors'][] = "سطر {$line}: خطأ غير متوقع (" . $e->getMessage() . ')';
                }

                continue;
            }

            $result[$outcome['status']]++;
            $result['stock_ignored'] += $outcome['stock_ignored'] ? 1 : 0;
        }

        fclose($stream);

        return $result;
    }

    /** @return array{status:string,stock_ignored:bool} */
    private function row(callable $get, bool $hasQty, int $warehouseId, bool $generateBarcodes = false): array
    {
        $name = $get('name');

        if ($name === '') {
            throw new RuntimeException('اسم الصنف فارغ');
        }

        $barcode = $get('barcode') ?: null;

        $whName = $get('warehouse');
        $wid = $warehouseId;

        if ($whName !== '') {
            $wh = Warehouse::where('name', $whName)->first();

            if (! $wh) {
                throw new RuntimeException("المخزن غير موجود: «{$whName}» (أنشئه أولاً من شاشة المخازن)");
            }

            $wid = $wh->id;
        }

        $numbers = [];

        foreach (['cost_price', 'retail_price', 'wholesale_price', 'min_stock', 'qty'] as $f) {
            $n = $this->number($get($f));

            if ($n !== null && (is_nan($n) || $n < 0)) {
                throw new RuntimeException("قيمة غير صالحة في عمود {$f}: «" . $get($f) . '»');
            }

            $numbers[$f] = $n;
        }

        $product = $barcode
            ? Product::where('barcode', $barcode)->first()
            : Product::where('name', $name)->first();

        if (! $product && $numbers['retail_price'] === null) {
            throw new RuntimeException('سعر البيع مطلوب للصنف الجديد');
        }

        $retail = $numbers['retail_price'] ?? (float) $product?->retail_price;

        if ($numbers['wholesale_price'] !== null && $numbers['wholesale_price'] > 0 && $numbers['wholesale_price'] > $retail) {
            throw new RuntimeException('سعر الجملة أكبر من سعر البيع');
        }

        $data = ['name' => $name];

        if ($barcode) {
            $data['barcode'] = $barcode;
        }

        if ($whName !== '') {
            $data['warehouse_id'] = $wid;
        }

        if ($numbers['retail_price'] !== null) {
            $data['retail_price'] = $numbers['retail_price'];
        }

        foreach (['cost_price', 'wholesale_price', 'min_stock'] as $f) {
            if ($numbers[$f] !== null) {
                $data[$f] = $numbers[$f];
            }
        }

        $byWeight = $get('by_weight') !== '' ? $this->bool($get('by_weight')) : null;

        if ($byWeight !== null) {
            $data['sold_by_weight'] = $byWeight;
        }

        if ($get('unit') !== '') {
            $data['unit'] = $get('unit');
        } elseif (! $product) {
            $data['unit'] = $byWeight ? 'كغم' : 'قطعة';
        }

        if ($get('category') !== '') {
            $data['category_id'] = Category::firstOrCreate(['name' => $get('category')])->id;
        }

        if ($product) {
            $product->update($data);

            return ['status' => 'updated', 'stock_ignored' => $hasQty && ($numbers['qty'] ?? 0) > 0];
        }

        if (! $barcode && $generateBarcodes) {
            $data['barcode'] = app(InternalBarcode::class)->generate();
        }

        $data['warehouse_id'] ??= $warehouseId;

        $product = Product::create($data + ['cost_price' => 0, 'min_stock' => 0]);

        if (($numbers['qty'] ?? 0) > 0) {
            app(StockService::class)->adjust($product->id, (int) $product->warehouse_id, (float) $numbers['qty'], 'opening', 'استيراد أصناف');
        }

        return ['status' => 'created', 'stock_ignored' => false];
    }
}
