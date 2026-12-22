<x-filament-panels::page>
    @include('filament.pages.product-management-styles')
    @php
        $details = $this->details;
        $indicators = $this->indicators;
        $attentionLabels = \App\Filament\Pages\ProductManagement::ATTENTION_LABELS;
    @endphp

    <div>
        <p class="pm-note">Indicadores gerais dos produtos que você pode consultar. Clique em um cartão para combinar esse recorte com a busca e os filtros da lista.</p>
        <div class="pm-indicators" aria-label="Indicadores de atenção dos produtos">
            @foreach($attentionLabels as $key => $label)
                @if($key !== 'no_sales' || $indicators['sales_visible'])
                    <button type="button" wire:click="setAttention('{{ $key }}')" @class(['pm-indicator', 'pm-indicator-active' => $attention === $key, 'pm-indicator-danger' => $key === 'loss']) aria-pressed="{{ $attention === $key ? 'true' : 'false' }}">
                        <strong>{{ number_format($indicators['counts'][$key], 0, ',', '.') }}</strong><span>{{ $label }}</span>
                    </button>
                @endif
            @endforeach
        </div>
        @if($attention !== 'all')<p class="pm-note">Recorte ativo: <strong>{{ $attentionLabels[$attention] ?? 'Não encontrado' }}</strong>. <button type="button" wire:click="setAttention('all')" class="pm-clear-attention">Mostrar todos</button></p>@endif
    </div>

    <div class="pm-workspace">
        <div class="pm-catalog" x-data x-on:product-management-cleared.window="$nextTick(() => { if (window.innerWidth < 1280) $el.scrollIntoView({ behavior: 'smooth', block: 'start' }) })">{{ $this->table }}</div>

        <aside class="pm-detail" aria-label="Detalhes do produto" aria-live="polite" x-data
            x-on:product-management-selected.window="$nextTick(() => { if (window.innerWidth < 1280) $el.scrollIntoView({ behavior: 'smooth', block: 'start' }) })">
            @if($details)
                @php
                    $product = $details['product'];
                    $stock = $product->stock;
                    $analysis = $details['analysis'];
                    $simulation = $details['simulation'];
                @endphp
                <div wire:key="product-detail-{{ $product->id }}" class="pm-panel">
                    <header class="pm-header">
                        <div>
                            <span class="pm-eyebrow">{{ $product->product_code }} · {{ $product->category?->name ?? 'Sem categoria' }}</span>
                            <h2>{{ $product->name }}</h2>
                            <p>{{ $product->is_active ? 'Ativo' : 'Inativo' }} · Unidade base: {{ $product->unit->value }}</p>
                        </div>
                        <x-filament::icon-button icon="heroicon-o-x-mark" label="Fechar detalhes" wire:click="clearSelection" color="gray" />
                    </header>

                    <div class="pm-section">
                        <div class="pm-section-heading"><h3>Custos e preço atual</h3><span class="pm-tag">{{ $details['stock_status'] }}</span></div>
                        <div class="pm-metrics">
                            <div><span>Custo médio / {{ $product->unit->value }}</span><strong>{{ $this->money($stock ? (float) $stock->average_cost : null, 4) }}</strong></div>
                            <div><span>Último custo</span><strong>{{ $this->money($stock?->last_cost !== null ? (float) $stock->last_cost : null, 4) }}</strong></div>
                            <div><span>Preço de venda</span><strong>{{ $details['price'] !== null ? $this->money($details['price']) : ($product->origin_sale_price?->value === 'free' ? 'Preço livre' : 'Revisar regra') }}</strong></div>
                            <div><span>Margem estimada atual</span><strong @class(['pm-negative' => ($analysis['margin'] ?? 0) < 0])>{{ $analysis ? $this->decimal($analysis['margin'] ?? 0).'%' : 'Sem base' }}</strong></div>
                        </div>
                        <p class="pm-note">{{ $product->pricing_method === 'margin' ? 'Margem desejada' : 'Acréscimo configurado' }}: {{ $this->decimal((float) $product->profit_margin) }}%. {{ $product->pricing_settings === null ? 'Alíquotas da empresa.' : 'Alíquotas personalizadas.' }}</p>
                        <div class="pm-alerts">@foreach($details['alerts'] as $alert)<span @class(['pm-alert', 'pm-alert-danger' => $alert === 'Preço com prejuízo', 'pm-alert-success' => $alert === 'Dentro da meta'])>{{ $alert }}</span>@endforeach</div>
                        @if(in_array('Revisar pelo último custo', $details['alerts'], true))<p class="pm-note">O último custo está acima da média e o preço atual não atinge a meta usando essa nova referência.</p>@endif
                        @if($analysis)
                            <p class="pm-note">Contribuição estimada: <strong>{{ $this->money($analysis['contribution']) }}/{{ $product->unit->value }}</strong>, após impostos, taxas e comissões; antes das despesas fixas.</p>
                        @endif
                    </div>

                    <div class="pm-section">
                        <h3>Estoque</h3>
                        @if($product->has_stock_control && $stock)
                            <dl class="pm-definition-list">
                                <div><dt>Saldo total</dt><dd>{{ $this->decimal((float) $stock->quantity_total, 3) }} {{ $product->unit->value }}</dd></div>
                                <div><dt>Reservado</dt><dd>{{ $this->decimal((float) $stock->quantity_reserved, 3) }}</dd></div>
                                <div><dt>Disponível</dt><dd>{{ $this->decimal((float) $stock->quantity_available, 3) }}</dd></div>
                                <div><dt>Mínimo / máximo</dt><dd>{{ $this->decimal((float) $stock->quantity_minimum, 3) }} / {{ $stock->quantity_maximum !== null ? $this->decimal((float) $stock->quantity_maximum, 3) : '—' }}</dd></div>
                                <div><dt>Valor em estoque a custo médio</dt><dd>{{ $this->money((float) $stock->quantity_total * (float) $stock->average_cost) }}</dd></div>
                                <div><dt>Última movimentação</dt><dd>{{ $stock->last_movement_date?->format('d/m/Y') ?? '—' }}</dd></div>
                            </dl>
                        @else
                            <p class="pm-note">{{ $product->has_stock_control ? 'Este produto ainda não tem estoque disponível para consulta.' : 'Este produto não controla saldo de estoque.' }}</p>
                        @endif
                    </div>

                    <div class="pm-section">
                        <h3>Simular preço e margem</h3>
                        <p class="pm-note">Simulação por {{ $product->unit->value }}, com alíquotas vigentes. Escolha a referência de custo e revise a prévia antes de aplicar.</p>
                        <div class="pm-fields">
                            <label>Referência de custo
                                <select wire:model.live="simulationBasis"><option value="average">Custo médio</option><option value="last">Último custo de compra</option></select>
                            </label>
                            <label>Método
                                <select wire:model.live="simulationMethod"><option value="markup">Acréscimo sobre custo</option><option value="margin">Margem sobre a venda</option></select>
                            </label>
                            <label>Percentual (%)<input type="number" min="0" max="100" step="0.01" wire:model.live.debounce.400ms="simulationPercent" /></label>
                            <label class="pm-full">Testar preço final (R$)<input type="number" min="0" step="0.01" wire:model.live.debounce.400ms="simulationPrice" placeholder="Em branco: usar o preço sugerido" /></label>
                        </div>
                        @if(isset($simulation['error']))
                            <p class="pm-note pm-negative" role="status">{{ $simulation['error'] }}</p>
                        @else
                            <div class="pm-simulation-result">
                                <div><span>Preço sugerido</span><strong>{{ $this->money($simulation['suggested']) }}</strong></div>
                                <div><span>Resultado do preço {{ $simulationPrice !== '' ? 'testado' : 'sugerido' }}</span><strong>{{ $this->money($simulation['contribution']) }} · {{ $this->decimal($simulation['margin'] ?? 0) }}%</strong></div>
                            </div>
                            <p class="pm-note">Impostos: {{ $this->money($simulation['tax']) }} · Taxas e despesas: {{ $this->money($simulation['expenses'] - $simulation['tax']) }}. Mínimo cadastrado: {{ $this->money((float) $product->min_sale_price) }}.</p>
                            <dl class="pm-definition-list">
                                <div><dt>Custo de referência</dt><dd>{{ $this->money($simulation['cost'], 4) }}</dd></div>
                                <div><dt>Impostos estimados</dt><dd>{{ $this->money($simulation['tax']) }}</dd></div>
                                <div><dt>Taxas</dt><dd>{{ $this->money($simulation['fee']) }}</dd></div>
                                <div><dt>Comissões</dt><dd>{{ $this->money($simulation['commission']) }}</dd></div>
                                <div><dt>Outras despesas variáveis</dt><dd>{{ $this->money($simulation['other']) }}</dd></div>
                                <div><dt>Preço de equilíbrio</dt><dd>{{ $this->money($simulation['break_even']) }}</dd></div>
                                <div><dt>Preço para atingir a meta (com mínimo)</dt><dd>{{ $this->money($simulation['suggested']) }}</dd></div>
                                <div><dt>Desconto possível até a meta</dt><dd>{{ $this->money($simulation['discount_amount']) }} ({{ $this->decimal($simulation['discount_percent']) }}%)</dd></div>
                            </dl>
                            <p class="pm-note">Equilíbrio cobre custo e despesas variáveis; não inclui despesas fixas. A meta respeita o preço mínimo cadastrado.</p>
                            @if($simulation['below_minimum'])<p class="pm-note pm-negative">O preço testado está abaixo do mínimo cadastrado.</p>@endif
                            @if($simulation['below_target'])<p class="pm-note">O preço testado não atinge o percentual desejado.</p>@endif
                            <div class="pm-apply-pricing">{{ $this->applyPricingAction }}</div>
                        @endif
                    </div>

                    @if($details['sales'] !== null)
                        @php
                            $sales = $details['sales'];
                        @endphp
                        <div class="pm-section">
                            <div class="pm-section-heading"><h3>Vendas e rentabilidade</h3>
                                <label><span class="pm-sr-only">Período das vendas</span><select aria-label="Período das vendas" wire:model.live="salesPeriod"><option value="30">Últimos 30 dias</option><option value="90">Últimos 90 dias</option><option value="365">Últimos 365 dias</option></select></label>
                            </div>
                            <div class="pm-metrics">
                                <div><span>Vendido após descontos</span><strong>{{ $this->money($sales['total']) }}</strong></div>
                                <div><span>Vendas concluídas</span><strong>{{ $sales['count'] }}</strong></div>
                                <div><span>Contribuição estimada</span><strong @class(['pm-negative' => $sales['contribution'] < 0])>{{ $this->money($sales['contribution']) }}</strong></div>
                                <div><span>Margem estimada</span><strong>{{ $sales['margin'] !== null ? $this->decimal($sales['margin']).'%' : 'Sem vendas' }}</strong></div>
                            </div>
                            <p class="pm-note">Quantidade: @forelse($sales['quantities'] as $unit => $quantity){{ $this->decimal($quantity, 3) }} {{ $unit }}{{ ! $loop->last ? ' · ' : '' }}@empty nenhuma venda no período @endforelse. Requisições encerradas e faturadas, pelos custos e regras históricos.</p>
                            @if($sales['missing_cost'] || $sales['missing_rules'])<p class="pm-note">Base incompleta: {{ $sales['missing_cost'] }} item(ns) sem custo e {{ $sales['missing_rules'] }} sem regra tributária histórica.</p>@endif
                        </div>
                    @endif

                    @if($details['history']->isNotEmpty())
                        <div class="pm-section">
                            <h3>Histórico de precificação</h3>
                            <ul class="pm-movement-list">
                                @foreach($details['history'] as $entry)
                                    <li><div><strong>{{ $entry->actor_name }} · {{ $entry->occurred_at->format('d/m/Y H:i') }}</strong><p>{{ $entry->metadata['reason'] ?? $entry->summary }}</p>
                                        @if(array_key_exists('new_price', $entry->metadata ?? []))<span>{{ $this->money($entry->metadata['old_price'] ?? null) }} → {{ $this->money($entry->metadata['new_price']) }} · {{ ($entry->metadata['mode'] ?? '') === 'fixed' ? 'Preço fixo' : 'Preço automático' }}</span>@endif
                                    </div></li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    @if($details['movements'] !== null)
                        <div class="pm-section">
                            <h3>Últimas movimentações</h3>
                            <ul class="pm-movement-list">
                                @forelse($details['movements'] as $movement)
                                    <li><div><strong>{{ $movement->type->label() }}</strong><span>{{ $movement->created_at->format('d/m/Y H:i') }} · {{ $this->decimal($movement->resolvedOperationalQuantity(), 3) }} {{ $movement->operational_unit }}</span><p>{{ $movement->reason }}</p></div><span>{{ $this->money((float) $movement->unit_price) }}/{{ $movement->operational_unit }}</span></li>
                                @empty<li class="pm-note">Sem movimentações disponíveis.</li>@endforelse
                            </ul>
                        </div>
                    @endif

                    @if($product->description)<div class="pm-section"><h3>Descrição</h3><p class="pm-note pm-description">{{ $product->description }}</p></div>@endif
                    @if($details['edit_url'])<footer class="pm-section"><x-filament::button tag="a" :href="$details['edit_url']" color="gray" icon="heroicon-o-pencil-square">Abrir cadastro do produto</x-filament::button></footer>@endif
                </div>
            @else
                <div class="pm-panel pm-empty">
                    <x-filament::icon icon="heroicon-o-cube" />
                    <h2>{{ $selectedProductId ? 'Produto indisponível' : 'Selecione um produto' }}</h2>
                    <p>Consulte custos, estoque, formação de preço e vendas sem sair desta tela.</p>
                </div>
            @endif
        </aside>
    </div>
</x-filament-panels::page>
