<?php

namespace App\Filament\Pages;

use App\Filament\Support\ProductSelect;
use App\Http\Controllers\LabelController;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Pages\Page;

class BarcodeLabelsPage extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-qr-code';
    protected static ?string $navigationLabel = 'ملصقات الباركود';
    protected static ?string $title = 'طباعة ملصقات الباركود';
    protected static ?string $navigationGroup = 'المخزون';
    protected static ?string $slug = 'barcode-labels';
    protected static ?int $navigationSort = 6;
    protected static string $view = 'filament.pages.barcode-labels';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->can('products.manage') ?? false;
    }

    public function mount(): void
    {
        $this->form->fill([
            'size' => '50x30',
            'price' => true,
            'store' => false,
            'autogen' => false,
            'items' => [['product_id' => null, 'copies' => 1]],
        ]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->statePath('data')
            ->schema([
                Forms\Components\Section::make('إعدادات الملصق')->schema([
                    Forms\Components\Select::make('size')->label('المقاس')
                        ->options(collect(LabelController::SIZES)->map(fn ($s) => $s['name'])->all())
                        ->selectablePlaceholder(false)->live(),
                    Forms\Components\Toggle::make('price')->label('إظهار السعر')->live(),
                    Forms\Components\Toggle::make('store')->label('إظهار اسم المتجر')->live(),
                    Forms\Components\Toggle::make('autogen')->label('توليد باركود داخلي للأصناف التي بلا باركود')->live()
                        ->helperText('يُحفظ الباركود المولَّد في بيانات الصنف'),
                ])->columns(4),

                Forms\Components\Section::make('الأصناف وعدد الملصقات')->schema([
                    Forms\Components\Repeater::make('items')->hiddenLabel()
                        ->schema([
                            ProductSelect::make()->live()->columnSpan(3),
                            Forms\Components\TextInput::make('copies')->label('عدد الملصقات')
                                ->numeric()->integer()->minValue(1)->maxValue(200)->default(1)->required()->live(onBlur: true),
                        ])
                        ->columns(4)->addActionLabel('إضافة صنف')->live(),
                ]),
            ]);
    }

    /** رابط صفحة الطباعة بالاختيار الحالي (null إن لم يُختر صنف) */
    public function labelsUrl(): ?string
    {
        $items = collect($this->data['items'] ?? [])
            ->filter(fn ($i) => ! empty($i['product_id']))
            ->mapWithKeys(fn ($i) => [(int) $i['product_id'] => max(1, (int) ($i['copies'] ?? 1))]);

        if ($items->isEmpty()) {
            return null;
        }

        return route('labels.print', [
            'items' => $items->all(),
            'size' => $this->data['size'] ?? '50x30',
            'price' => ! empty($this->data['price']) ? 1 : 0,
            'store' => ! empty($this->data['store']) ? 1 : 0,
            'autogen' => ! empty($this->data['autogen']) ? 1 : 0,
        ]);
    }
}
