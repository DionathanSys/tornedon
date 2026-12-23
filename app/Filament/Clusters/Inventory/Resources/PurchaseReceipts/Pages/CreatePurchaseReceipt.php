<?php

namespace App\Filament\Clusters\Inventory\Resources\PurchaseReceipts\Pages;

use App\Filament\Clusters\Inventory\Resources\PurchaseReceipts\PurchaseReceiptResource;
use App\Services\PurchaseReceipt\PurchaseReceiptService;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreatePurchaseReceipt extends CreateRecord
{
    protected static string $resource = PurchaseReceiptResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return app(PurchaseReceiptService::class)->save($data, Filament::auth()->user(), Filament::getTenant());
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
