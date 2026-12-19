<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\RequiresPermission;
use App\Filament\Resources\CategoryResource\Pages;
use App\Models\Category;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class CategoryResource extends Resource
{
    use RequiresPermission;

    protected static string $permission = 'products.manage';

    protected static ?string $model = Category::class;
    protected static ?string $navigationIcon = 'heroicon-o-tag';
    protected static ?string $navigationGroup = 'المخزون';
    protected static ?string $modelLabel = 'تصنيف';
    protected static ?string $pluralModelLabel = 'التصنيفات';
    protected static ?int $navigationSort = 7;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('name')->label('اسم التصنيف')->required()->maxLength(255)
                ->unique(ignoreRecord: true),
            Forms\Components\Select::make('feeder_warehouse_id')->label('مخزن التغذية لأصناف هذا التصنيف')
                ->relationship('feederWarehouse', 'name')->searchable()->preload()
                ->helperText('إذا نفد رصيد صنف من هذا التصنيف في مخزنه يُسحب الباقي من هذا المخزن عند البيع (يمكن تخصيص صنف بمخزن آخر من بياناته).'),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('feederWarehouse')->withCount('products'))
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('التصنيف')->searchable()->weight('bold'),
                Tables\Columns\TextColumn::make('products_count')->label('عدد الأصناف'),
                Tables\Columns\TextColumn::make('feederWarehouse.name')->label('مخزن التغذية')->placeholder('—'),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make()->hidden(fn ($record) => $record->products()->exists()),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageCategories::route('/')];
    }
}
