<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>Resumo por cliente</title>
    <style>
        @page { margin: 28px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #222; }
        h1 { font-size: 19px; margin: 0 0 10px; }
        p { margin: 4px 0; }
        table { width: 100%; border-collapse: collapse; margin-top: 18px; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        th, td { padding: 8px 6px; border-bottom: 1px solid #ddd; }
        th { background: #eee; text-align: left; }
        .number { text-align: right; white-space: nowrap; }
        .document { font-size: 9px; color: #555; }
        .totals { font-weight: bold; background: #eee; }
        .note { margin-top: 14px; font-size: 9px; color: #555; }
    </style>
</head>
<body>
    <h1>Resumo de ordens e requisições por cliente</h1>
    <p><strong>{{ $report['companyName'] }}</strong></p>
    <p>Período: {{ $report['period'] }} | Status: {{ $report['statuses'] }}</p>
    <p>Gerado em {{ $report['generatedAt'] }} por {{ $report['generatedBy'] }}</p>
    <table>
        <thead>
            <tr>
                <th>Cliente</th>
                <th class="number">Qtd. ordens</th>
                <th class="number">Valor ordens</th>
                <th class="number">Qtd. requisições</th>
                <th class="number">Valor requisições</th>
                <th class="number">Total</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($report['rows'] as $row)
                <tr>
                    <td>{{ $row['customer_name'] }}<br><span class="document">{{ $row['customer_document'] }}</span></td>
                    <td class="number">{{ $row['orders_count'] }}</td>
                    <td class="number">R$ {{ number_format($row['orders_amount'] / 100, 2, ',', '.') }}</td>
                    <td class="number">{{ $row['requisitions_count'] }}</td>
                    <td class="number">R$ {{ number_format($row['requisitions_amount'] / 100, 2, ',', '.') }}</td>
                    <td class="number">R$ {{ number_format($row['total_amount'] / 100, 2, ',', '.') }}</td>
                </tr>
            @endforeach
            <tr class="totals">
                <td>Total geral</td>
                <td class="number">{{ $report['totals']['orders_count'] }}</td>
                <td class="number">R$ {{ number_format($report['totals']['orders_amount'] / 100, 2, ',', '.') }}</td>
                <td class="number">{{ $report['totals']['requisitions_count'] }}</td>
                <td class="number">R$ {{ number_format($report['totals']['requisitions_amount'] / 100, 2, ',', '.') }}</td>
                <td class="number">R$ {{ number_format($report['totals']['total_amount'] / 100, 2, ',', '.') }}</td>
            </tr>
        </tbody>
    </table>
    <p class="note">Ordens: serviços e deslocamento. Requisições: produtos, inclusive os vinculados a ordens, contabilizados uma única vez.
        Cada documento é considerado conforme sua própria data e status.</p>
</body>
</html>
