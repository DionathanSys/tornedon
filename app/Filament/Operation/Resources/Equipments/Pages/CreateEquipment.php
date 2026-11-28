<?php

namespace App\Filament\Operation\Resources\Equipments\Pages;

use App\Filament\Operation\Concerns\HasEquipmentForm;
use App\Filament\Operation\Concerns\HasOperationFeedback;
use App\Filament\Operation\Concerns\HasOperationResourcePage;
use App\Filament\Operation\Resources\Equipments\EquipmentResource;
use Filament\Resources\Pages\Page;

class CreateEquipment extends Page
{
    use HasEquipmentForm, HasOperationFeedback, HasOperationResourcePage;

    protected static string $resource = EquipmentResource::class;

    protected string $view = 'filament.operation.equipments.create';

    public function getTitle(): string
    {
        return 'Novo equipamento';
    }

    public function mount(): void
    {
        abort_unless(EquipmentResource::canCreate(), 403);
        $this->initializeEquipmentForm();
    }

    public function create(): void
    {
        if ($record = $this->storeEquipment()) {
            $this->redirect(EquipmentResource::getUrl('edit', ['record' => $record]), navigate: true);
        }
    }
}
