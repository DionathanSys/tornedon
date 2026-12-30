<x-filament-panels::page>
    <form wire:submit="save">
        {{ $this->form }}

        @if ($this->canSaveCompany())
        <div style="margin-top: 1rem;">
            <x-filament::button type="submit" wire:loading.attr="disabled">
                Salvar Configurações
            </x-filament::button>
        </div>
        @endif
    </form>
    <x-filament-actions::modals />
</x-filament-panels::page>
