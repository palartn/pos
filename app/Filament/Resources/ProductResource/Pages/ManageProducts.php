<?php

namespace App\Filament\Resources\ProductResource\Pages;

use App\Filament\Resources\ProductResource;
use App\Services\ProductImportService;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use App\Services\StockService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ManageProducts extends ManageRecords
{
    protected static string $resource = ProductResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()->label('صنف جديد')
                ->using(function (array $data, string $model) {
                    $qty = (float) ($data['opening_qty'] ?? 0);
                    unset($data['opening_qty']);

                    return DB::transaction(function () use ($data, $model, $qty) {
                        $product = $model::create($data);

                        if ($qty > 0) {
                            app(StockService::class)->adjust($product->id, (int) $product->warehouse_id, $qty, 'opening', 'رصيد افتتاحي عند إنشاء الصنف');
                        }

                        return $product;
                    });
                }),

            Actions\Action::make('import')
                ->label('استيراد من ملف CSV')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('gray')
                ->modalHeading('استيراد الأصناف من ملف CSV')
                ->modalDescription('الأعمدة: الاسم، الباركود، التصنيف، الوحدة، بالوزن، سعر الشراء، سعر البيع، سعر الجملة، حد التنبيه، الكمية، المخزن. '
                    . 'الصنف الموجود (بالباركود) يُحدَّث، وغير الموجود يُنشأ. الكمية تُسجَّل رصيداً افتتاحياً للأصناف الجديدة فقط. '
                    . 'من Excel: احفظ الملف بصيغة CSV UTF-8.')
                ->form([
                    Forms\Components\FileUpload::make('file')
                        ->label('ملف CSV')
                        ->disk('local')->directory('imports')->visibility('private')
                        ->acceptedFileTypes(['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel', 'application/octet-stream'])
                        ->required(),
                    Forms\Components\Toggle::make('generate')
                        ->label('توليد باركود داخلي للأصناف الجديدة التي بلا باركود'),
                ])
                ->action(function (array $data) {
                    $path = Storage::disk('local')->path($data['file']);

                    try {
                        $r = app(ProductImportService::class)->import($path, ! empty($data['generate']));
                    } catch (Throwable $e) {
                        Notification::make()->title('تعذّر الاستيراد')->body($e->getMessage())->danger()->persistent()->send();

                        return;
                    } finally {
                        Storage::disk('local')->delete($data['file']);
                    }

                    $body = "أُنشئ {$r['created']} صنف، وحُدِّث {$r['updated']}"
                        . ($r['skipped'] ? "، وتعذّر {$r['skipped']} سطر" : '')
                        . ($r['stock_ignored'] ? "\nتجاهلت كمية {$r['stock_ignored']} صنف موجود مسبقاً (الكمية للأصناف الجديدة فقط)" : '')
                        . ($r['errors'] ? "\n" . implode("\n", array_slice($r['errors'], 0, 8)) : '');

                    $n = Notification::make()->title('انتهى الاستيراد')->body($body)->persistent();
                    $r['skipped'] ? $n->warning() : $n->success();
                    $n->send();
                }),

            Actions\Action::make('template')
                ->label('تنزيل نموذج الملف')
                ->icon('heroicon-o-document-arrow-down')
                ->color('gray')
                ->action(fn () => response()->streamDownload(
                    fn () => print (ProductImportService::template()),
                    'products-template.csv',
                    ['Content-Type' => 'text/csv; charset=UTF-8']
                )),
        ];
    }
}
