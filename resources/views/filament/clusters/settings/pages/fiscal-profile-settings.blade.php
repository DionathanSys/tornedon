<x-filament-panels::page>
    @assets
        <style>
            .fiscal-settings { display: grid; gap: 1.5rem; }
            .fiscal-settings__stack { display: grid; gap: 1.5rem; }
            .fiscal-settings__copy { margin: 0; font-size: .875rem; line-height: 1.65; color: var(--gray-600); }
            .dark .fiscal-settings__copy { color: var(--gray-400); }
            .fiscal-settings__heading { margin: 0; font-size: .875rem; font-weight: 600; line-height: 1.5; }
            .fiscal-settings__intro { display: grid; gap: .75rem; }
            .fiscal-settings__summary { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem; }
            .fiscal-settings__actions { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem; padding-top: 1.25rem; border-top: 1px solid var(--gray-200); }
            .dark .fiscal-settings__actions { border-color: var(--gray-700); }
            .fiscal-settings__list { display: grid; gap: .75rem; }
            .fiscal-settings__period { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 1rem; padding: 1.25rem; border: 1px solid var(--gray-200); border-radius: .75rem; }
            .dark .fiscal-settings__period { border-color: var(--gray-700); }
            .fiscal-settings__period-copy { display: grid; gap: .5rem; flex: 1 1 16rem; min-width: 0; overflow-wrap: anywhere; }
            .fiscal-settings__notice { padding: 1rem 1.25rem; border-radius: .75rem; background: var(--gray-50); border: 1px dashed var(--gray-300); }
            .dark .fiscal-settings__notice { background: var(--gray-900); border-color: var(--gray-700); }
            .fiscal-settings__tabs { max-width: 100%; overflow-x: auto; }
            .fiscal-settings [x-cloak] { display: none !important; }
            @media (max-width: 640px) {
                .fiscal-settings__actions { align-items: stretch; flex-direction: column; }
            }
        </style>
    @endassets

    @php($profile = $this->savedProfile)

    <div class="fiscal-settings" x-data="{ activeTab: 'profile' }">
        <x-filament::callout
            color="info"
            heading="Como configurar o perfil fiscal"
            description="Comece pelo perfil da empresa. Depois, configure as vigências de IBS e CBS e os enquadramentos padrões, conforme orientação da contabilidade."
            icon="heroicon-o-information-circle"
        >
            <x-slot name="footer">
                <div class="fiscal-settings__intro">
                    <div class="fiscal-settings__summary">
                        <x-filament::badge :color="$profile?->is_active ? 'success' : 'warning'">
                            {{ $profile?->is_active ? 'Perfil fiscal cadastrado' : 'Perfil fiscal pendente' }}
                        </x-filament::badge>
                        @if ($profile?->is_active)
                            <span class="fiscal-settings__heading">Regime salvo: {{ $profile->tax_regime->description() }}</span>
                        @endif
                    </div>
                    <p class="fiscal-settings__copy">Cada aba tem seu próprio botão de salvar. Salvar o perfil fiscal não salva as vigências nem os enquadramentos padrões.</p>
                </div>
            </x-slot>
        </x-filament::callout>

        <div class="fiscal-settings__tabs">
            <x-filament::tabs label="Etapas da configuração fiscal">
                <x-filament::tabs.item
                    id="fiscal-profile-tab" aria-controls="fiscal-profile-panel"
                    alpine-active="activeTab === 'profile'" x-bind:aria-selected="activeTab === 'profile'"
                    x-on:click="activeTab = 'profile'" icon="heroicon-o-building-office"
                >
                    1. Perfil fiscal
                </x-filament::tabs.item>
                <x-filament::tabs.item
                    id="fiscal-periods-tab" aria-controls="fiscal-periods-panel"
                    alpine-active="activeTab === 'periods'" x-bind:aria-selected="activeTab === 'periods'"
                    x-on:click="activeTab = 'periods'" icon="heroicon-o-calendar-days"
                >
                    2. IBS e CBS
                </x-filament::tabs.item>
                <x-filament::tabs.item
                    id="fiscal-defaults-tab" aria-controls="fiscal-defaults-panel"
                    alpine-active="activeTab === 'defaults'" x-bind:aria-selected="activeTab === 'defaults'"
                    x-on:click="activeTab = 'defaults'" icon="heroicon-o-adjustments-horizontal"
                >
                    3. Enquadramentos padrões
                </x-filament::tabs.item>
            </x-filament::tabs>
        </div>

        <div id="fiscal-profile-panel" role="tabpanel" aria-labelledby="fiscal-profile-tab" x-show="activeTab === 'profile'">
            <form wire:submit="save" class="fiscal-settings__stack">
                <p class="fiscal-settings__copy">Defina o regime tributário e revise os impostos aplicáveis à empresa. As configurações de serviços, ISS e emissão por DPS ficam reunidas na seção NFS-e Nacional.</p>
                {{ $this->form }}

                <div class="fiscal-settings__actions">
                    <x-filament::button type="submit" wire:loading.attr="disabled" icon="heroicon-o-check">
                        Salvar perfil fiscal
                    </x-filament::button>
                    <span class="fiscal-settings__copy">Salva somente os dados desta aba, incluindo NFS-e e ISS.</span>
                </div>
            </form>
        </div>

        <div id="fiscal-periods-panel" role="tabpanel" aria-labelledby="fiscal-periods-tab" x-show="activeTab === 'periods'" x-cloak>
            <x-filament::section
                heading="Reforma tributária — IBS e CBS"
                description="Uma vigência define como a empresa recolhe IBS e CBS em um intervalo de datas. Registre a situação confirmada com a contabilidade."
                icon="heroicon-o-calendar-days"
            >
                <div class="fiscal-settings__stack">
                    @if ($profile?->is_active)
                        <div class="fiscal-settings__stack">
                            <div class="fiscal-settings__intro">
                                <h3 class="fiscal-settings__heading">Vigências cadastradas</h3>
                                <p class="fiscal-settings__copy">Para programar uma mudança, informe o fim da vigência anterior e cadastre a próxima a partir do dia seguinte. Os períodos não podem se sobrepor.</p>
                            </div>
                            <div class="fiscal-settings__list">
                                @forelse ($profile->regimePeriods as $period)
                                    <div class="fiscal-settings__period" wire:key="regime-{{ $period->id }}">
                                        <div class="fiscal-settings__period-copy">
                                            <div class="fiscal-settings__summary">
                                                <h4 class="fiscal-settings__heading">{{ $period->valid_from->format('d/m/Y') }} até {{ $period->valid_until?->format('d/m/Y') ?? 'sem término' }}</h4>
                                                <x-filament::badge :color="$period->valid_from->isAfter(today()) ? 'info' : ($period->valid_until?->isBefore(today()) ? 'gray' : 'success')">
                                                    {{ $period->valid_from->isAfter(today()) ? 'Futura' : ($period->valid_until?->isBefore(today()) ? 'Encerrada' : 'Vigente') }}
                                                </x-filament::badge>
                                                @if ($this->editingPeriodId === $period->id)
                                                    <x-filament::badge color="warning">Em edição</x-filament::badge>
                                                @endif
                                            </div>
                                            <p class="fiscal-settings__copy">{{ $period->tax_regime->description() }} · {{ $period->ibs_cbs_regime->description() }}</p>
                                            @if (filled($period->notes))
                                                <p class="fiscal-settings__copy">{{ $period->notes }}</p>
                                            @endif
                                        </div>
                                        <x-filament::button color="gray" icon="heroicon-o-pencil-square" wire:click="editPeriod({{ $period->id }})" wire:loading.attr="disabled" aria-label="Editar vigência de {{ $period->valid_from->format('d/m/Y') }}">
                                            Editar
                                        </x-filament::button>
                                    </div>
                                @empty
                                    <p class="fiscal-settings__copy fiscal-settings__notice">Nenhuma vigência cadastrada. Os períodos salvos serão exibidos aqui para consulta e edição.</p>
                                @endforelse
                            </div>
                        </div>

                        @if ($this->editingPeriodId || \App\Enum\Tax\IbsCbsRegime::optionsFor($profile->tax_regime))
                            <x-filament::section
                                :heading="$this->editingPeriodId ? 'Editar vigência' : 'Cadastrar nova vigência'"
                                :description="$this->editingPeriodId ? 'Altere os dados do período selecionado e salve para confirmar.' : 'O novo período usará o regime salvo no perfil: '.$profile->tax_regime->description().'.'"
                                secondary
                            >
                                <form wire:submit="savePeriod" class="fiscal-settings__stack">
                                    {{ $this->regimeForm }}
                                    <div class="fiscal-settings__actions">
                                        <x-filament::button type="submit" wire:loading.attr="disabled" icon="heroicon-o-check">Salvar vigência</x-filament::button>
                                        @if ($this->editingPeriodId)
                                            <x-filament::button color="gray" wire:click="editPeriod" wire:loading.attr="disabled">Cancelar edição</x-filament::button>
                                        @endif
                                        <span class="fiscal-settings__copy">Esta ação não altera o perfil fiscal nem o ISS.</span>
                                    </div>
                                </form>
                            </x-filament::section>
                        @else
                            <p class="fiscal-settings__copy fiscal-settings__notice">O cadastro de vigências não se aplica ao MEI.</p>
                        @endif
                    @else
                        <div class="fiscal-settings__intro fiscal-settings__notice">
                            <h3 class="fiscal-settings__heading">Primeiro, salve o perfil fiscal</h3>
                            <p class="fiscal-settings__copy">Informe o regime tributário na aba Perfil fiscal e salve. Depois, volte aqui para cadastrar uma vigência.</p>
                            <div><x-filament::button color="gray" x-on:click="activeTab = 'profile'">Configurar perfil fiscal</x-filament::button></div>
                        </div>
                    @endif
                </div>
            </x-filament::section>
        </div>

        <div id="fiscal-defaults-panel" role="tabpanel" aria-labelledby="fiscal-defaults-tab" x-show="activeTab === 'defaults'" x-cloak>
            <x-filament::section
                heading="Enquadramentos tributários padrões"
                description="Escolha o enquadramento padrão de cada atividade. Ele será usado nos itens que não têm uma exceção específica."
                icon="heroicon-o-adjustments-horizontal"
            >
                @if ($profile?->is_active)
                    <form wire:submit="saveDefaults" class="fiscal-settings__stack">
                        <p class="fiscal-settings__copy fiscal-settings__notice">As opções devem ser cadastradas antes em Configurações → Enquadramentos tributários. Depois, selecione abaixo os padrões para a empresa.</p>
                        {{ $this->defaultsForm }}
                        <div class="fiscal-settings__actions">
                            <x-filament::button type="submit" wire:loading.attr="disabled" icon="heroicon-o-check">Salvar padrões</x-filament::button>
                            <span class="fiscal-settings__copy">Salva somente os enquadramentos selecionados nesta aba.</span>
                        </div>
                    </form>
                @else
                    <div class="fiscal-settings__intro fiscal-settings__notice">
                        <h3 class="fiscal-settings__heading">Primeiro, salve o perfil fiscal</h3>
                        <p class="fiscal-settings__copy">Cadastre o perfil da empresa para liberar a seleção dos enquadramentos padrões.</p>
                        <div><x-filament::button color="gray" x-on:click="activeTab = 'profile'">Configurar perfil fiscal</x-filament::button></div>
                    </div>
                @endif
            </x-filament::section>
        </div>
    </div>

    <x-filament-actions::modals />
</x-filament-panels::page>
