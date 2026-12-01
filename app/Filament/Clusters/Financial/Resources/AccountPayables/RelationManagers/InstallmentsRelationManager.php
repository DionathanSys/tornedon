<?php

namespace App\Filament\Clusters\Financial\Resources\AccountPayables\RelationManagers;

use App\Filament\Clusters\Financial\Actions\IgnoreFinancialAction;
use App\Filament\Clusters\Financial\Resources\AccountPayables\RelationManagers\Actions\DeleteInstallmentAction;
use App\Filament\Clusters\Financial\Resources\AccountPayables\RelationManagers\Actions\EditInstallmentAction;
use App\Filament\Clusters\Financial\Resources\AccountPayables\RelationManagers\Actions\RegisterInstallmentPaymentAction;
use App\Filament\Clusters\Financial\Resources\Components\FinancialTableColumns;
use App\Models\AccountPayableInstallment;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Js;
use Livewire\Attributes\On;

class InstallmentsRelationManager extends RelationManager
{
    /** Private state is rebuilt on every Livewire request, including action execution. */
    private array $installmentActionPermissions = [];

    protected static string $relationship = 'installments';

    public function isReadOnly(): bool
    {
        return false;
    }

    protected static ?string $title = 'Parcelas';

    protected static ?string $modelLabel = 'Parcela';

    protected static ?string $pluralModelLabel = 'Parcelas';

    protected static string|BackedEnum|null $icon = Heroicon::QueueList;

    #[On('refresh-installments')]
    public function refreshInstallments(): void
    {
        $this->getOwnerRecord()->refresh();
        $this->flushCachedTableRecords();
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('sequence_number')
            ->description('Totais do rodapé: registros filtrados (e página atual, quando paginada). O resumo acima representa a conta inteira. Parcelas canceladas preservam seus valores históricos.')
            ->modifyQueryUsing(fn (Builder $query) => $query->where('account_payable_installments.company_id', $this->getOwnerRecord()->company_id)->with('accountPayable'))
            ->columns([
                TextColumn::make('payment_method')
                    ->label('Forma de pagamento')
                    ->formatStateUsing(fn ($state) => $state?->description() ?? '-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('sequence_number')
                    ->label('Parcela')
                    ->badge()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: false),
                TextColumn::make('due_date')
                    ->label('Vencimento')
                    ->date('d/m/Y')
                    ->description(fn (AccountPayableInstallment $record) => $this->isOverdue($record) ? 'Em atraso' : null)
                    ->color(fn (AccountPayableInstallment $record) => $this->isOverdue($record) ? 'danger' : null)
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: false),
                TextColumn::make('original_amount')
                    ->label('Valor Original')
                    ->money('BRL')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('due_amount')
                    ->label('Valor atualizado')
                    ->money('BRL')
                    ->summarize(Sum::make()->label('Atualizado · filtro')->money('BRL', divideBy: 100))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: false),
                TextColumn::make('paid_amount')
                    ->label('Valor liquidado')
                    ->money('BRL')
                    ->summarize(Sum::make()->label('Liquidado · filtro')->money('BRL', divideBy: 100))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: false),
                TextColumn::make('balance_amount')
                    ->label('Saldo')
                    ->money('BRL')
                    ->summarize(Sum::make()->label('Em aberto · filtro')->query(fn (\Illuminate\Database\Query\Builder $query) => $query
                        ->where('status', '!=', 'cancelled')->where('balance_amount', '>', 0)
                        ->when($this->getOwnerRecord()->status->value === 'cancelled', fn ($query) => $query->whereRaw('1 = 0')))->money('BRL', divideBy: 100))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: false),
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
                TextColumn::make('status')
                    ->description(fn ($record) => $record->ignored_at ? 'Ignorada no módulo' : null)
                    ->label('Situação')
                    ->badge()
                    ->formatStateUsing(fn ($state, AccountPayableInstallment $record) => $this->financialState($record)[0])
                    ->color(fn ($state, AccountPayableInstallment $record) => $this->financialState($record)[1])
                    ->tooltip(fn ($state) => 'Status cadastrado: '.($state?->description() ?? '-'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: false),
                TextColumn::make('paid_date')
                    ->label('Data Pgto.')
                    ->date('d/m/Y')
                    ->placeholder('-')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('financialCategory.full_name')
                    ->label('Categoria')
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('description')
                    ->label('Descrição')
                    ->limit(50)
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('notes')
                    ->label('Observações')
                    ->limit(40)
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('financial_state')->label('Situação financeira')->placeholder('Todas')
                    ->options(['open' => 'Em aberto', 'overdue' => 'Vencidas', 'upcoming' => 'A vencer', 'paid' => 'Pagas'])
                    ->query(function (Builder $query, array $data): Builder {
                        if (blank($data['value'] ?? null)) {
                            return $query;
                        }
                        $query->where('status', '!=', 'cancelled')
                            ->whereHas('accountPayable', fn (Builder $account) => $account->where('status', '!=', 'cancelled'));

                        return match ($data['value']) {
                            'open' => $query->where('balance_amount', '>', 0),
                            'overdue' => $query->where('balance_amount', '>', 0)->whereDate('due_date', '<', today()),
                            'upcoming' => $query->where('balance_amount', '>', 0)->whereDate('due_date', '>=', today()),
                            'paid' => $query->where('balance_amount', '<=', 0),
                            default => $query,
                        };
                    }),
            ])->persistFiltersInSession()
            ->defaultSort('sequence_number')
            ->headerActions([])
            ->recordActions(ActionGroup::make([
                $this->detailsAction(),
                Action::make('copy_bank_slip_code')
                    ->label('Copiar código do boleto')
                    ->icon(Heroicon::ClipboardDocument)
                    ->visible(fn (AccountPayableInstallment $record): bool => filled($record->bank_slip_code))
                    ->alpineClickHandler(function (AccountPayableInstallment $record): string {
                        $code = Js::from($record->bank_slip_code);

                        return "navigator.clipboard.writeText({$code}).then(() => { \$tooltip('Código do boleto copiado', { timeout: 2000 }); }).catch(() => { \$tooltip('Não foi possível copiar o código', { timeout: 3000 }); });";
                    }),
                IgnoreFinancialAction::make(),
                IgnoreFinancialAction::make(restore: true),
                RegisterInstallmentPaymentAction::make()
                    ->authorize(fn (AccountPayableInstallment $record) => $this->canAuthorizeInstallmentAction('update', $record))
                    ->tooltip('Registrar pagamento'),
                EditInstallmentAction::make()
                    ->tooltip('Editar parcela')
                    ->after(function (InstallmentsRelationManager $livewire) {
                        $livewire->dispatch('refresh-installments');
                    }),
                DeleteInstallmentAction::make()
                    ->tooltip('Excluir parcela')
                    ->after(function (InstallmentsRelationManager $livewire) {
                        $livewire->dispatch('refresh-installments');
                        $livewire->dispatch('refresh-payments');
                    }),
            ])->icon(Heroicon::Bars3)->tooltip('Ações da parcela'), position: RecordActionsPosition::BeforeColumns)
            ->recordActionsAlignment('start')
            ->recordAction('installment_details')
            ->toolbarActions([])
            ->tap(fn (Table $table) => FinancialTableColumns::configure($table))
            ->emptyStateHeading('Sem registros');
    }

    private function isOverdue(AccountPayableInstallment $record): bool
    {
        return $record->status->value !== 'cancelled' && $record->accountPayable?->status->value !== 'cancelled'
            && $record->balance_amount > 0 && $record->due_date?->lt(today());
    }

    private function canAuthorizeInstallmentAction(string $ability, AccountPayableInstallment $record): bool
    {
        $owner = $this->getOwnerRecord();
        if ((int) $record->account_payable_id !== (int) $owner->id || (int) $record->company_id !== (int) $owner->company_id) {
            return false;
        }

        // All rows share the same persisted account, tenant and policy scope. Resolve
        // the actual installment policy once per ability, not on every menu evaluation.
        return $this->installmentActionPermissions[$ability] ??= Gate::allows($ability, $record);
    }

    /** Presentation only: persisted statuses and monetary values remain untouched. */
    private function financialState(AccountPayableInstallment $record): array
    {
        return match (true) {
            $record->status->value === 'cancelled', $record->accountPayable?->status->value === 'cancelled' => ['Cancelada', 'gray'],
            $record->balance_amount <= 0 => ['Liquidada', 'success'],
            $this->isOverdue($record) => ['Vencida', 'danger'],
            $record->paid_amount > 0 => ['Parcialmente paga', 'info'],
            default => ['Em aberto', 'warning'],
        };
    }

    private function detailsAction(): Action
    {
        return Action::make('installment_details')->label('Detalhes e pagamentos')->icon('heroicon-o-eye')->slideOver()
            ->authorize(fn (AccountPayableInstallment $record) => $this->canAuthorizeInstallmentAction('view', $record))
            ->modalHeading(fn ($record) => 'Parcela '.$record->sequence_number.' · Detalhes e pagamentos')
            ->modalSubmitAction(false)->modalCancelActionLabel('Fechar')
            ->modalContent(fn (AccountPayableInstallment $record) => view('filament.financial.payable-installment-details', [
                'installment' => $record,
                'payments' => $record->payments()->where('company_id', $this->getOwnerRecord()->company_id)
                    ->with(['financialAccount', 'reconciliationComponent.group', 'cashMovements' => fn ($query) => $query
                        ->whereNull('reversed_at')->whereNull('reversal_of_id')->withExists(['statementLines', 'statementAllocations'])])
                    ->orderByDesc('payment_date')->get(),
            ]))
            ->extraModalFooterActions(function (AccountPayableInstallment $record): array {
                $actions = [RegisterInstallmentPaymentAction::make()->record($record)];
                $paymentActions = [];
                foreach ($record->payments()->where('company_id', $this->getOwnerRecord()->company_id)->with('reconciliationComponent')->get() as $payment) {
                    foreach ([Actions\EditPaymentAction::make(), Actions\DeletePaymentAction::make()] as $action) {
                        $paymentActions[] = $action->name($action->getName().'_'.$payment->id)->record($payment)
                            ->label($action->getLabel().' #'.$payment->id)
                            ->after(function (): void {
                                $this->dispatch('refresh-installments');
                                $this->dispatch('refresh-payments');
                            });
                    }
                }
                if ($paymentActions) {
                    $actions[] = ActionGroup::make($paymentActions)->label('Ações dos pagamentos')->button()->color('gray');
                }

                return $actions;
            });
    }
}
