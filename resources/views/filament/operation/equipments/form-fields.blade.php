<div class="space-y-4">
    <x-operation.search-select label="Proprietário" wire:model="data.owner_id" :options="$this->equipmentOwnerOptions()" :disabled="$editing" offline />
    <x-mary-input label="Descrição" wire:model="data.name" placeholder="Ex.: Caminhão 01" maxlength="255" required />
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <x-mary-select label="Tipo" wire:model.live="data.type" :options="$this->equipmentTypeOptions()" placeholder="Selecione o tipo" required />
        @if (in_array($data['type'] ?? '', ['car', 'truck'], true))
            <x-mary-input label="Placa" wire:model="data.placa" placeholder="ABC1234 ou ABC1D34" maxlength="7" required />
        @endif
        <x-mary-input label="Marca" wire:model="data.mark" maxlength="255" />
        <x-mary-input label="Modelo" wire:model="data.model" maxlength="255" />
        <x-mary-input label="Número de série" wire:model="data.serial_number" maxlength="255" />
    </div>
</div>
