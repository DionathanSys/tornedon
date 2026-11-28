<?php

namespace App\Filament\Operation\Resources\Equipments\Pages;

use App\Filament\Operation\Concerns\HasEquipmentForm;
use App\Filament\Operation\Concerns\HasOperationActions;
use App\Filament\Operation\Concerns\HasOperationFeedback;
use App\Filament\Operation\Concerns\HasOperationResourcePage;
use App\Filament\Operation\Resources\Equipments\EquipmentResource;
use App\Services\Equipment\EquipmentService;
use Filament\Resources\Pages\Page;
use Livewire\Attributes\Locked;

class EditEquipment extends Page
{
    use HasEquipmentForm, HasOperationActions, HasOperationFeedback, HasOperationResourcePage;

    protected static string $resource = EquipmentResource::class;

    protected string $view = 'filament.operation.equipments.edit';

    #[Locked]
    public $record;

    public function getTitle(): string
    {
        return 'Equipamento #'.$this->record->id;
    }

    public function mount(int|string $record): void
    {
        $this->record = EquipmentResource::getEloquentQuery()->findOrFail($record);
        abort_unless(EquipmentResource::canEdit($this->record), 403);
        $this->initializeEquipmentForm($this->record);
    }

    public function hydrate(): void
    {
        $this->record = EquipmentResource::getEloquentQuery()->findOrFail($this->record->id);
        abort_unless(EquipmentResource::canEdit($this->record), 403);
    }

    public function save(): void
    {
        $this->record = EquipmentResource::getEloquentQuery()->findOrFail($this->record->id);
        abort_unless(EquipmentResource::canEdit($this->record), 403);
        $service = app(EquipmentService::class);
        $record = $service->update($this->record, $this->equipmentPayload($this->record));
        if ($service->hasError() || ! $record) {
            $this->serviceFailed($service);

            return;
        }
        $this->record = $record;
        $this->initializeEquipmentForm($record);
        $this->success('Equipamento atualizado com sucesso.');
    }

    protected function getOperationActions(): array
    {
        return [
            ['label' => 'Lista', 'icon' => 'o-arrow-left', 'url' => EquipmentResource::getUrl()],
            ['label' => 'Salvar', 'icon' => 'o-check', 'method' => 'save', 'primary' => true],
        ];
    }
}
