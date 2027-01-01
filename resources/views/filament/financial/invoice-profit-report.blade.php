<div class="invoice-profit-report">
    <style>
        .invoice-profit-report { --ipr-border: #e5e7eb; --ipr-muted: #6b7280; --ipr-panel: #f9fafb; --ipr-positive: #047857; --ipr-negative: #be123c; font-size: .875rem; }
        .dark .invoice-profit-report { --ipr-border: #374151; --ipr-muted: #9ca3af; --ipr-panel: #1f2937; --ipr-positive: #34d399; --ipr-negative: #fb7185; }
        .invoice-profit-report .ipr-scroll { max-height: 55vh; overflow-y: auto; overflow-x: hidden; overscroll-behavior: contain; scrollbar-gutter: stable; padding: 2px 12px 2px 2px; }
        .invoice-profit-report .ipr-stack > * + * { margin-top: 20px; }
        .invoice-profit-report .ipr-heading { font-size: 1rem; font-weight: 600; margin: 0; }
        .invoice-profit-report .ipr-muted { color: var(--ipr-muted); font-size: .75rem; }
        .invoice-profit-report .ipr-header { display: flex; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
        .invoice-profit-report .ipr-header p { margin-top: 4px; }
        .invoice-profit-report .ipr-badge { display: inline-block; padding: 4px 9px; border: 1px solid var(--ipr-border); border-radius: 6px; font-size: .75rem; }
        .invoice-profit-report .ipr-kpis, .invoice-profit-report .ipr-metrics { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; }
        .invoice-profit-report .ipr-card { border: 1px solid var(--ipr-border); border-radius: 12px; padding: 16px; min-width: 0; }
        .invoice-profit-report .ipr-kpi { background: var(--ipr-panel); }
        .invoice-profit-report .ipr-value { display: block; margin-top: 6px; font-size: 1.125rem; font-weight: 650; font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
        .invoice-profit-report .ipr-positive { color: var(--ipr-positive); }
        .invoice-profit-report .ipr-negative { color: var(--ipr-negative); }
        .invoice-profit-report .ipr-groups { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; margin-top: 12px; }
        .invoice-profit-report .ipr-breakdown { margin-top: 12px; }
        .invoice-profit-report .ipr-breakdown > div { display: flex; justify-content: space-between; gap: 12px; padding: 5px 0; }
        .invoice-profit-report .ipr-breakdown dd { font-variant-numeric: tabular-nums; font-weight: 500; }
        .invoice-profit-report .ipr-total { border-top: 1px solid var(--ipr-border); margin-top: 6px; padding-top: 12px !important; font-weight: 600; }
        .invoice-profit-report .ipr-items { display: grid; gap: 12px; margin-top: 12px; }
        .invoice-profit-report .ipr-item-title { font-weight: 600; overflow-wrap: anywhere; }
        .invoice-profit-report .ipr-metrics { border-top: 1px solid var(--ipr-border); padding-top: 12px; margin-top: 12px; }
        .invoice-profit-report .ipr-metrics dd { margin-top: 4px; font-weight: 600; font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
        .invoice-profit-report .ipr-note { padding: 12px 16px; border-radius: 8px; background: var(--ipr-panel); color: var(--ipr-muted); font-size: .75rem; line-height: 1.6; }
        .invoice-profit-report .ipr-warning { border-inline-start: 3px solid #f59e0b; }
        @media (max-width: 640px) {
            .invoice-profit-report .ipr-kpis, .invoice-profit-report .ipr-metrics { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .invoice-profit-report .ipr-groups { grid-template-columns: minmax(0, 1fr); }
            .invoice-profit-report .ipr-card { padding: 12px; }
            .invoice-profit-report .ipr-value { font-size: 1rem; }
        }
    </style>

    <div class="ipr-scroll" role="region" aria-label="Dados do relatório de lucro" tabindex="0">
        @if ($report)
            @php($money = static fn ($cents) => 'R$ '.number_format($cents / 100, 2, ',', '.'))
            <div class="ipr-stack">
                <header class="ipr-header">
                    <div>
                        <h2 class="ipr-heading">Fatura #{{ $report['number'] }}</h2>
                        <p class="ipr-muted">{{ $report['customer'] }}</p>
                    </div>
                    <div>
                        <span class="ipr-badge">{{ $report['status'] }}</span>
                        <p class="ipr-muted">Consulta em {{ $report['generated_at'] }}</p>
                    </div>
                </header>

                <section aria-label="Resultado da fatura" class="ipr-kpis">
                    @foreach (['revenue' => 'Receita após descontos', 'cost' => '(−) Custos', 'tax' => '(−) Impostos', 'profit' => '(=) Lucro após impostos'] as $key => $label)
                        <div class="ipr-card ipr-kpi">
                            <p class="ipr-muted">{{ $label }}</p>
                            <strong @class(['ipr-value', 'ipr-positive' => $key === 'profit' && $report['totals']['profit'] >= 0, 'ipr-negative' => $key === 'profit' && $report['totals']['profit'] < 0])>{{ $money($report['totals'][$key]) }}</strong>
                            @if ($key === 'profit')
                                <span class="ipr-muted">Margem de {{ number_format($report['totals']['margin'], 2, ',', '.') }}%</span>
                            @endif
                        </div>
                    @endforeach
                </section>

                <section aria-label="Resumo do resultado">
                    <h3 class="ipr-heading">Resumo do resultado</h3>
                    <div class="ipr-groups">
                        @foreach (['products' => ['Produtos', 'product_rate'], 'services' => ['Serviços', 'service_rate']] as $key => [$label, $rateKey])
                            <div class="ipr-card">
                                <div class="ipr-header">
                                    <h4 class="ipr-item-title">{{ $label }}</h4>
                                    <span class="ipr-badge">Alíquota {{ number_format($report['rates'][$rateKey], 2, ',', '.') }}%</span>
                                </div>
                                <dl class="ipr-breakdown">
                                    <div><dt class="ipr-muted">Receita após descontos</dt><dd>{{ $money($report[$key]['revenue']) }}</dd></div>
                                    <div><dt class="ipr-muted">(−) Custos</dt><dd>{{ $money($report[$key]['cost']) }}</dd></div>
                                    <div><dt class="ipr-muted">(−) Impostos</dt><dd>{{ $money($report[$key]['tax']) }}</dd></div>
                                    <div class="ipr-total"><dt>Lucro após impostos</dt><dd @class(['ipr-positive' => $report[$key]['profit'] >= 0, 'ipr-negative' => $report[$key]['profit'] < 0])>{{ $money($report[$key]['profit']) }}</dd></div>
                                </dl>
                            </div>
                        @endforeach
                    </div>
                </section>

                <section aria-label="Itens da fatura">
                    <div class="ipr-header">
                        <h3 class="ipr-heading">Itens da fatura</h3>
                        <span class="ipr-muted">{{ count($report['rows']) }} item(ns)</span>
                    </div>
                    <div class="ipr-items">
                        @forelse ($report['rows'] as $row)
                            <article class="ipr-card">
                                <div class="ipr-header">
                                    <div>
                                        <h4 class="ipr-item-title">{{ $row['description'] }}</h4>
                                        <p class="ipr-muted">{{ $row['source'] }} · Quantidade: {{ number_format($row['quantity'], 3, ',', '.') }}</p>
                                    </div>
                                    <span class="ipr-badge">{{ $row['type'] }}</span>
                                </div>
                                <dl class="ipr-metrics">
                                    <div><dt class="ipr-muted">Receita após descontos</dt><dd>{{ $money($row['revenue']) }}</dd></div>
                                    <div>
                                        <dt class="ipr-muted">Custo total</dt>
                                        <dd>{{ $money($row['cost']) }}</dd>
                                        <span class="ipr-muted">{{ $row['missing_cost'] ? 'Custo do produto não informado*' : 'Unitário: '.$money($row['unit_cost'] ?? 0) }}</span>
                                    </div>
                                    <div><dt class="ipr-muted">Imposto · {{ number_format($row['rate'], 2, ',', '.') }}%</dt><dd>{{ $money($row['tax']) }}</dd></div>
                                    <div><dt class="ipr-muted">Lucro após impostos</dt><dd @class(['ipr-positive' => $row['profit'] >= 0, 'ipr-negative' => $row['profit'] < 0])>{{ $money($row['profit']) }}</dd></div>
                                </dl>
                            </article>
                        @empty
                            <p class="ipr-note">Nenhum item nesta fatura.</p>
                        @endforelse
                    </div>
                </section>

                @if ($report['totals']['missing_cost'])
                    <p class="ipr-note ipr-warning">* {{ $report['totals']['missing_cost'] }} item(ns) de produto sem custo informado, considerados com custo zero. O lucro pode estar superestimado.</p>
                @endif
                @if ($report['uses_legacy_costs'])
                    <p class="ipr-note">Confirmação antiga: os custos não foram congelados no faturamento. Foram utilizados os custos disponíveis nos itens de origem, que podem diferir dos custos na data da fatura.</p>
                @endif
                <p class="ipr-note"><strong>Como o resultado é calculado</strong><br>Receita após descontos − custos registrados − impostos simulados. Os impostos são arredondados por item. Deslocamento integra os serviços. Outras despesas não estão incluídas. As alíquotas valem apenas para esta consulta.</p>
            </div>
        @else
            <p class="ipr-note">Informe alíquotas válidas entre 0% e 100% para visualizar o relatório.</p>
        @endif
    </div>
</div>
