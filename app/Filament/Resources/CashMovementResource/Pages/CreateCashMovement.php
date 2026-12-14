<?php

namespace App\Filament\Resources\CashMovementResource\Pages;

use App\Filament\Resources\CashMovementResource;
use App\Services\CashMovementService;
use Filament\Notifications\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateCashMovement extends CreateRecord
{
    protected static string $resource = CashMovementResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $data['user_id'] = auth()->id();
        $data['shift_id'] = $data['shift_id'] ?: null;

        return app(CashMovementService::class)->record($data);
    }

    protected function getCreatedNotification(): ?Notification
    {
        return Notification::make()
            ->success()
            ->title('تم تسجيل السند ' . $this->record->number)
            ->actions([
                Action::make('print')->label('طباعة السند')
                    ->url(route('cash-vouchers.show', $this->record) . '?autoprint=1', shouldOpenInNewTab: true),
            ]);
    }
}
