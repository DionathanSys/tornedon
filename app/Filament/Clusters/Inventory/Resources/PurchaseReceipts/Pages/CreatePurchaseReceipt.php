<?php

namespace App\Filament\Clusters\Inventory\Resources\PurchaseReceipts\Pages;

use App\Filament\Clusters\Inventory\Resources\PurchaseReceipts\PurchaseReceiptResource;
use App\Services\PurchaseReceipt\PurchaseReceiptService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreatePurchaseReceipt extends CreateRecord
{
    protected static string $resource = PurchaseReceiptResource::class;

    protected static bool $canCreateAnother = false;

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->label('Salvar rascunho')->icon('heroicon-o-document-check');
    }

    protected function handleRecordCreation(array $data): Model
    {
        return app(PurchaseReceiptService::class)->save($data, Filament::auth()->user(), Filament::getTenant());
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
