@use('App\Filament\Clusters\Inventory\Resources\Products\ProductResource')
@use('App\Filament\Clusters\Sales\Resources\Services\ServiceResource')
@use('App\Filament\Clusters\Settings\Pages\FiscalProfileSettingsPage')
@use('App\Filament\Clusters\Settings\Pages\FiscalRevenueSettingsPage')
@use('App\Filament\Clusters\Settings\Resources\FiscalRules\FiscalRuleResource')
<x-filament-panels::page>
    @php

        $date = \Carbon\CarbonImmutable::parse($report['date'])->format('d/m/Y');
        $catalogs = collect($report['catalogs']);
        $total = $catalogs->sum('total');
        $resolved = $catalogs->sum('resolved');
        $reviews = $catalogs->flatMap(fn ($summary) => $summary['rate_reviews'])->unique();
    @endphp
    <style>
        .prep { --muted:#526175; --line:#e2e8f0; --accent:#047857; --tint:#ecfdf5; display:grid; gap:1.25rem; font-size:.925rem; line-height:1.55 }
        .dark .prep { --muted:#b4bfce; --line:#374151; --accent:#6ee7b7; --tint:#064e3b66 }
        .prep-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,19rem),1fr)); gap:1rem }
        .prep-row,.prep-actions { display:flex; align-items:center; flex-wrap:wrap; justify-content:space-between; gap:.75rem }
        .prep-actions { justify-content:flex-start; align-items:flex-end }
        .prep-row + .prep-row { border-top:1px solid var(--line); padding-top:1rem; margin-top:1rem }
        .prep .hint { color:var(--muted); font-size:.875rem }
        .prep .metric { font-size:1.8rem; font-weight:700; letter-spacing:-.04em }
        .prep .symbol { color:var(--accent); background:var(--tint); padding:.6rem; border-radius:.8rem }
        .prep .symbol svg { width:1.45rem; height:1.45rem }
        .prep progress { display:block; margin:.8rem 0; width:100%; height:.5rem; border:0; border-radius:1rem; overflow:hidden; background:var(--line); accent-color:var(--accent) }
        .prep progress::-webkit-progress-bar { background:var(--line) }
        .prep progress::-webkit-progress-value { background:var(--accent) }
        .prep .note { margin-top:.8rem; border-left:3px solid #d97706; padding-left:.8rem; overflow-wrap:anywhere }
        .prep summary { cursor:pointer; font-weight:600 }
        .prep details p,.prep details li { margin-top:.65rem; max-width:80ch }
    </style>
    <div class="prep">
        <x-filament::section>
            <form wire:submit="inspect" class="prep-row">
                <div>
                    <strong>Diagnóstico de IBS e CBS em {{ $date }}</strong>
                    <p class="hint">Consulte as vigências sem alterar os cadastros da empresa.</p>
                </div>
                <div class="prep-actions">
                    <div style="width:12rem;max-width:100%">{{ $this->form }}</div>
                    <x-filament::button type="submit" icon="heroicon-m-arrow-path" wire:target="inspect">Atualizar diagnóstico</x-filament::button>
                </div>
            </form>
        </x-filament::section>

        <div class="prep-grid">
            <x-filament::section>
                <div class="prep-row">
                    <strong>Enquadramentos resolvidos</strong>
                    <span class="symbol"><x-filament::icon icon="heroicon-o-chart-pie" /></span>
                </div>
                <div class="metric">{{ $total ? floor(100 * $resolved / $total).'%' : '—' }}</div>
                <progress aria-label="Enquadramentos resolvidos" value="{{ $resolved }}" max="{{ max(1, $total) }}"></progress>
                <p class="hint">{{ $total ? "$resolved de $total cadastros com enquadramento" : 'Nenhum cadastro para verificar.' }}</p>
            </x-filament::section>
            @foreach ($catalogs as $type => $summary)
                @php
                    $product = $type === 'product';
                    $resource = $product ? ProductResource::class : ServiceResource::class;
                    $pending = $summary['total'] - $summary['resolved'];
                @endphp
                <x-filament::section>
                    <div class="prep-row">
                        <strong>{{ $product ? 'Produtos ativos faturáveis' : 'Serviços ativos' }}</strong>
                        <span class="symbol"><x-filament::icon :icon="$product ? 'heroicon-o-cube' : 'heroicon-o-wrench-screwdriver'" /></span>
                    </div>
                    <div class="prep-row">
                        <span><span class="metric">{{ $summary['resolved'] }}</span> de {{ $summary['total'] }}</span>
                        <x-filament::badge :color="$pending ? 'warning' : ($summary['total'] ? 'success' : 'gray')">
                            {{ $pending ? $pending.($pending === 1 ? ' pendente' : ' pendentes') : ($summary['total'] ? 'Resolvidos' : 'Sem itens') }}
                        </x-filament::badge>
                    </div>
                    <p class="hint">{{ $summary['profile'] }} por padrão · {{ $summary['item'] }} por exceção</p>
                    @foreach ($summary['issues'] as $message => $count)
                        <p class="note"><strong>{{ $count }}×</strong> {{ $message }}</p>
                    @endforeach
                    @if ($resource::canViewAny())
                        <div style="margin-top:.8rem">
                            <x-filament::link icon="heroicon-m-arrow-right" icon-position="after"
                                :href="$resource::getUrl('index', $pending ? ['filters' => ['fiscal_pending' => ['date' => $report['date']]]] : [])">
                                {{ $pending ? 'Revisar pendências' : 'Ver cadastros' }}
                            </x-filament::link>
                        </div>
                    @endif
                </x-filament::section>
            @endforeach
        </div>

        <x-filament::section heading="Configuração fiscal">
            <div class="prep-row">
                <div>
                    <strong>Perfil e regime tributário</strong>
                    <p class="hint">Perfil {{ $report['profile'] ? 'ativo' : 'ausente ou inativo' }} · {{ $report['regime'] ?? 'Sem regime único na data' }}</p>
                    @foreach ($report['configuration_issues'] as $issue)
                        <p class="note">{{ $issue }}</p>
                    @endforeach
                </div>
                <div class="prep-actions">
                    <x-filament::badge :color="$report['regime_valid'] ? 'success' : 'warning'">{{ $report['regime_valid'] ? 'Vigente' : 'Pendente' }}</x-filament::badge>
                    @if (FiscalProfileSettingsPage::canAccess())
                        <x-filament::link :href="FiscalProfileSettingsPage::getUrl()">Gerenciar perfil</x-filament::link>
                    @endif
                </div>
            </div>
            <div class="prep-row">
                <div>
                    <strong>Percentuais por enquadramento</strong>
                    <p class="hint">Confirme os percentuais com o contador. Ausência não significa zero; regras sem cálculo podem dispensá-los.</p>
                    @foreach ($reviews as $category)
                        <p class="note">{{ $category }}</p>
                    @endforeach
                </div>
                <div class="prep-actions">
                    <x-filament::badge :color="$reviews->count() ? 'warning' : 'gray'">{{ $reviews->count() }} para revisar</x-filament::badge>
                    @if (FiscalRevenueSettingsPage::canAccess())
                        <x-filament::link :href="FiscalRevenueSettingsPage::getUrl()">Ver enquadramentos</x-filament::link>
                    @endif
                </div>
            </div>
            <div class="prep-row">
                <div>
                    <strong>Regras fiscais ativas</strong>
                    <p class="hint">A cobertura de cada operação depende da classificação, vigência e prioridade das regras.</p>
                </div>
                <div class="prep-actions">
                    @foreach (['nfe' => 'NF-e', 'nfse' => 'NFS-e'] as $model => $label)
                        <x-filament::badge color="gray">{{ $label }}: {{ $report['rules'][$model] }}</x-filament::badge>
                    @endforeach
                    @if (FiscalRuleResource::canViewAny())
                        <x-filament::link :href="FiscalRuleResource::getUrl()">Ver regras</x-filament::link>
                    @endif
                </div>
            </div>
        </x-filament::section>
        <x-filament::section>
            <details>
                <summary>Padrões por atividade</summary>
                @foreach ($report['defaults'] as $default)
                    <p><strong>{{ $default['activity'] }}:</strong> {{ $default['category'] }}</p>
                @endforeach
            </details>
            <details style="margin-top:1rem">
                <summary>Como revisar os cadastros</summary>
                <p>Registre as vigências reais no Perfil Fiscal e defina os padrões por atividade. Os itens herdam o padrão sem copiar valores. Uma exceção inválida precisa ser corrigida no próprio cadastro.</p>
                <p>Confira as regras de NF-e e NFS-e separadamente. Regras legadas não são convertidas automaticamente.</p>
                <p>Atualize o diagnóstico e confira cada rascunho ou fatura. Recalcule os rascunhos quando necessário. Notas autorizadas mantêm seu histórico.</p>
                <p>A data consultada não define emissão, competência ou prestação. A validação da operação e a homologação são etapas separadas.</p>
            </details>
        </x-filament::section>
        <p class="hint">Este inventário não calcula impostos nem certifica emissão.</p>
    </div>
</x-filament-panels::page>
