<?php

use App\Enum\Invoice\OperationType;
use App\Jobs\ProcessInvoiceReversalJob;
use App\Models\InvoiceOperation;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('emails:alert-failures')->everyFiveMinutes();

Schedule::command('bank-slips:recover')->everyMinute()
    ->withoutOverlapping(5)->description('Recupera boletos pendentes por consulta ao provedor');

Schedule::call(function (): void {
    InvoiceOperation::where('type', OperationType::REVERSE_BILLING->value)
        ->whereIn('status', ['requested', 'running', 'awaiting_external'])
        ->chunkById(100, function ($operations): void {
            foreach ($operations as $operation) {
                ProcessInvoiceReversalJob::dispatch($operation->id);
            }
        });
})->everyMinute()->name('invoice-reversals:resume')->withoutOverlapping();
Schedule::command('account-payables:process-auto-payments')
    ->dailyAt('00:10')
    ->withoutOverlapping()
    ->description('Baixa automaticamente parcelas a pagar vencendo no dia');

Schedule::command('account-receivables:process-auto-receipts')
    ->dailyAt('00:15')
    ->withoutOverlapping()
    ->description('Baixa automaticamente o saldo das parcelas a receber vencendo no dia');

if ((bool) config('backup.database.enabled', true)) {
    Schedule::command('backup:database')
        ->dailyAt((string) config('backup.database.schedule_at', '02:00'))
        ->withoutOverlapping()
        ->description('Gera backup diário do banco de dados');
}

Schedule::command('sefaz:dfe-sync-dispatch')
    ->everyThirtyMinutes()
    ->withoutOverlapping()
    ->description('Despacha a sincronização assíncrona de DF-e recebidos por empresa');

Schedule::command('certificates:alert-expiry')->dailyAt('08:00')->withoutOverlapping();

Schedule::command('fiscal-document-xml-exports:prune-expired')
    ->hourly()
    ->withoutOverlapping()
    ->description('Remove ZIPs/XMLs expirados de exportações de documentos fiscais');

Schedule::command('service-order-pdf-exports:prune-expired')
    ->hourly()
    ->withoutOverlapping()
    ->description('Remove ZIPs e PDFs temporários expirados de ordens de serviço');

if ((bool) config('audit.archive.enabled', true)) {
    Schedule::command('audit:archive-prune')
        ->dailyAt((string) config('audit.archive.schedule_at', '03:20'))
        ->withoutOverlapping()
        ->description('Arquiva auditorias antigas em JSONL e remove do banco principal');
}
