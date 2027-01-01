@if ($report)
    @php($money = static fn ($cents) => 'R$ '.number_format($cents / 100, 2, ',', '.'))
    <div class="space-y-4" style="font-size: 12px;">
        <h2>Relatório de lucro — Fatura #{{ $report['number'] }}</h2>
        <p>{{ $report['customer'] }} · {{ $report['status'] }} · {{ $report['generated_at'] }}</p>
        <p>Produtos: {{ number_format($report['rates']['product_rate'], 2, ',', '.') }}% · Serviços: {{ number_format($report['rates']['service_rate'], 2, ',', '.') }}%</p>
        <div style="overflow-x: auto;">
            <table style="width: 100%; border-collapse: collapse;" cellpadding="6">
                <thead><tr>
                    @foreach (['Tipo / Origem', 'Item', 'Qtd.', 'Receita após descontos', 'Custo unitário', 'Custo total', 'Alíquota', 'Imposto', 'Lucro após imposto'] as $heading)
                        <th style="text-align: left; border-bottom: 1px solid #aaa;">{{ $heading }}</th>
                    @endforeach
                </tr></thead>
                <tbody>
                    @forelse ($report['rows'] as $row)
                        <tr>
                            <td>{{ $row['type'] }}<br>{{ $row['source'] }}</td>
                            <td>{{ $row['description'] }}</td>
                            <td>{{ number_format($row['quantity'], 3, ',', '.') }}</td>
                            <td>{{ $money($row['revenue']) }}</td>
                            <td>{{ $row['missing_cost'] ? 'Não informado*' : $money($row['unit_cost']) }}</td>
                            <td>{{ $money($row['cost']) }}</td>
                            <td>{{ number_format($row['rate'], 2, ',', '.') }}%</td>
                            <td>{{ $money($row['tax']) }}</td>
                            <td>{{ $money($row['profit']) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="9">Nenhum item nesta fatura.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <h3>Resumo do resultado</h3>
        <table style="width: 100%; border-collapse: collapse;" cellpadding="6">
            <thead><tr><th style="text-align: left;">Grupo</th><th>Receita após descontos</th><th>(−) Custos</th><th>(−) Impostos</th><th>(=) Lucro</th><th>Margem</th></tr></thead>
            <tbody>
                @foreach (['products' => 'Produtos', 'services' => 'Serviços', 'totals' => 'Total da fatura'] as $key => $label)
                    <tr><td>{{ $label }}</td>
                        @foreach (['revenue', 'cost', 'tax', 'profit'] as $field)
                            <td style="text-align: center;">{{ $money($report[$key][$field]) }}</td>
                        @endforeach
                        <td style="text-align: center;">{{ number_format($report[$key]['margin'], 2, ',', '.') }}%</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        @if ($report['totals']['missing_cost'])
            <p><strong>* {{ $report['totals']['missing_cost'] }} item(ns) de produto sem custo informado, considerados com custo zero. O lucro pode estar superestimado.</strong></p>
        @endif
        @if ($report['uses_legacy_costs'])
            <p>Esta fatura possui uma confirmação antiga sem custos congelados. Para esses itens, foram usados os custos atualmente registrados nos itens de origem, que podem diferir dos custos na data do faturamento.</p>
        @endif
        <p>Lucro = receita após descontos − custos registrados nos itens − impostos simulados. Imposto arredondado por item. Deslocamento integra os serviços e recebe a alíquota de serviços. Não inclui outras despesas. As alíquotas são exclusivas desta consulta.</p>
    </div>
@else
    <p>Informe alíquotas válidas entre 0% e 100% para visualizar o relatório.</p>
@endif
