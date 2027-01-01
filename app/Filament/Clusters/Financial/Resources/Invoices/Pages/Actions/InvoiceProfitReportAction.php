<?php

namespace App\Filament\Clusters\Financial\Resources\Invoices\Pages\Actions;

use App\Filament\Clusters\Financial\Resources\Invoices\InvoiceResource;
use App\Models\Invoice;
use App\Services\Invoice\InvoiceProfitReportService;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;

final class InvoiceProfitReportAction
{
    public static function make(): Action
    {
        $authorize = static function (Invoice $record): void {
            abort_unless((int) $record->company_id === (int) Filament::getTenant()?->getKey() && InvoiceResource::canView($record), 403);
        };

        return Action::make('invoiceProfitReport')
            ->label('Relatório de lucro')
            ->icon(Heroicon::ChartBar)
            ->modalHeading('Lucro da fatura')
            ->modalDescription('Informe as alíquotas desta consulta. Elas não serão salvas nem reutilizadas.')
            ->modalWidth(Width::SevenExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalSubmitActionLabel('Baixar PDF')
            ->fillForm(['product_rate' => 0, 'service_rate' => 0])
            ->schema([
                Grid::make(['default' => 2])->columnSpanFull()->schema([
                    TextInput::make('product_rate')->label('Alíquota de produtos')->suffix('%')->numeric()->required()->minValue(0)->maxValue(100)->step(0.01)->live(onBlur: true),
                    TextInput::make('service_rate')->label('Alíquota de serviços')->suffix('%')->numeric()->required()->minValue(0)->maxValue(100)->step(0.01)->live(onBlur: true),
                ]),
                View::make('filament.financial.invoice-profit-report')->columnSpanFull()
                    ->viewData(function (Invoice $record, Get $get) use ($authorize): array {
                        $authorize($record);
                        $productRate = $get('product_rate');
                        $serviceRate = $get('service_rate');
                        $valid = static fn ($value): bool => is_numeric($value) && $value >= 0 && $value <= 100;

                        return ['report' => $valid($productRate) && $valid($serviceRate)
                            ? app(InvoiceProfitReportService::class)->build($record, $productRate, $serviceRate) : null];
                    }),
            ])
            ->action(function (Invoice $record, array $data) use ($authorize) {
                $authorize($record);
                $report = app(InvoiceProfitReportService::class)->build($record, $data['product_rate'], $data['service_rate']);
                $pdf = Pdf::loadView('pdf.invoice-profit-report', compact('report'))->setPaper('a4', 'landscape')->output();

                return response()->streamDownload(function () use ($pdf): void {
                    echo $pdf;
                }, 'lucro-fatura-'.$record->id.'.pdf', ['Content-Type' => 'application/pdf']);
            });
    }
}
