<?php

namespace App\Filament\Management\Resources\Banks\Pages;

use App\Filament\Management\Resources\Banks\BankResource;
use Filament\Resources\Pages\CreateRecord;

class CreateBank extends CreateRecord
{
    protected static string $resource = BankResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return BankResource::prepare($data);
    }
}
