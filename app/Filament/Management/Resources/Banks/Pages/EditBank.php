<?php

namespace App\Filament\Management\Resources\Banks\Pages;

use App\Filament\Management\Resources\Banks\BankResource;
use Filament\Resources\Pages\EditRecord;

class EditBank extends EditRecord
{
    protected static string $resource = BankResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return BankResource::prepare($data, $this->record);
    }
}
