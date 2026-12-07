<?php

namespace App\Filament\Clusters\Sales\Actions;

use App\Enum\ServiceOrder\State;
use App\Services\Reports\CustomerSalesSummaryReport;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Malzariey\FilamentDaterangepickerFilter\Fields\DateRangePicker;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ExportCustomerSalesSummaryAction
{
    public static function make(): Action
    {
        return Action::make('exportCustomerSalesSummary')
            ->label('Resumo por cliente — PDF')
            ->icon(Heroicon::DocumentArrowDown)
            ->color('gray')
            ->visible(fn (): bool => app(CustomerSalesSummaryReport::class)->canExport(auth()->user(), Filament::getTenant()))
            ->modalHeading('Exportar resumo por cliente')
            ->modalDescription('Consolida ordens e requisições pelas datas da ordem e de venda, usando os filtros abaixo.')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Exportar PDF')
            ->schema([
                DateRangePicker::make('date_range')
                    ->label('Período')
                    ->required()
                    ->format('d/m/Y')
                    ->firstDayOfWeek(0)
                    ->alwaysShowCalendar()
                    ->autoApply(),
                CheckboxList::make('statuses')
                    ->label('Status considerados')
                    ->options(State::toSelectArray())
                    ->default([State::OPEN->value, State::CLOSED->value])
                    ->required()
                    ->minItems(1)
                    ->bulkToggleable()
                    ->columns(2),
            ])
            ->action(function (array $data): ?StreamedResponse {
                $company = Filament::getTenant();
                $user = auth()->user();
                $service = app(CustomerSalesSummaryReport::class);
                abort_unless($service->canExport($user, $company), 403);
                $report = $service->build($company, $user, $data);

                if ($report['rows'] === []) {
                    Notification::make()->title('Nenhum registro encontrado para o período e os status selecionados.')->warning()->send();

                    return null;
                }

                $binary = Pdf::loadView('pdf.customer-sales-summary', ['report' => $report])
                    ->setPaper('a4', 'landscape')->output();

                return response()->streamDownload(function () use ($binary): void {
                    echo $binary;
                }, 'resumo-por-cliente-'.now()->format('Y-m-d_H-i-s').'.pdf', ['Content-Type' => 'application/pdf']);
            });
    }
}
