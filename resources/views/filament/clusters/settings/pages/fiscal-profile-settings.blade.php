<x-filament-panels::page>
    @php($profile = $this->savedProfile)
    <x-filament::section heading="Reforma tributária — IBS e CBS">
        <p class="text-sm">Registre a situação confirmada com a contabilidade. As vigências são salvas separadamente do perfil e do ISS.</p>
        @if ($profile?->is_active)
            @foreach ($profile->regimePeriods as $period)
                <div class="flex flex-wrap items-center justify-between gap-2 py-3" wire:key="regime-{{ $period->id }}">
                    <div class="text-sm">
                        <strong>{{ $period->valid_from->format('d/m/Y') }} até {{ $period->valid_until?->format('d/m/Y') ?? 'sem término' }}</strong>
                        · {{ $period->valid_from->isAfter(today()) ? 'Futura' : ($period->valid_until?->isBefore(today()) ? 'Encerrada' : 'Vigente') }}
                        <p>{{ $period->tax_regime->description() }} · {{ $period->ibs_cbs_regime->description() }}</p>
                        <p>{{ $period->notes }}</p>
                    </div>
                    <x-filament::button color="gray" wire:click="editPeriod({{ $period->id }})">Editar</x-filament::button>
                </div>
            @endforeach
            @if ($this->editingPeriodId || \App\Enum\Tax\IbsCbsRegime::optionsFor($profile->tax_regime))
                <form wire:submit="savePeriod" class="space-y-4 pt-4">
                    <strong>{{ $this->editingPeriodId ? 'Editar vigência' : 'Nova vigência · '.$profile->tax_regime->description() }}</strong>
                    {{ $this->regimeForm }}
                    <x-filament::button type="submit" wire:loading.attr="disabled">Salvar vigência</x-filament::button>
                    @if ($this->editingPeriodId)
                        <x-filament::button color="gray" wire:click="editPeriod">Cancelar</x-filament::button>
                    @endif
                </form>
            @else
                <p>O cadastro de vigências não se aplica ao MEI.</p>
            @endif
        @else
            <p>Salve o perfil fiscal abaixo antes de cadastrar uma vigência.</p>
        @endif
    </x-filament::section>
    <x-filament::section heading="Enquadramentos tributários padrões">
        @if ($profile?->is_active)
            <form wire:submit="saveDefaults" class="space-y-4">
                <p class="text-sm">Cadastre os enquadramentos em Configurações → Enquadramentos tributários. Estes padrões atendem aos itens sem exceção específica.</p>
                {{ $this->defaultsForm }}
                <x-filament::button type="submit" wire:loading.attr="disabled">Salvar padrões</x-filament::button>
            </form>
        @else
            <p>Salve o perfil fiscal antes de definir os padrões.</p>
        @endif
    </x-filament::section>
    <form wire:submit="save">
        {{ $this->form }}

        <x-filament-actions::modals />

        <div style="margin-top: 1rem;">
            <x-filament::button type="submit" wire:loading.attr="disabled">
                Salvar Perfil Fiscal
            </x-filament::button>
        </div>
    </form>
</x-filament-panels::page>
