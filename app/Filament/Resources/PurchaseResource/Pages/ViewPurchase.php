<?php

namespace App\Filament\Resources\PurchaseResource\Pages;

use App\Filament\Resources\PurchaseResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

class ViewPurchase extends ViewRecord
{
    protected static string $resource = PurchaseResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('labels')
                ->label('طباعة ملصقات الأصناف')
                ->icon('heroicon-o-qr-code')
                ->color('gray')
                ->visible(fn () => auth()->user()?->can('products.manage') ?? false)
                ->url(fn () => $this->record->labelsUrl())
                ->openUrlInNewTab(),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['items'] = $this->record->items->map(fn ($i) => [
            'product_id' => $i->product_id,
            'quantity' => (float) $i->quantity,
            'unit_cost' => (float) $i->unit_cost,
            'warehouse_id' => $i->warehouse_id,
        ])->all();

        return $data;
    }
}
