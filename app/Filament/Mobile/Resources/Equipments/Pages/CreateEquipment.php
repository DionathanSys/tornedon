<?php

namespace App\Filament\Mobile\Resources\Equipments\Pages;

use App\Filament\Mobile\Resources\Equipments\EquipmentResource;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;

class CreateEquipment extends CreateRecord
{
    protected static string $resource = EquipmentResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['company_id'] = Filament::getTenant()->id;
        $data['created_by'] = Filament::auth()->id();

        return $data;
    }
}
