<?php

namespace App\Filament\Clusters\Financial\Resources\AccountPayables\RelationManagers;

use App\Filament\Clusters\Financial\Resources\AccountPayables\RelationManagers\Actions\DeletePaymentAction;
use App\Filament\Clusters\Financial\Resources\AccountPayables\RelationManagers\Actions\EditPaymentAction;
use App\Filament\Clusters\Financial\Resources\Components\FinancialTableColumns;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Table;
use Livewire\Attributes\On;

class PaymentsRelationManager extends RelationManager
{
    protected static string $relationship = 'payments';

    public function isReadOnly(): bool
    {
        return false;
    }

    protected static ?string $title = 'Pagamentos';

    protected static ?string $modelLabel = 'Pagamento';

    protected static ?string $pluralModelLabel = 'Pagamentos';

    protected static string|BackedEnum|null $icon = Heroicon::Banknotes;

    #[On('refresh-payments')]
    public function refreshPayments(): void
    {
        $this->getOwnerRecord()->refresh();
        $this->flushCachedTableRecords();
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('id')
            ->columns([
                TextColumn::make('installment.sequence_number')
                    ->label('Parcela')
                    ->badge()
                    ->sortable(),
                TextColumn::make('payment_date')
                    ->label('Data')
                    ->date('d/m/Y')
                    ->sortable(),
                TextColumn::make('reconciliationComponent.bank_reconciliation_group_id')
                    ->label('Recebimento de origem')
                    ->formatStateUsing(fn ($state, $record) => '#'.$state.' · '.$record->reconciliationComponent?->group?->status)
                    ->placeholder('-')->toggleable(),
                TextColumn::make('amount')
                    ->label('Valor Pago')
                    ->money('BRL')
                    ->sortable(),
                TextColumn::make('interest_amount')
                    ->label('Juros')
                    ->money('BRL')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('fine_amount')
                    ->label('Multa')
                    ->money('BRL')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('discount_amount')
                    ->label('Desconto')
                    ->money('BRL')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('financialAccount.name')
                    ->label('Conta')
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: false),
                TextColumn::make('description')
                    ->label('Descrição')
                    ->limit(50)
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: false),
                TextColumn::make('notes')
                    ->label('Observações')
                    ->limit(40)
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: false),
            ])
            ->defaultSort('payment_date', 'desc')
            ->headerActions([])
            ->recordActions([
                ActionGroup::make([
                    EditPaymentAction::make()
                        ->grouped()->hiddenLabel(false)
                        ->after(function (PaymentsRelationManager $livewire) {
                            $livewire->dispatch('refresh-payments');
                            $livewire->dispatch('refresh-installments');
                        }),
                    DeletePaymentAction::make()
                        ->grouped()->hiddenLabel(false)
                        ->after(function (PaymentsRelationManager $livewire) {
                            $livewire->dispatch('refresh-payments');
                            $livewire->dispatch('refresh-installments');
                        }),
                ])->icon(Heroicon::Bars3)->label('Ações do pagamento')->tooltip('Ações do pagamento')->iconButton(),
            ])
            ->recordActionsPosition(RecordActionsPosition::BeforeColumns)
            ->recordActionsAlignment('start')
            ->toolbarActions([])
            ->tap(fn (Table $table) => FinancialTableColumns::configure($table))
            ->emptyStateHeading('Nenhum pagamento registrado')
            ->emptyStateDescription('Os pagamentos desta conta a pagar aparecerao aqui.');
    }
}
