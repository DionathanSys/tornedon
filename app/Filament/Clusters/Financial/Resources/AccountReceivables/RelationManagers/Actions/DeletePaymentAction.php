<?php

namespace App\Filament\Clusters\Financial\Resources\AccountReceivables\RelationManagers\Actions;

use App\Models\AccountReceivableInstallmentPayment;
use App\Services\AccountReceivable\AccountReceivableService;
use App\Services\Financial\Banking\BankingResolutionService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Validation\ValidationException;

final class DeletePaymentAction
{
    public static function make(): Action
    {
        return Action::make('delete_payment')
            ->label(fn (AccountReceivableInstallmentPayment $record): string => $record->bank_confirmed_at ? 'Estornar recebimento indevido do provedor' : ($record->installment->accountReceivable->invoiceLinks()->exists() ? 'Estornar recebimento' : 'Excluir recebimento'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(fn (AccountReceivableInstallmentPayment $record): string => $record->bank_confirmed_at
                ? 'Corrige uma confirmação indevida do provedor, preserva o histórico e reabre o saldo da parcela. A cobrança ficará em revisão. Não envia dinheiro ao banco/provedor.'
                : ($record->installment->accountReceivable->invoiceLinks()->exists()
                ? 'O recebimento e seu vínculo histórico serão preservados. O sistema registrará o estorno financeiro correspondente. Esta ação não envia devolução de dinheiro ao banco/provedor.'
                : 'Excluir este recebimento e tratar seu movimento financeiro, conforme o estado da conciliação.'))
            ->schema([
                DatePicker::make('reversal_date')->label('Data da correção')->default(now()->toDateString())
                    ->visible(fn (AccountReceivableInstallmentPayment $record): bool => $record->bank_confirmed_at !== null)
                    ->required(fn (AccountReceivableInstallmentPayment $record): bool => $record->bank_confirmed_at !== null),
                Textarea::make('reason')->label('Justificativa do recebimento indevido')->minLength(10)->maxLength(2000)
                    ->visible(fn (AccountReceivableInstallmentPayment $record): bool => $record->bank_confirmed_at !== null)
                    ->required(fn (AccountReceivableInstallmentPayment $record): bool => $record->bank_confirmed_at !== null),
            ])
            ->action(function (AccountReceivableInstallmentPayment $record, array $data): void {
                if ($record->bank_confirmed_at !== null) {
                    try {
                        app(BankingResolutionService::class)->reverseIncorrectPayment($record, Filament::getTenant()->id,
                            Filament::auth()->user(), $data['reversal_date'], $data['reason']);
                    } catch (ValidationException $exception) {
                        Notification::make()->title('Não foi possível estornar o recebimento.')
                            ->body(collect($exception->errors())->flatten()->unique()->implode("\n"))->danger()->send();
                        throw new Halt;
                    }
                    Notification::make()->title('Recebimento indevido estornado. Cobrança em revisão.')->success()->send();

                    return;
                }
                $service = app(AccountReceivableService::class);
                $deleted = $service->deleteInstallmentPayment($record);

                if ($service->hasError() || ! $deleted) {
                    Notification::make()
                        ->title($service->getMessageUser() ?: 'Erro ao excluir recebimento.')
                        ->danger()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title($service->getMessage() ?: 'Recebimento excluído com sucesso.')
                    ->success()
                    ->send();
            });
    }
}
