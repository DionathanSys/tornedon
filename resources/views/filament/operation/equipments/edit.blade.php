<x-operation.page :title="$this->getTitle()" :subtitle="$record->name">
    <x-operation.panel title="Dados do equipamento">
        <x-mary-form wire:submit="save" no-separator>
            @include('filament.operation.equipments.form-fields', ['editing' => true])
        </x-mary-form>
    </x-operation.panel>
    {{ $this->getFooter() }}
</x-operation.page>
