<x-filament-panels::page>
    @include('filament.pages.product-management-styles')
    @php
        $details = $this->details;
    @endphp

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
                        <p class="pm-note">Simulação por {{ $product->unit->value }}, com custo médio e alíquotas vigentes. Os valores abaixo não alteram o cadastro.</p>
                        <div class="pm-fields">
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
                            @if($simulation['below_minimum'])<p class="pm-note pm-negative">O preço testado está abaixo do mínimo cadastrado.</p>@endif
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
