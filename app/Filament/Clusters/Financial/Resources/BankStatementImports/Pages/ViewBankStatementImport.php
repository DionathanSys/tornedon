<?php

namespace App\Filament\Clusters\Financial\Resources\BankStatementImports\Pages;

use App\Enum\Financial\BankStatementLineStatus;
use App\Filament\Clusters\Financial\Resources\BankStatementImports\Actions\BankReconciliationQualityAction;
use App\Filament\Clusters\Financial\Resources\BankStatementImports\BankStatementImportResource;
use App\Models\BankStatementImport;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Livewire\Attributes\Computed;

class ViewBankStatementImport extends ViewRecord
{
    protected static string $resource = BankStatementImportResource::class;

    #[Computed]
    public function hasProcessedLines(): bool
    {
        return $this->getRecord()->lines()
            ->where('reconciliation_status', '!=', BankStatementLineStatus::PENDING)
            ->exists();
    }

    protected function getHeaderActions(): array
    {
        return [
            BankReconciliationQualityAction::make($this->getRecord()),
            Action::make('delete_import')
                ->label('Excluir importação')
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->requiresConfirmation()
                ->modalDescription('A importação só pode ser excluída se todas as suas linhas estiverem pendentes.')
                ->disabled(fn (): bool => $this->hasProcessedLines)
                ->tooltip(fn (): ?string => $this->hasProcessedLines
                    ? 'Todas as linhas devem estar pendentes para excluir a importação.'
                    : null)
                ->action(function (BankStatementImport $record): void {
                    if ($record->lines()->where('reconciliation_status', '!=', BankStatementLineStatus::PENDING)->exists()) {
                        Notification::make()
                            ->title('Não é possível excluir uma importação com linhas já tratadas.')
                            ->danger()
                            ->send();

                        return;
                    }

                    $record->delete();

                    $this->redirect(BankStatementImportResource::getUrl('index', [
                        'tenant' => Filament::getTenant(),
                    ]));
                }),
            Action::make('back_to_list')
                ->label('Voltar')
                ->url(BankStatementImportResource::getUrl('index', [
                    'tenant' => Filament::getTenant(),
                ])),
        ];
    }
}
