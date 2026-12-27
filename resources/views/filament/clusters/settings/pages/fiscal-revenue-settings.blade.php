<x-filament-panels::page>
    @if ($this->editor)
        <x-filament::section>
            <x-slot name="heading">
                @if ($this->editor === 'category')
                    {{ $this->categoryId ? 'Editar enquadramento' : 'Novo enquadramento' }}
                @else
                    {{ $this->rateId ? 'Editar alíquotas' : 'Novas alíquotas' }} · {{ $this->categories->find($this->categoryId)?->name }}
                @endif
            </x-slot>
            <form wire:submit="save" class="space-y-4" wire:key="editor-{{ $this->editor }}-{{ $this->categoryId }}-{{ $this->rateId }}">
                @if ($this->editor === 'category')
                    {{ $this->categoryForm }}
                @else
                    <p class="text-sm">Confira os percentuais com a contabilidade. Use até quatro casas decimais. Informe zero somente quando aplicável.</p>
                    {{ $this->rateForm }}
                @endif
                <x-filament::button type="submit" wire:loading.attr="disabled">{{ $this->editor === 'category' ? 'Salvar enquadramento' : 'Confirmar alíquotas' }}</x-filament::button>
                <x-filament::button color="gray" wire:click="closeEditor">Cancelar</x-filament::button>
            </form>
        </x-filament::section>
    @else
        <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="text-sm">{{ $this->periods->isEmpty() ? 'Cadastre uma vigência no Perfil Fiscal para informar alíquotas.' : 'Defina os percentuais por atividade e período de aplicação.' }}</p>
            <x-filament::button wire:click="editCategory">Novo enquadramento</x-filament::button>
        </div>
        @foreach ($this->categories as $category)
            <x-filament::section wire:key="category-{{ $category->id }}">
                <x-slot name="heading">{{ $category->code }} · {{ $category->name }}</x-slot>
                <x-slot name="description">
                    {{ $category->item_type === 'product' ? 'Produtos' : 'Serviços' }} · {{ $category->activity_type }}
                    @if ($category->simples_annex) · Anexo {{ $category->simples_annex }} @endif
                    @if ($category->simples_activity_code !== null) · cAtvSN {{ $category->simples_activity_code }} @endif
                </x-slot>
                <div class="flex flex-wrap items-center gap-3">
                    @if (! $category->is_active)
                        <x-filament::badge color="gray">Inativo</x-filament::badge>
                    @elseif ($category->rates->isEmpty())
                        <x-filament::badge color="warning">Sem alíquotas</x-filament::badge>
                    @elseif ($category->rates->first()->valid_until?->isBefore(today()))
                        <x-filament::badge color="danger">Alíquotas vencidas</x-filament::badge>
                    @elseif (! $category->rates->contains(fn ($rate) => $rate->valid_from <= today() && (! $rate->valid_until || $rate->valid_until >= today())))
                        <x-filament::badge color="warning">Sem alíquotas vigentes hoje</x-filament::badge>
                    @endif
                    <x-filament::button color="gray" wire:click="editCategory({{ $category->id }})">Editar enquadramento</x-filament::button>
                    @if ($category->is_active && $this->periods->isNotEmpty())
                        <x-filament::button wire:click="editRate({{ $category->id }})">Adicionar alíquotas</x-filament::button>
                    @endif
                </div>
                @foreach ($category->rates as $rate)
                    <div class="flex flex-wrap items-center justify-between gap-3 py-3 text-sm" wire:key="rate-{{ $rate->id }}">
                        <div>
                            <strong>{{ $rate->valid_from->format('d/m/Y') }} a {{ $rate->valid_until?->format('d/m/Y') ?? 'sem término' }}</strong>
                            · {{ $rate->valid_from->isAfter(today()) ? 'Futura' : ($rate->valid_until?->isBefore(today()) ? 'Encerrada' : 'Vigente') }}
                            @if ($rate->reference_period) · Referência {{ $rate->reference_period }} @endif
                            <p>{{ $this->periods->find($rate->fiscal_regime_period_id)?->ibs_cbs_regime->description() }}</p>
                            @foreach (\App\Models\FiscalEffectiveRate::PERCENTAGES as $key => $label)
                                @if ($rate->$key !== null)
                                    <span class="me-3">{{ $label }}: {{ str_replace('.', ',', $rate->$key) }}%</span>
                                @endif
                            @endforeach
                        </div>
                        <div>
                            <x-filament::button color="gray" wire:click="editRate({{ $category->id }}, {{ $rate->id }})">Editar</x-filament::button>
                            @if ($category->is_active)
                                <x-filament::button color="gray" wire:click="editRate({{ $category->id }}, {{ $rate->id }}, true)">Duplicar</x-filament::button>
                            @endif
                        </div>
                    </div>
                @endforeach
            </x-filament::section>
        @endforeach
    @endif
</x-filament-panels::page>
