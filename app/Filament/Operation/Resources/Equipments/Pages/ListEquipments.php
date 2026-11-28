<?php

namespace App\Filament\Operation\Resources\Equipments\Pages;

use App\Enum\Equipment\Type;
use App\Filament\Operation\Concerns\HasEquipmentForm;
use App\Filament\Operation\Concerns\HasOperationFeedback;
use App\Filament\Operation\Concerns\HasOperationResourcePage;
use App\Filament\Operation\Resources\Equipments\EquipmentResource;
use App\Models\Equipment;
use Filament\Resources\Pages\Page;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;
use Livewire\WithPagination;

class ListEquipments extends Page
{
    use HasEquipmentForm, HasOperationFeedback, HasOperationResourcePage, WithPagination;

    protected static string $resource = EquipmentResource::class;

    protected string $view = 'filament.operation.equipments.list';

    public string $search = '';

    public ?string $type = null;

    public int|string|null $ownerId = null;

    public bool $showCreate = false;

    public function getTitle(): string
    {
        return 'Equipamentos';
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedType(): void
    {
        $this->resetPage();
    }

    public function updatedOwnerId(): void
    {
        $this->resetPage();
    }

    public function getRecordsProperty(): LengthAwarePaginator
    {
        $this->validate([
            'type' => ['nullable', Rule::enum(Type::class)],
            'ownerId' => ['nullable', 'integer'],
        ]);

        return EquipmentResource::getEloquentQuery()->with('owner')
            ->when(filled($this->search), fn (Builder $query) => $query->where(function (Builder $query): void {
                $search = '%'.$this->search.'%';
                $query->where('name', 'like', $search)
                    ->orWhere('placa', 'like', $search)
                    ->orWhere('serial_number', 'like', $search)
                    ->orWhere('mark', 'like', $search)
                    ->orWhere('model', 'like', $search)
                    ->orWhereHas('owner', fn (Builder $query) => $query->where('name', 'like', $search));
            }))
            ->when(filled($this->type), fn (Builder $query) => $query->where('type', $this->type))
            ->when(filled($this->ownerId), fn (Builder $query) => $query->where('owner_id', $this->ownerId))
            ->orderByDesc('id')->paginate(15)
            ->through(fn (Equipment $record): array => [
                'id' => $record->id,
                'title' => $record->name,
                'subtitle' => $record->owner?->name ?? 'Sem proprietário',
                'status' => $record->type?->description() ?? 'Sem tipo',
                'details' => array_filter([$record->identifier, trim($record->mark.' '.$record->model)]),
                'url' => EquipmentResource::getUrl('edit', ['record' => $record]),
            ]);
    }

    public function openCreate(): void
    {
        abort_unless(EquipmentResource::canCreate(), 403);
        $this->resetValidation();
        $this->initializeEquipmentForm();
        $this->showCreate = true;
    }

    public function create(): void
    {
        abort_unless($this->showCreate, 403);
        if ($record = $this->storeEquipment()) {
            $this->showCreate = false;
            $this->redirect(EquipmentResource::getUrl('edit', ['record' => $record]), navigate: true);
        }
    }
}
