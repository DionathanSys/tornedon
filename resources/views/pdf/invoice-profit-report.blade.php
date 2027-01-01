<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <title>Lucro da fatura #{{ $report['number'] }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; color: #222; }
        th { background: #eee; }
        td { border-bottom: 1px solid #ddd; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
    </style>
</head>
<body>
    @include('filament.financial.invoice-profit-report', ['report' => $report])
</body>
</html>
