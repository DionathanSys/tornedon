<?php

namespace App\Filament\Operation\Concerns;

use App\Enum\Equipment\Type;
use App\Filament\Operation\OperationModules;
use App\Filament\Operation\Resources\Equipments\EquipmentResource;
use App\Models\Equipment;
use App\Models\Partner;
use App\Services\Equipment\EquipmentService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

trait HasEquipmentForm
{
    public array $data = [];

    protected function initializeEquipmentForm(?Equipment $record = null): void
    {
        $this->data = [
            'owner_id' => $record?->owner_id,
            'name' => $record?->name ?? '',
            'type' => $record?->type?->value ?? '',
            'placa' => $record?->placa ?? '',
            'mark' => $record?->mark ?? '',
            'model' => $record?->model ?? '',
            'serial_number' => $record?->serial_number ?? '',
        ];
    }

    public function equipmentOwnerOptions(): array
    {
        abort_unless(OperationModules::allows('equipments'), 403);

        return Partner::query()
            ->whereHas('companies', fn ($query) => $query->where('companies.id', Filament::getTenant()->getKey()))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->toArray();
    }

    public function equipmentTypeOptions(): array
    {
        return collect(Type::toSelectArray())
            ->map(fn ($name, $id): array => ['id' => $id, 'name' => $name])
            ->values()->all();
    }

    protected function equipmentPayload(?Equipment $record = null): array
    {
        $this->resetValidation();
        $data = $this->data;
        if ($record) {
            $data['owner_id'] = $record->owner_id;
        }
        foreach (['name', 'placa', 'mark', 'model', 'serial_number'] as $field) {
            if (is_string($data[$field] ?? null)) {
                $data[$field] = trim($data[$field]);
                $data[$field] = $data[$field] === '' ? null : $data[$field];
            }
        }
        $companyId = Filament::getTenant()->getKey();
        $vehicle = in_array($data['type'] ?? null, [Type::CAR->value, Type::TRUCK->value], true);

        return Validator::make(['data' => $data], [
            'data.owner_id' => [$record ? 'nullable' : 'required', 'integer', Rule::exists('company_partner', 'partner_id')->where('company_id', $companyId)],
            'data.name' => ['required', 'string', 'max:255'],
            'data.type' => ['required', Rule::enum(Type::class)],
            'data.placa' => [$vehicle ? 'required' : 'nullable', 'string', 'max:7'],
            'data.mark' => ['nullable', 'string', 'max:255'],
            'data.model' => ['nullable', 'string', 'max:255'],
            'data.serial_number' => [
                'nullable', 'string', 'max:255',
                Rule::unique('equipments', 'serial_number')
                    ->where('company_id', $companyId)
                    ->where('name', $data['name'] ?? null)
                    ->where('owner_id', $data['owner_id'] ?? null)
                    ->ignore($record?->id),
            ],
        ], [
            'data.owner_id.exists' => 'Selecione um proprietário desta empresa.',
            'data.serial_number.unique' => 'Já existe um equipamento com este número de série, descrição e proprietário nesta empresa.',
        ])->validate()['data'];
    }

    protected function storeEquipment(): ?Equipment
    {
        abort_unless(OperationModules::allows('equipments') && EquipmentResource::canCreate(), 403);
        $service = app(EquipmentService::class);
        $record = $service->create([
            ...$this->equipmentPayload(),
            'company_id' => Filament::getTenant()->getKey(),
            'created_by' => Auth::id(),
        ]);
        if ($service->hasError() || ! $record) {
            $this->serviceFailed($service);

            return null;
        }
        $this->success('Equipamento cadastrado com sucesso.');

        return $record;
    }
}
