<?php

namespace App\Filament\Support\Actions;

use App\Models\FiscalDocument;
use App\Models\Invoice;
use App\Services\Fiscal\FiscalDraftRecalculationService;
use App\Services\Fiscal\FiscalReadinessService;
use App\Services\Fiscal\FiscalWorkspaceAccess;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;

final class FiscalWorkspaceActions
{
    public static function readiness(): Action
    {
        return Action::make('prontidao_fiscal')->label('Prontidão e memória fiscal')->icon('heroicon-o-clipboard-document-check')
            ->modalHeading('Prontidão e memória de cálculo')->modalWidth('7xl')->slideOver()
            ->modalSubmitAction(false)->modalCancelActionLabel('Fechar')
            ->modalContent(fn (FiscalDocument $record) => view('filament.fiscal.readiness', ['report' => app(FiscalReadinessService::class)
                ->document(Filament::auth()->user(), (int) Filament::getTenant()->id, $record->id), 'recalculating' => false]));
    }

    public static function recalculate(): Action
    {
        return Action::make('recalcular_tributos_rtc')->label('Revisar e recalcular tributos')->icon('heroicon-o-calculator')->color('warning')
            ->visible(fn (FiscalDocument $record): bool => FiscalDraftRecalculationService::blockedReason($record) === null)
            ->modalHeading('Revisar o cálculo atual antes de substituir a memória')->modalWidth('7xl')->slideOver()
            ->modalDescription('Simulação local. Ao aplicar, o cálculo é refeito com os dados atuais dentro de uma transação. Não altera preços, origens, financeiro ou numeração e não envia a nota.')
            ->modalContent(fn (FiscalDocument $record) => view('filament.fiscal.readiness', ['report' => app(FiscalReadinessService::class)
                ->document(Filament::auth()->user(), (int) Filament::getTenant()->id, $record->id), 'recalculating' => true]))
            ->modalSubmitActionLabel('Aplicar recálculo do rascunho')
            ->action(function (FiscalDocument $record, Action $action): void {
                try {
                    $result = app(FiscalDraftRecalculationService::class)->recalculate(Filament::auth()->user(), (int) Filament::getTenant()->id, $record->id);
                    Notification::make()->success()->title('Memória fiscal recalculada')
                        ->body($result['payload'] === 'available' ? 'Cálculo atualizado. O envio continua sujeito ao preflight fiscal e à homologação.'
                            : 'Cálculo atualizado. Permanecem pendências de emissão; consulte Prontidão e memória fiscal.')->send();
                } catch (ValidationException $exception) {
                    Notification::make()->danger()->title('Recálculo não aplicado')->body(implode(' ', $exception->validator->errors()->all()))->send();
                    $action->halt();
                }
            });
    }

    public static function invoice(): Action
    {
        return Action::make('prontidao_fiscal_fatura')->label('Prontidão fiscal')->icon('heroicon-o-clipboard-document-check')
            ->modalHeading('Prontidão fiscal da composição')->modalWidth('4xl')->modalSubmitAction(false)->modalCancelActionLabel('Fechar')
            ->authorize(fn (Invoice $record): bool => app(FiscalWorkspaceAccess::class)
                ->allows(Filament::auth()->user(), (int) Filament::getTenant()->id, $record, 'invoices.view'))
            ->modalContent(fn (Invoice $record) => view('filament.fiscal.invoice-readiness', ['report' => app(FiscalReadinessService::class)
                ->invoice(Filament::auth()->user(), (int) Filament::getTenant()->id, $record->id)]));
    }
}
