<?php

namespace App\Filament\Clusters\Financial\Resources\Invoices\RelationManagers;

use App\Filament\Clusters\Financial\Resources\AccountReceivables\AccountReceivableResource;
use App\Filament\Clusters\Financial\Resources\AccountReceivables\RelationManagers\Actions\DeleteInstallmentAction;
use App\Filament\Clusters\Financial\Resources\AccountReceivables\RelationManagers\Actions\EditInstallmentAction;
use App\Filament\Clusters\Financial\Resources\AccountReceivables\RelationManagers\Actions\IssueBankSlipAction;
use App\Filament\Clusters\Financial\Resources\AccountReceivables\RelationManagers\Actions\IssuePixChargeAction;
use App\Filament\Clusters\Financial\Resources\AccountReceivables\RelationManagers\Actions\RegisterInstallmentPaymentAction;
use App\Filament\Clusters\Financial\Resources\Components\FinancialRecordAudit;
use App\Filament\Support\Actions\PixPaymentLinkAction;
use App\Jobs\QueryBankSlipJob;
use App\Models\AccountReceivableInstallment;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Table;
use Livewire\Attributes\On;

class InstallmentsRelationManager extends RelationManager
{
    protected static string $relationship = 'installments';

    protected static ?string $title = 'Parcelas';

    protected static ?string $modelLabel = 'Parcela';

    protected static ?string $pluralModelLabel = 'Parcelas';

    protected static string|BackedEnum|null $icon = Heroicon::QueueList;

    /** @var array<int, bool> Authorization results for this request only. */
    protected array $accountReceivableEditAccess = [];

    protected function canEditAccountReceivable(AccountReceivableInstallment $record): bool
    {
        $account = $record->accountReceivable;

        if ($account === null) {
            return false;
        }

        return $this->accountReceivableEditAccess[$account->getKey()] ??= AccountReceivableResource::canEdit($account);
    }

    #[On('invoice-confirmed')]
    #[On('refresh-installments')]
    public function refreshInstallments(): void
    {
        $this->accountReceivableEditAccess = [];
        $this->resetTable();
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['accountReceivable', 'latestBankSlip', 'latestPixCharge']))
            ->recordTitleAttribute('sequence_number')
            ->columns([
                TextColumn::make('payment_method')
                    ->label('Forma de pagamento')
                    ->formatStateUsing(fn ($state) => $state?->description() ?? '-')
                    ->toggleable(),
                TextColumn::make('sequence_number')
                    ->label('Parcela')
                    ->badge()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: false),
                TextColumn::make('description')
                    ->label('Descrição')
                    ->limit(40)
                    ->tooltip(fn ($state, $record) => $record->description)
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: false),
                TextColumn::make('due_date')
                    ->label('Vencimento')
                    ->date('d/m/Y')
                    ->sinceTooltip()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: false),
                TextColumn::make('original_amount')
                    ->label('Valor Original')
                    ->money('BRL')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('due_amount')
                    ->label('Valor Atual')
                    ->money('BRL')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: false),
                TextColumn::make('received_amount')
                    ->label('Valor Recebido')
                    ->money('BRL')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: false),
                TextColumn::make('balance_amount')
                    ->label('Saldo')
                    ->money('BRL')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn ($state) => $state?->description() ?? '-')
                    ->color(fn ($state) => $state?->color() ?? 'gray')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: false),
                TextColumn::make('received_date')
                    ->label('Data Receb.')
                    ->date('d/m/Y')
                    ->placeholder('-')
                    ->sinceTooltip()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: false),
                TextColumn::make('financialCategory.full_name')
                    ->label('Categoria')
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('financialAccount.name')
                    ->label('Conta financeira')
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('latestBankSlip.status')
                    ->label('Boleto')
                    ->badge()
                    ->formatStateUsing(fn ($state) => $state?->description() ?? '-')
                    ->color(fn ($state) => $state?->color() ?? 'gray')
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: false),
                TextColumn::make('latestBankSlip.pdf_url')
                    ->label('PDF boleto')
                    ->url(fn (?string $state): ?string => filled($state) ? $state : null, shouldOpenInNewTab: true)
                    ->formatStateUsing(fn (?string $state): string => filled($state) ? 'Abrir PDF' : '-')
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: false),
                TextColumn::make('latestPixCharge.status')
                    ->label('PIX')
                    ->badge()
                    ->formatStateUsing(fn ($state) => $state?->description() ?? '-')
                    ->color(fn ($state) => $state?->color() ?? 'gray')
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: false),
                TextColumn::make('notes')
                    ->label('Observações')
                    ->limit(40)
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('account_receivable_id')
            ->headerActions([])
            ->recordActions(ActionGroup::make([
                Action::make('openAccountReceivable')
                    ->label('Abrir conta a receber')
                    ->icon(Heroicon::ArrowTopRightOnSquare)
                    ->url(fn (AccountReceivableInstallment $record): string => AccountReceivableResource::getUrl('edit', ['record' => $record->account_receivable_id]))
                    ->visible(fn (AccountReceivableInstallment $record): bool => $this->canEditAccountReceivable($record)),
                IssueBankSlipAction::make()
                    ->label('Emitir boleto'),
                IssuePixChargeAction::make()
                    ->label('Emitir PIX'),
                PixPaymentLinkAction::make()
                    ->label('Copiar link PIX'),
                PixPaymentLinkAction::open()
                    ->label('Abrir pagamento PIX'),
                Action::make('queryBankSlip')
                    ->label('Consultar boleto')
                    ->icon(Heroicon::ArrowPath)
                    ->visible(fn (AccountReceivableInstallment $record): bool => filled($record->latestBankSlip?->provider_identification))
                    ->action(function (AccountReceivableInstallment $record): void {
                        $bankSlip = $record->latestBankSlip;

                        if (! $bankSlip) {
                            return;
                        }

                        QueryBankSlipJob::dispatch($bankSlip->id);

                        Notification::make()
                            ->title('Consulta do boleto enfileirada.')
                            ->success()
                            ->send();
                    }),
                RegisterInstallmentPaymentAction::make()
                    ->label('Registrar recebimento / antecipação')
                    ->after(function (InstallmentsRelationManager $livewire) {
                        $livewire->dispatch('refresh-page');
                    }),
                EditInstallmentAction::make()
                    ->label('Editar parcela')
                    ->after(function (InstallmentsRelationManager $livewire) {
                        $livewire->dispatch('refresh-page');
                    }),
                DeleteInstallmentAction::make()
                    ->label('Excluir parcela')
                    ->after(function (InstallmentsRelationManager $livewire) {
                        $livewire->dispatch('refresh-page');
                    }),
            ])->icon(Heroicon::Bars3)->tooltip('Ações da parcela'), position: RecordActionsPosition::BeforeColumns)
            ->toolbarActions([])
            ->emptyStateHeading('Sem registros')
            ->tap(fn (Table $table) => FinancialRecordAudit::configure($table));
    }
}
