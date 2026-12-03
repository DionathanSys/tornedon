<?php

namespace App\Filament\Clusters\Sales\Resources\ServiceOrders\Pages\Actions;

use App\Services\ServiceOrder\ServiceOrderPdfExportService;
use Filament\Actions\BulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;

final class ExportSelectedDetailedServiceOrdersPdfAction
{
    public static function make(): BulkAction
    {
        return BulkAction::make('exportSelectedDetailedServiceOrdersPdf')
            ->label('Exportar PDFs detalhados (ZIP)')
            ->icon(Heroicon::DocumentDuplicate)
            ->color('gray')
            ->deselectRecordsAfterCompletion()
            ->fetchSelectedRecords(false)
            ->modalHeading('Exportar PDFs detalhados das ordens de serviço')
            ->modalDescription('A exportação será processada em segundo plano. Você receberá uma notificação com o ZIP disponível por 24 horas.')
            ->modalSubmitActionLabel('Gerar ZIP')
            ->schema([
                TextInput::make('orders_per_pdf')
                    ->label('Ordens por PDF')
                    ->helperText('O ZIP será dividido automaticamente em PDFs com até esta quantidade de ordens.')
                    ->integer()->minValue(1)->maxValue(25)->required()->default(25),
                Toggle::make('include_service_photos')
                    ->label('Incluir fotos do serviço no PDF')
                    ->helperText('Inclui somente imagens dos anexos do tipo Foto do Serviço após cada ordem.')
                    ->default(false),
            ])
            ->action(function (Collection $records, array $data): void {
                if ($records->isEmpty()) {
                    Notification::make()
                        ->title('Selecione ao menos uma ordem de serviço para exportar.')
                        ->danger()
                        ->send();

                    return;
                }

                app(ServiceOrderPdfExportService::class)->create(
                    (int) Filament::getTenant()->getKey(),
                    (int) auth()->id(),
                    $records->all(),
                    (int) $data['orders_per_pdf'],
                    (bool) ($data['include_service_photos'] ?? false),
                );

                Notification::make()->title('Exportação iniciada')
                    ->body('Você será notificado quando o ZIP estiver pronto para download.')
                    ->success()->send();
            });
    }
}
