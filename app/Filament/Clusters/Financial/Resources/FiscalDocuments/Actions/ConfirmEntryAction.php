<?php

namespace App\Filament\Clusters\Financial\Resources\FiscalDocuments\Actions;

use App\Enum\FiscalDocument\Status;
use App\Enum\Payment\Condition;
use App\Enum\Payment\Method as PaymentMethod;
use App\Filament\Clusters\Financial\Resources\Components\SelectFinancialCategory;
use App\Filament\Clusters\Financial\Resources\FiscalDocuments\Schemas\AcquisitionCostsSchema;
use App\Filament\Forms\Components\PaymentConditionFields;
use App\Models\CompanyCreditCard;
use App\Models\CostCenter;
use App\Models\FinancialAccount;
use App\Models\FiscalDocument;
use App\Models\ResultCenter;
use App\Models\SefazDistributionDocument;
use App\Notification\NotifyService as notify;
use App\Services\Access\UserAccessService;
use App\Services\Fiscal\Sefaz\SefazDistributionFinancialLinkService;
use App\Services\FiscalDocument\AcquisitionCostService;
use App\Services\FiscalDocument\Actions\GenerateFiscalEntryCardTransactionAction;
use App\Services\FiscalDocument\Actions\GenerateFiscalEntryPayableAction;
use App\Services\FiscalDocument\Actions\ProcessFiscalEntryStockAction;
use App\Services\PurchaseReceipt\PurchaseReceiptFiscalService;
use App\Support\Financial\FiscalEntryAmount;
use App\Support\Financial\InstallmentSchedule;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

final class ConfirmEntryAction
{
    public static function make(): Action
    {
        return Action::make('confirmEntry')
            ->label('Confirmar')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->modalWidth('7xl')
            ->modalHeading('Confirmar nota de entrada')
            ->modalSubmitActionLabel('Confirmar entrada')
            ->extraModalWindowAttributes([
                'x-on:invalid.capture.debounce.100ms' => <<<'JS'
                    new FilamentNotification()
                        .danger()
                        .title('Revise os campos da entrada')
                        .body($event.target.validationMessage)
                        .send()
                    JS,
            ])
            ->modalCancelActionLabel('Manter pendente')
            ->stickyModalFooter()
            ->modalDescription('A confirmação movimenta o estoque. Você também pode gerar uma conta a pagar ou um lançamento no cartão corporativo.')
            ->visible(fn (FiscalDocument $record): bool => ! $record->confirmed)
            ->schema(fn (Schema $schema, FiscalDocument $record): Schema => $schema
                ->columns(['default' => 1, 'md' => 2, 'xl' => 4])
                ->components(self::buildFormSchema($record)))
            ->beforeFormValidated(function (FiscalDocument $record): void {
                Log::info('ConfirmEntryAction: Confirmação solicitada', [
                    'fiscal_document_id' => $record->id,
                    'company_id' => $record->company_id,
                    'user_id' => Auth::id(),
                ]);
            })
            ->action(function (Action $action, FiscalDocument $record, array $data): void {
                // Bloqueia reprocessamento
                if ($record->confirmed) {
                    notify::error(title: 'Falha ao confirmar', message: 'Esta nota de entrada já foi confirmada.');

                    return;
                }

                try {
                    DB::transaction(function () use ($record, $data) {
                        $userId = (int) Auth::id();
                        $dfe = filled($record->document_key) ? SefazDistributionDocument::query()
                            ->where('company_id', $record->company_id)->where('document_key', $record->document_key)
                            ->lockForUpdate()->first() : null;
                        if ($dfe) {
                            app(SefazDistributionFinancialLinkService::class)->synchronize($dfe, note: $record, actorId: $userId);
                        }
                        FiscalDocument::query()->lockForUpdate()->findOrFail($record->id);
                        $record->refresh();
                        if ($record->confirmed) {
                            throw new RuntimeException('Esta nota já foi confirmada.');
                        }
                        abort_unless((int) $record->company_id === (int) Filament::getTenant()?->id, 403);
                        if ($record->receiptAllocations()->exists() && ! ($data['accept_receipt_costs'] ?? false)) {
                            throw new RuntimeException('Confira e aceite a conciliação dos custos das ordens de compra.');
                        }
                        $costService = app(AcquisitionCostService::class);
                        $costData = $costService->validate($data['acquisition_costs'] ?? ['allocation' => 'value']);
                        $costService->preview($record, $costData);
                        $record->update(['acquisition_costs' => $costData]);
                        $hasPayable = $record->accountPayables()->exists();
                        $stockProcessor = app(ProcessFiscalEntryStockAction::class);
                        $stockResult = $stockProcessor->execute($record, $userId);
                        $payableResult = [
                            'payables' => 0,
                            'errors' => [],
                        ];
                        $cardResult = [
                            'transactions' => 0,
                            'errors' => [],
                        ];

                        if (! $hasPayable && (bool) ($data['generate_account_payable_now'] ?? false)) {
                            if (($data['payment_method'] ?? null) === PaymentMethod::CREDIT_CARD->value) {
                                $cardProcessor = app(GenerateFiscalEntryCardTransactionAction::class);
                                $cardResult = $cardProcessor->execute($record, $data, $userId);
                            } else {
                                $payableProcessor = app(GenerateFiscalEntryPayableAction::class);
                                $payableResult = $payableProcessor->execute($record, $data, $userId);
                            }
                        }

                        $result = [
                            'stock_movements' => $stockResult['stock_movements'],
                            'payables' => $payableResult['payables'],
                            'card_transactions' => $cardResult['transactions'],
                            'errors' => [...$stockResult['errors'], ...$payableResult['errors'], ...$cardResult['errors']],
                        ];

                        if (! empty($result['errors'])) {
                            throw new RuntimeException(implode('; ', $result['errors']));
                        }

                        // Marca a nota como confirmada
                        $record->update([
                            'status' => Status::CONFIRMED->value,
                            'pending' => false,
                            'confirmed' => true,
                            'confirmed_at' => now(),
                            'confirmed_by' => $userId,
                            'updated_by' => $userId,
                            'financial_control_mode' => $hasPayable ? 'account_payable' : self::resolveFinancialControlMode($data),
                        ]);

                        Log::info('ConfirmEntryAction: Processamento concluído', [
                            'metodo' => __METHOD__.'@'.__LINE__,
                            'fiscal_document_id' => $record->id,
                            'stock_movements' => $result['stock_movements'],
                            'payables' => $result['payables'],
                            'card_transactions' => $result['card_transactions'],
                            'errors' => $result['errors'],
                        ]);

                        if ($result['card_transactions'] > 0) {
                            $msg = "Nota confirmada! {$result['stock_movements']} movimentação(ões) de estoque e {$result['card_transactions']} lançamento(s) no cartão corporativo gerados.";
                        } elseif ($result['payables'] > 0) {
                            $msg = "Nota confirmada! {$result['stock_movements']} movimentação(ões) de estoque e {$result['payables']} conta(s) a pagar geradas.";
                        } elseif ($hasPayable) {
                            $msg = "Nota confirmada! {$result['stock_movements']} movimentação(ões) de estoque processadas. O contas a pagar existente foi preservado.";
                        } else {
                            $msg = "Nota confirmada! {$result['stock_movements']} movimentação(ões) de estoque processadas. Nenhum lançamento financeiro foi gerado.";
                        }

                        notify::success($msg);
                    });
                } catch (\Exception $e) {
                    Log::error('ConfirmEntryAction: Erro ao processar nota de entrada', [
                        'metodo' => __METHOD__.'@'.__LINE__,
                        'fiscal_document_id' => $record->id,
                        'exception' => $e->getMessage(),
                        'trace' => $e->getTraceAsString(),
                    ]);

                    notify::error(message: 'Erro ao confirmar nota: '.$e->getMessage());
                    $action->halt();
                }
            });
    }

    private static function buildFormSchema(FiscalDocument $record): array
    {
        // Pré-calcula o total da nota a partir dos itens
        $record->loadMissing('items');
        $hasReceipts = $record->receiptAllocations()->exists();
        $hasPayable = $record->accountPayables()->exists();
        $totalAmount = FiscalEntryAmount::fromDocument($record);
        $totalFormatted = 'R$ '.number_format($totalAmount, 2, ',', '.');
        $isBpo = Filament::getCurrentPanel()?->getId() === 'bpo';
        $allows = fn (string $permission) => ! $isBpo || app(UserAccessService::class)
            ->allows(Filament::auth()->user(), Filament::getTenant(), $permission, 'bpo');
        $canPayable = $allows('account_payables.create') && $allows('account_payables.update');
        $canCard = $allows('company_card_transactions.create') && $allows('company_card_statements.create')
            && $allows('company_card_statements.update') && $allows('company_credit_cards.view');
        $methods = array_filter(PaymentMethod::toSelectArray(), fn ($method) => $method === PaymentMethod::CREDIT_CARD->value ? $canCard : $canPayable, ARRAY_FILTER_USE_KEY);

        return [
            AcquisitionCostsSchema::make($record, $hasReceipts)->columnSpanFull(),
            TextEntry::make('receipt_reconciliation')->label('Conciliação das ordens de compra')
                ->state(fn (Get $get): string => app(PurchaseReceiptFiscalService::class)->summary($record, $get('acquisition_costs')))
                ->visible($hasReceipts)->columnSpanFull(),
            Toggle::make('accept_receipt_costs')->label('Conferi as quantidades e aceito os ajustes de custo apresentados')
                ->accepted()->required()->visible($hasReceipts)->columnSpanFull(),
            TextEntry::make('existing_payable_notice')->label('Financeiro existente')
                ->state('O contas a pagar já vinculado será preservado. A confirmação processará a entrada de estoque sem gerar outra conta.')
                ->visible($hasPayable)->columnSpanFull(),
            Toggle::make('generate_account_payable_now')
                ->label('Gerar conta a pagar agora?')
                ->default($hasReceipts)
                ->visible(($canPayable || $canCard) && ! $hasPayable)
                ->live()
                ->columnSpanFull(),

            Select::make('payment_method')
                ->label('Método de Pagamento')
                ->options($methods)
                ->native(false)
                ->live()
                ->required(fn (callable $get): bool => (bool) ($get('generate_account_payable_now') ?? false))
                ->visible(fn (callable $get): bool => (bool) ($get('generate_account_payable_now') ?? false))
                ->columnSpan(['xl' => 2]),

            Select::make('company_credit_card_id')
                ->label('Cartão Corporativo')
                ->options(fn () => CompanyCreditCard::query()
                    ->where('company_id', $record->company_id)
                    ->where('active', true)
                    ->orderBy('name')
                    ->pluck('name', 'id')
                    ->toArray())
                ->native(false)
                ->searchable()
                ->preload()
                ->required(fn (callable $get): bool => (bool) ($get('generate_account_payable_now') ?? false)
                    && ($get('payment_method') ?? null) === PaymentMethod::CREDIT_CARD->value)
                ->visible(fn (callable $get): bool => (bool) ($get('generate_account_payable_now') ?? false)
                    && ($get('payment_method') ?? null) === PaymentMethod::CREDIT_CARD->value)
                ->helperText('Será usado para registrar as transações e compor a fatura do cartão.')
                ->columnSpan(['xl' => 2]),

            Select::make('payment_condition')->live()
                ->label('Condição de Pagamento')
                ->options(Condition::toGroupedSelectArray())
                ->native(false)
                ->required(fn (Get $get): bool => (bool) $get('generate_account_payable_now')
                    && $get('payment_method') === PaymentMethod::CREDIT_CARD->value)
                ->live()
                ->afterStateUpdated(function (?string $state, Set $set) use ($record): void {
                    if (! $state) {
                        return;
                    }
                    $condition = Condition::from($state);
                    $baseDate = $record->issued_at ?? now();
                    $days = $condition->days();
                    $set('due_date', Carbon::parse($baseDate)->addDays($days)->format('Y-m-d'));
                })
                ->visible(fn (Get $get): bool => (bool) $get('generate_account_payable_now')
                    && $get('payment_method') === PaymentMethod::CREDIT_CARD->value)
                ->columnSpan(['xl' => 2]),

            TextInput::make('installment_count')
                ->label('Qtd. Parcelas')
                ->integer()->minValue(1)->maxValue(999)->default(1)->required()->live()
                ->visible(fn (Get $get): bool => self::isPayable($get))
                ->helperText('O valor total da nota será distribuído entre as parcelas.')
                ->columnSpan(1),

            DatePicker::make('due_date')
                ->label('Primeiro Vencimento')
                ->displayFormat('d/m/Y')
                ->required(fn (callable $get): bool => (bool) ($get('generate_account_payable_now') ?? false)
                    && ($get('payment_method') ?? null) !== PaymentMethod::CREDIT_CARD->value)
                ->helperText('Data base para o primeiro vencimento. As demais parcelas serão calculadas a partir desta data.')
                ->default(now()->format('Y-m-d'))
                ->visible(fn (callable $get): bool => (bool) ($get('generate_account_payable_now') ?? false)
                    && ($get('payment_method') ?? null) !== PaymentMethod::CREDIT_CARD->value)
                ->columnSpan(1),

            Select::make('installment_due_mode')
                ->label('Prazo entre Parcelas')
                ->options([
                    ...Condition::installmentIntervalOptions(),
                    InstallmentSchedule::FIXED_DAY_OF_MONTH => 'Dia fixo do mês',
                    InstallmentSchedule::CUSTOM_INTERVAL_DAYS => 'Intervalo personalizado',
                ])
                ->default(Condition::DAYS_30->value)->native(false)->required()->live()
                ->visible(fn (Get $get): bool => self::isPayable($get) && (int) $get('installment_count') > 1)
                ->columnSpan(['xl' => 2]),
            TextInput::make('installment_fixed_day')
                ->label('Dia Fixo do Mês')
                ->integer()->minValue(1)->maxValue(31)->required()
                ->visible(fn (Get $get): bool => self::isPayable($get) && (int) $get('installment_count') > 1
                    && $get('installment_due_mode') === InstallmentSchedule::FIXED_DAY_OF_MONTH)
                ->helperText('Usado da 2ª parcela em diante. Se o mês não tiver esse dia, será usado o último dia do mês.')
                ->columnSpan(1),
            TextInput::make('installment_interval_days')
                ->label('Intervalo em Dias')
                ->integer()->minValue(1)->maxValue(365)->required()
                ->visible(fn (Get $get): bool => self::isPayable($get) && (int) $get('installment_count') > 1
                    && $get('installment_due_mode') === InstallmentSchedule::CUSTOM_INTERVAL_DAYS)
                ->columnSpan(1),

            DatePicker::make('card_transaction_date')
                ->label('Data da Compra no Cartão')
                ->displayFormat('d/m/Y')
                ->default($record->movement_at?->format('Y-m-d') ?? $record->issued_at?->format('Y-m-d') ?? now()->format('Y-m-d'))
                ->required(fn (callable $get): bool => (bool) ($get('generate_account_payable_now') ?? false)
                    && ($get('payment_method') ?? null) === PaymentMethod::CREDIT_CARD->value)
                ->visible(fn (callable $get): bool => (bool) ($get('generate_account_payable_now') ?? false)
                    && ($get('payment_method') ?? null) === PaymentMethod::CREDIT_CARD->value)
                ->helperText('Usada para definir competência e fatura do cartão corporativo.')
                ->columnSpan(['xl' => 2]),

            PaymentConditionFields::make(corporateCard: true)
                ->columns(1)
                ->columnSpan(1)
                ->visible(fn (Get $get): bool => (bool) $get('generate_account_payable_now')
                    && $get('payment_method') === PaymentMethod::CREDIT_CARD->value
                    && $get('payment_condition') === Condition::CUSTOM->value),

            TextInput::make('description')
                ->label('Descrição (opcional)')
                ->placeholder("Nota de Entrada #{$record->document_number}")
                ->helperText("Valor total da nota: {$totalFormatted}")
                ->maxLength(255)
                ->visible(fn (callable $get): bool => (bool) ($get('generate_account_payable_now') ?? false))
                ->columnSpanFull(),

            SelectFinancialCategory::make('category_id', 'payable')
                ->label('Categoria Financeira')
                ->visible(fn (callable $get): bool => (bool) ($get('generate_account_payable_now') ?? false)
                    && ($get('payment_method') ?? null) === PaymentMethod::CREDIT_CARD->value)
                ->columnSpan(['xl' => 2]),

            SelectFinancialCategory::make('financial_category_id', 'payable')
                ->label('Categoria Financeira')
                ->visible(fn (Get $get): bool => self::isPayable($get))
                ->helperText('A categoria será aplicada às parcelas geradas para esta conta.')
                ->columnSpan(['xl' => 2]),
            Select::make('cost_center_id')
                ->label('Centro de Custo')
                ->options(fn (): array => CostCenter::optionsForCompany($record->company_id))
                ->searchable()->preload()->native(false)
                ->visible(fn (Get $get): bool => (bool) $get('generate_account_payable_now'))
                ->columnSpan(1),
            Select::make('result_center_id')
                ->label('Centro de Resultado')
                ->options(fn (): array => ResultCenter::optionsForCompany($record->company_id))
                ->searchable()->preload()->native(false)
                ->visible(fn (Get $get): bool => self::isPayable($get))
                ->columnSpan(1),
            TextInput::make('bank_slip_number')
                ->label('Nº do Boleto')->maxLength(100)
                ->visible(fn (Get $get): bool => self::isPayable($get))
                ->columnSpan(['xl' => 2]),
            Toggle::make('is_effective')
                ->label('Efetivada?')->default(false)->live()
                ->visible(fn (Get $get): bool => self::isPayable($get))
                ->columnSpan(['xl' => 2]),
            Toggle::make('auto_register_payment_on_due_date')
                ->label('Registrar automaticamente o pagamento na data de vencimento?')
                ->default(false)->live()
                ->visible(fn (Get $get): bool => self::isPayable($get) && (bool) $get('is_effective'))
                ->helperText('Um serviço diário verifica as parcelas vencendo hoje e registra a baixa automaticamente.')
                ->columnSpanFull(),
            Select::make('auto_payment_financial_account_id')
                ->label('Conta Financeira do Pagamento Automático')
                ->options(fn (): array => FinancialAccount::optionsForCompany($record->company_id))
                ->default(fn (): ?int => FinancialAccount::defaultIdForCompany($record->company_id))
                ->searchable()->preload()->native(false)->required()
                ->visible(fn (Get $get): bool => self::isPayable($get) && (bool) $get('is_effective')
                    && (bool) $get('auto_register_payment_on_due_date'))
                ->columnSpan(['xl' => 2]),
        ];
    }

    private static function isPayable(Get $get): bool
    {
        return (bool) $get('generate_account_payable_now')
            && $get('payment_method') !== PaymentMethod::CREDIT_CARD->value;
    }

    private static function resolveFinancialControlMode(array $data): string
    {
        if (! (bool) ($data['generate_account_payable_now'] ?? false)) {
            return 'none';
        }

        return ($data['payment_method'] ?? null) === PaymentMethod::CREDIT_CARD->value
            ? 'credit_card'
            : 'account_payable';
    }
}
