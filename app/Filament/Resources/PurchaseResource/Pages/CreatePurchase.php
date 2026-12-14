<?php

namespace App\Filament\Resources\PurchaseResource\Pages;

use App\Filament\Resources\PurchaseResource;
use App\Services\PurchaseService;
use Filament\Notifications\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class CreatePurchase extends CreateRecord
{
    protected static string $resource = PurchaseResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(PurchaseService::class)->receive($data);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['data.items' => $e->getMessage()]);
        }
    }

    protected function getCreatedNotification(): ?Notification
    {
        $n = Notification::make()->success()->title('تم حفظ فاتورة الشراء ' . $this->record->invoice_number);

        if (auth()->user()?->can('products.manage')) {
            $n->actions([
                Action::make('labels')->label('طباعة ملصقات بكميات الاستلام')
                    ->url($this->record->labelsUrl(), shouldOpenInNewTab: true),
            ]);
        }

        return $n;
    }
}
