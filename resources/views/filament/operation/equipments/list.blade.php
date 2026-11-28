@php
    $records = $this->records;
    $canCreate = $this->getResource()::canCreate();
@endphp
<x-operation.page title="Equipamentos">
    <x-operation.panel>
        <x-mary-input wire:model.live.debounce.300ms="search" placeholder="Buscar descrição, proprietário, placa ou série" icon="o-magnifying-glass" clearable aria-label="Buscar equipamentos" />
        <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
            <x-operation.search-select label="Proprietário" wire:model.live="ownerId" :options="$this->equipmentOwnerOptions()" offline />
            <x-mary-select label="Tipo" wire:model.live="type" :options="$this->equipmentTypeOptions()" placeholder="Todos os tipos" />
        </div>
    </x-operation.panel>
    <div class="overflow-hidden rounded-box border border-base-300 bg-base-100 [&_hr]:border-base-300">
        @forelse ($records as $record)
            <x-operation.record-item :record="$record" :title="$record['title']" :subtitle="$record['subtitle']" :status="$record['status']" :details="$record['details']" icon="o-wrench" />
        @empty
            <x-mary-alert title="Nenhum equipamento encontrado." icon="o-inbox" class="bg-base-200" />
        @endforelse
    </div>
    <x-operation.pagination :paginator="$records" />
    @if ($canCreate)
        <x-operation.fab label="Novo equipamento" method="openCreate" />
        <x-operation.bottom-sheet wire:model="showCreate" title="Novo equipamento">
            @if ($showCreate)
                <x-mary-form wire:submit="create" no-separator>
                    @include('filament.operation.equipments.form-fields', ['editing' => false])
                    <x-slot:actions>
                        <x-mary-button label="Voltar" @click="$wire.showCreate = false" />
                        <x-mary-button label="Criar" class="btn-primary" type="submit" spinner="create" />
                    </x-slot:actions>
                </x-mary-form>
            @endif
        </x-operation.bottom-sheet>
    @endif
</x-operation.page>
