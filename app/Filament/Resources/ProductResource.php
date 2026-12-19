<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\RequiresPermission;
use App\Filament\Resources\ProductResource\Pages;
use App\Filament\Support\Ledger;
use App\Models\Product;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use App\Http\Controllers\LabelController;
use App\Models\Warehouse;
use App\Services\InternalBarcode;
use App\Services\ProductWarehouseService;
use RuntimeException;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ProductResource extends Resource
{
    use RequiresPermission;

    protected static string $permission = 'products.manage';

    protected static ?string $model = Product::class;
    protected static ?string $navigationIcon = 'heroicon-o-cube';
    protected static ?string $navigationGroup = 'المخزون';
    protected static ?string $modelLabel = 'صنف';
    protected static ?string $pluralModelLabel = 'الأصناف';
    protected static ?int $navigationSort = 2;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('بيانات الصنف')->schema([
                Forms\Components\TextInput::make('name')->label('اسم الصنف')->required()->maxLength(255),
                Forms\Components\TextInput::make('barcode')->label('الباركود')->unique(ignoreRecord: true)->maxLength(255)
                    ->suffixAction(
                        Forms\Components\Actions\Action::make('generate')
                            ->icon('heroicon-o-sparkles')
                            ->tooltip('توليد باركود داخلي')
                            ->action(fn (Forms\Set $set) => $set('barcode', app(InternalBarcode::class)->generate()))
                    )
                    ->helperText('اتركه فارغاً أو اضغط ✨ لتوليد باركود داخلي (للخضار والمخبوزات)'),
                Forms\Components\Select::make('category_id')->label('التصنيف')
                    ->relationship('category', 'name')->searchable()->preload()
                    ->createOptionForm([
                        Forms\Components\TextInput::make('name')->label('اسم التصنيف')->required()->unique('categories', 'name'),
                    ]),
                Forms\Components\Select::make('warehouse_id')->label('المخزن')
                    ->relationship('warehouse', 'name')->searchable()->preload()->required()
                    ->default(fn () => Warehouse::defaultOrCreate()->id)
                    ->helperText('المخزن الذي يُباع منه الصنف. تغييره من هنا لا ينقل الرصيد؛ للنقل استخدم «نقل إلى مخزن» من القائمة.'),
                Forms\Components\Select::make('feeder_warehouse_id')->label('مخزن التغذية (اختياري)')
                    ->relationship('feederWarehouse', 'name')->searchable()->preload()
                    ->helperText('إذا نفد رصيد الصنف في مخزنه يُسحب الباقي تلقائياً من هذا المخزن عند البيع. اتركه فارغاً لاستخدام إعداد التصنيف.'),
                Forms\Components\TextInput::make('opening_qty')->label('الكمية الافتتاحية في هذا المخزن')
                    ->numeric()->step(0.001)->minValue(0)->default(0)
                    ->visible(fn (string $operation) => $operation === 'create'),
                Forms\Components\TextInput::make('unit')->label('وحدة القياس')->default('قطعة')->required(),
                Forms\Components\Toggle::make('sold_by_weight')->label('يُباع بالوزن (كميات عشرية)'),
                Forms\Components\Toggle::make('is_active')->label('فعّال')->default(true),
            ])->columns(2),

            Forms\Components\Section::make('الأسعار والتنبيه')->schema([
                Forms\Components\TextInput::make('cost_price')->label('سعر التكلفة (₪)')->numeric()->step(0.01)->minValue(0)->default(0)->required(),
                Forms\Components\TextInput::make('retail_price')->label('سعر التجزئة (₪)')->numeric()->step(0.01)->minValue(0)->required(),
                Forms\Components\TextInput::make('wholesale_price')->label('سعر الجملة (₪)')->numeric()->step(0.01)->minValue(0)
                    ->lte('retail_price')
                    ->helperText('اتركه فارغاً ليُباع لعملاء الجملة بسعر التجزئة'),
                Forms\Components\TextInput::make('min_stock')->label('حد التنبيه (الحد الأدنى)')->numeric()->step(0.001)->minValue(0)->default(0),
            ])->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['warehouse', 'feederWarehouse', 'category', 'stocks.warehouse']))
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('الصنف')->searchable()->sortable()->weight('bold'),
                Tables\Columns\TextColumn::make('barcode')->label('الباركود')->searchable()->placeholder('—')->toggleable(),
                Tables\Columns\TextColumn::make('category.name')->label('التصنيف')->placeholder('—')->sortable(),
                Tables\Columns\TextColumn::make('warehouse.name')->label('المخزن')->badge()->color('info')->placeholder('—')->sortable(),
                Tables\Columns\TextColumn::make('retail_price')->label('التجزئة')->sortable()
                    ->formatStateUsing(fn ($state) => Ledger::money($state)),
                Tables\Columns\TextColumn::make('stock')->label('إجمالي المخزون')->sortable()
                    ->formatStateUsing(fn ($state, $record) => rtrim(rtrim(number_format((float) $state, 3, '.', ''), '0'), '.') . ' ' . $record->unit)
                    ->color(fn ($record) => $record->isLowStock() ? 'danger' : null),
                Tables\Columns\TextColumn::make('feederWarehouse.name')->label('مخزن التغذية')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('stock_by_warehouse')->label('الأرصدة حسب المخزن')
                    ->state(fn ($record) => $record->stocks
                        ->filter(fn ($s) => (float) $s->quantity != 0)
                        ->map(fn ($s) => ($s->warehouse?->name ?? '؟') . ': ' . rtrim(rtrim(number_format((float) $s->quantity, 3, '.', ''), '0'), '.'))
                        ->implode(' | ') ?: '—')
                    ->wrap()->toggleable(),
                Tables\Columns\IconColumn::make('is_active')->label('فعّال')->boolean(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('category_id')->label('التصنيف')->relationship('category', 'name'),
                Tables\Filters\SelectFilter::make('warehouse_id')->label('المخزن')->relationship('warehouse', 'name'),
                Tables\Filters\Filter::make('low_stock')->label('تحت حد التنبيه')->toggle()
                    ->query(fn (Builder $q) => $q->whereColumn('stock', '<=', 'min_stock')),
                Tables\Filters\TernaryFilter::make('is_active')->label('الحالة')->trueLabel('فعّال')->falseLabel('غير فعّال'),
            ])
            ->actions([
                Tables\Actions\Action::make('gen_barcode')
                    ->label('توليد باركود')
                    ->icon('heroicon-o-sparkles')
                    ->color('gray')
                    ->visible(fn ($record) => blank($record->barcode))
                    ->action(function ($record) {
                        app(InternalBarcode::class)->assignMissing([$record]);
                        Notification::make()->title('تم توليد الباركود: ' . $record->barcode)->success()->send();
                    }),
                Tables\Actions\Action::make('label')
                    ->label('ملصق')
                    ->icon('heroicon-o-qr-code')
                    ->color('gray')
                    ->visible(fn ($record) => filled($record->barcode))
                    ->url(fn ($record) => route('labels.print', ['items' => [$record->id => 1]]))
                    ->openUrlInNewTab(),
                Tables\Actions\EditAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkAction::make('move_warehouse')
                    ->label('نقل إلى مخزن')
                    ->icon('heroicon-o-arrow-path-rounded-square')
                    ->deselectRecordsAfterCompletion()
                    ->modalHeading('نقل الأصناف المحددة إلى مخزن آخر')
                    ->form([
                        Forms\Components\Select::make('warehouse_id')->label('المخزن الجديد')
                            ->options(fn () => Warehouse::where('is_active', true)->orderBy('name')->pluck('name', 'id'))
                            ->required(),
                        Forms\Components\Toggle::make('with_stock')->label('نقل أرصدتها الحالية إلى المخزن الجديد أيضاً')->default(true),
                    ])
                    ->action(function (Collection $records, array $data) {
                        $to = Warehouse::findOrFail($data['warehouse_id']);
                        $svc = app(ProductWarehouseService::class);
                        $done = 0;
                        $errors = [];

                        foreach ($records as $product) {
                            try {
                                $svc->move($product, $to, ! empty($data['with_stock']));
                                $done++;
                            } catch (RuntimeException $e) {
                                $errors[] = $product->name . ': ' . $e->getMessage();
                            }
                        }

                        $n = Notification::make()->title("نُقل {$done} صنف إلى {$to->name}")
                            ->body($errors ? implode("\n", array_slice($errors, 0, 5)) : null);
                        $errors ? $n->warning() : $n->success();
                        $n->send();
                    }),
                Tables\Actions\BulkAction::make('set_feeder')
                    ->label('تحديد مخزن التغذية')
                    ->icon('heroicon-o-arrows-pointing-in')
                    ->deselectRecordsAfterCompletion()
                    ->modalHeading('مخزن التغذية للأصناف المحددة')
                    ->form([
                        Forms\Components\Select::make('warehouse_id')->label('مخزن التغذية')
                            ->options(fn () => Warehouse::where('is_active', true)->orderBy('name')->pluck('name', 'id'))
                            ->placeholder('بدون مخزن تغذية (إلغاء الإعداد)'),
                    ])
                    ->action(function (Collection $records, array $data) {
                        foreach ($records as $product) {
                            $product->update(['feeder_warehouse_id' => $data['warehouse_id'] ?: null]);
                        }

                        Notification::make()->title('تم تحديث مخزن التغذية لـ ' . $records->count() . ' صنف')->success()->send();
                    }),
                Tables\Actions\BulkAction::make('assign_barcodes')
                    ->label('توليد باركود داخلي للأصناف بلا باركود')
                    ->icon('heroicon-o-sparkles')
                    ->deselectRecordsAfterCompletion()
                    ->requiresConfirmation()
                    ->action(function (Collection $records) {
                        $n = app(InternalBarcode::class)->assignMissing($records);
                        Notification::make()->title("تم توليد باركود لـ {$n} صنف")->success()->send();
                    }),
                Tables\Actions\BulkAction::make('labels')
                    ->label('طباعة ملصقات باركود')
                    ->icon('heroicon-o-qr-code')
                    ->deselectRecordsAfterCompletion()
                    ->modalHeading('طباعة ملصقات للأصناف المحددة')
                    ->form([
                        Forms\Components\Select::make('size')->label('المقاس')
                            ->options(collect(LabelController::SIZES)->map(fn ($s) => $s['name'])->all())
                            ->default('50x30')->selectablePlaceholder(false)->required(),
                        Forms\Components\TextInput::make('copies')->label('عدد الملصقات لكل صنف')
                            ->numeric()->integer()->minValue(1)->maxValue(200)->default(1)->required(),
                    ])
                    ->action(function (Collection $records, array $data) {
                        $items = $records->take(300)->mapWithKeys(fn ($p) => [$p->id => (int) $data['copies']])->all();

                        return redirect(route('labels.print', ['items' => $items, 'size' => $data['size']]));
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageProducts::route('/')];
    }
}
