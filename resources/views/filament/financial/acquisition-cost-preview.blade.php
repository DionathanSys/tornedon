<div class="entry-cost-preview">
    <style>
        .entry-cost-preview { font-size: .875rem; min-width: 0; }
        .entry-cost-preview h3 { font-weight: 600; margin-bottom: .6rem; }
        .entry-cost-preview .cost-scroll { overflow-x: auto; border: 1px solid #80808040; border-radius: .75rem; }
        .entry-cost-preview table { width: 100%; border-collapse: collapse; font-variant-numeric: tabular-nums; }
        .entry-cost-preview :is(th, td) { padding: .75rem 1rem; text-align: right; white-space: nowrap; }
        .entry-cost-preview th:first-child { text-align: left; min-width: 14rem; white-space: normal; overflow-wrap: anywhere; }
        .entry-cost-preview :is(thead, tfoot) { background: #80808010; font-weight: 600; }
        .entry-cost-preview thead { font-size: .8rem; }
        .entry-cost-preview tbody th { font-weight: 500; }
        .entry-cost-preview :is(tbody, tfoot) tr { border-top: 1px solid #80808030; }
        .entry-cost-preview tbody tr:hover { background: #8080800b; }
    </style>
    <h3>Prévia da composição</h3>
    @if (isset($messages))
        <ul role="alert">
            @foreach ($messages as $message)
                <li>{{ $message }}</li>
            @endforeach
        </ul>
    @elseif (empty($rows))
        <p>Nenhum item na nota.</p>
    @else
        @php
            $money = static fn ($value, $places = 2) => 'R$ '.number_format($value, $places, ',', '.');
        @endphp
        <div class="cost-scroll" tabindex="0" role="region" aria-label="Custos por item">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Produto</th>
                        <th scope="col">Adicional rateado</th>
                        <th scope="col">Tributos (+)</th>
                        <th scope="col">Créditos (−)</th>
                        <th scope="col">Custo total</th>
                        <th scope="col">Custo por unidade</th>
                        <th scope="col">Média prevista</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr>
                            <th scope="row">{{ $labels->get($row['item_id'], $row['name']) }}</th>
                            <td>{{ $money($row['extra']) }}</td>
                            <td>{{ $money($row['tax_addition']) }}</td>
                            <td>{{ $money($row['tax_credit']) }}</td>
                            <td><strong>{{ $money($row['total']) }}</strong></td>
                            <td>
                                @if ($row['base_unit_cost'] !== null)
                                    {{ $money($row['base_unit_cost'], 4) }}@if ($row['base_unit']) / {{ $row['base_unit'] }}@endif
                                @else
                                    —
                                @endif
                            </td>
                            <td>{{ $row['average_cost_after'] !== null ? $money($row['average_cost_after'], 4) : '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr>
                        <th scope="row">Totais</th>
                        @foreach (['extra', 'tax_addition', 'tax_credit', 'total'] as $column)
                            <td>{{ $money(array_sum(array_column($rows, $column))) }}</td>
                        @endforeach
                        <td colspan="2"></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    @endif
</div>
