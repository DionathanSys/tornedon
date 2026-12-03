<?php

namespace App\Filament\Clusters\Financial\Resources\AccountPayables\RelationManagers\Actions;

use App\Models\AccountPayable;
use App\Models\AccountPayableInstallment;
use App\Models\FinancialAccount;
use App\Services\AccountPayable\AccountPayableService;
use App\Support\Financial\InstallmentPaymentDifference;
use App\Support\Financial\Money as FinancialMoney;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Leandrocfe\FilamentPtbrFormFields\Money;
use Livewire\Component;

final class RegisterInstallmentPaymentAction
{
    public static function make(): Action
    {
        $displayAccess = new ListingPaymentAccess;

        return Action::make('register_payment')
            ->authorize(fn (AccountPayable|AccountPayableInstallment $record): bool => $displayAccess->allows($record))
            ->beforeFormFilled(fn (AccountPayable|AccountPayableInstallment $record) => Gate::authorize($record instanceof AccountPayable ? 'view' : 'update', $record))
            ->disabled(fn (AccountPayable|AccountPayableInstallment $record) => $record instanceof AccountPayable
                ? $record->status->value === 'cancelled' || ! $record->installments()->open()->exists()
                : $record->ignored_at || $record->status->value === 'cancelled' || $record->accountPayable?->status->value === 'cancelled' || (float) $record->balance_amount <= 0)
            ->label('Registrar pagamento')
            ->icon('heroicon-o-currency-dollar')
            ->color('success')
            ->schema(fn (Schema $schema) => $schema
                ->columns(2)
                ->components([
                    Select::make('account_payable_installment_id')->label('Parcela')
                        ->visible(fn ($record) => $record instanceof AccountPayable)
                        ->required(fn ($record) => $record instanceof AccountPayable)
                        ->default(fn ($record) => $record instanceof AccountPayable ? self::oldestOpenInstallment($record)?->id : null)
                        ->options(fn ($record) => $record instanceof AccountPayable ? $record->installments()->open()
                            ->where('company_id', Filament::getTenant()?->id)->orderBy('due_date')->orderBy('sequence_number')->orderBy('id')->get()
                            ->mapWithKeys(fn ($item) => [$item->id => 'Parcela '.$item->sequence_number.' · '.$item->due_date?->format('d/m/Y').' · R$ '.number_format($item->balance_amount, 2, ',', '.')])->all() : [])
                        ->live()->native(false)->columnSpanFull()
                        ->afterStateUpdated(function ($record, Get $get, Set $set): void {
                            $installment = self::installment($record, $get('account_payable_installment_id'));
                            $set('amount', str_replace('.', ',', FinancialMoney::decimal($installment ? FinancialMoney::stored($installment, 'balance_amount') : 0)));
                            $set('description', $installment?->description ?? $record->description);
                            $set('competence_date', null);
                        }),
                    DatePicker::make('payment_date')
                        ->label('Data do pagamento')
                        ->columnSpan(1)
                        ->default(now())
                        ->live()
                        ->required(),
                    Select::make('competence_date')
                        ->label('Competência')
                        ->options(fn ($record, Get $get): array => self::competenceOptions(self::installment($record, $get('account_payable_installment_id')), (string) $get('payment_date')))
                        ->visible(fn ($record, Get $get): bool => self::shouldAskCompetence(self::installment($record, $get('account_payable_installment_id')), (string) $get('payment_date')))
                        ->required(fn ($record, Get $get): bool => self::shouldAskCompetence(self::installment($record, $get('account_payable_installment_id')), (string) $get('payment_date')))
                        ->native(false)
                        ->helperText('Obrigatório quando o pagamento ocorre em mês diferente do vencimento.')
                        ->columnSpan(1),
                    Money::make('amount')
                        ->label('Valor pago')
                        ->columnSpan(1)
                        ->default(fn ($record) => ($record instanceof AccountPayableInstallment ? $record : self::oldestOpenInstallment($record))?->balance_amount ?? 0)
                        ->formatStateUsing(fn ($state) => number_format($state, 2, ',', '.'))
                        ->required(),
                    Money::make('interest_amount')
                        ->default(0)
                        ->label('Juros')
                        ->suffixAction(self::useDifferenceAction('interest_amount'))
                        ->columnSpan(1)
                        ->formatStateUsing(fn ($state) => number_format($state, 2, ',', '.'))
                        ->required(),
                    Money::make('fine_amount')
                        ->default(0)
                        ->label('Multa')
                        ->suffixAction(self::useDifferenceAction('fine_amount'))
                        ->columnSpan(1)
                        ->formatStateUsing(fn ($state) => number_format($state, 2, ',', '.'))
                        ->required(),
                    Money::make('discount_amount')
                        ->default(0)
                        ->label('Desconto')
                        ->suffixAction(self::useDifferenceAction('discount_amount'))
                        ->columnSpan(1)
                        ->formatStateUsing(fn ($state) => number_format($state, 2, ',', '.'))
                        ->required(),
                    TextInput::make('bank_account_id')
                        ->label('Conta bancária (ID)')
                        ->numeric()
                        ->visible(false)
                        ->columnSpan(1),
                    Select::make('financial_account_id')
                        ->label('Conta Financeira')
                        ->options(fn (): array => FinancialAccount::optionsForCompany(Filament::getTenant()->id))
                        ->default(fn (): ?int => FinancialAccount::defaultIdForCompany(Filament::getTenant()->id))
                        ->searchable()
                        ->preload()
                        ->native(false)
                        ->required()
                        ->columnSpan(1),
                    Textarea::make('description')
                        ->label('Descrição do Movimento')
                        ->rows(2)
                        ->default(fn ($record) => $record instanceof AccountPayableInstallment
                            ? ($record->description ?? $record->accountPayable?->description)
                            : (self::oldestOpenInstallment($record)?->description ?? $record->description))
                        ->maxLength(255)
                        ->columnSpanFull(),
                    Textarea::make('notes')
                        ->label('Observações')
                        ->rows(3)
                        ->columnSpanFull(),
                ]))
            ->action(function (AccountPayable|AccountPayableInstallment $record, array $data): void {
                $record = self::installment($record, $data['account_payable_installment_id'] ?? null);
                abort_unless($record && Filament::auth()->user()?->can('update', $record), 403);
                $service = app(AccountPayableService::class);
                $payment = $service->registerInstallmentPayment(
                    $record,
                    (float) ($data['amount'] ?? 0),
                    (string) ($data['payment_date'] ?? ''),
                    [
                        'interest_amount' => (float) ($data['interest_amount'] ?? 0),
                        'fine_amount' => (float) ($data['fine_amount'] ?? 0),
                        'discount_amount' => (float) ($data['discount_amount'] ?? 0),
                        'bank_account_id' => $data['bank_account_id'] ?? null,
                        'financial_account_id' => $data['financial_account_id'] ?? null,
                        'competence_date' => $data['competence_date'] ?? null,
                        'description' => $data['description'] ?? null,
                        'notes' => $data['notes'] ?? null,
                    ]
                );

                if ($service->hasError() || $payment === null) {
                    Notification::make()
                        ->title($service->getMessageUser() ?: 'Erro ao registrar pagamento da parcela.')
                        ->danger()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title($service->getMessage() ?: 'Pagamento registrado com sucesso.')
                    ->success()
                    ->send();
            })
            ->after(function (Component $livewire): void {
                if (method_exists($livewire, 'refreshAccountSummary')) {
                    $livewire->refreshAccountSummary();
                }
                $livewire->dispatch('refresh-installments');
                $livewire->dispatch('refresh-payments');
            });
    }

    private static function oldestOpenInstallment(AccountPayable $record): ?AccountPayableInstallment
    {
        return $record->installments()->open()->where('company_id', Filament::getTenant()?->id)
            ->orderBy('due_date')->orderBy('sequence_number')->orderBy('id')->first();
    }

    private static function useDifferenceAction(string $field): Action
    {
        return Action::make('use_difference')->label('Usar diferença')->icon('heroicon-o-calculator')->link()
            ->tooltip('Calcular o valor necessário para quitar o saldo com o pagamento informado')
            ->action(function (AccountPayable|AccountPayableInstallment $record, Get $get, Set $set) use ($field): void {
                $installment = self::installment($record, $get('account_payable_installment_id'))?->refresh();
                if (! $installment) {
                    Notification::make()->title('Selecione uma parcela em aberto para usar a diferença.')->warning()->send();

                    return;
                }
                abort_unless(Filament::auth()->user()?->can('update', $installment), 403);

                if ($installment->ignored_at || $installment->status->value === 'cancelled' || $installment->accountPayable?->status->value === 'cancelled') {
                    Notification::make()->title('Selecione uma parcela considerada e não cancelada.')->warning()->send();

                    return;
                }

                try {
                    $adjustments = [];
                    foreach (['interest_amount', 'fine_amount', 'discount_amount'] as $name) {
                        if ($name !== $field) {
                            $adjustments[$name] = self::formCents($get($name));
                        }
                    }
                    $difference = InstallmentPaymentDifference::calculate(
                        FinancialMoney::stored($installment, 'balance_amount'), self::formCents($get('amount')), $field, $adjustments,
                    );
                } catch (ValidationException $exception) {
                    Notification::make()->title('Não foi possível usar a diferença')
                        ->body(collect($exception->errors())->flatten()->first())->warning()->send();

                    return;
                }

                $set($field, str_replace('.', ',', FinancialMoney::decimal($difference)));
            });
    }

    private static function formCents(mixed $value): int
    {
        if (is_string($value) && str_contains($value, ',')) {
            $value = str_replace(',', '.', str_replace('.', '', $value));
        }

        return FinancialMoney::cents(blank($value) ? 0 : $value, strict: true);
    }

    private static function installment(AccountPayable|AccountPayableInstallment $record, mixed $id): ?AccountPayableInstallment
    {
        return $record instanceof AccountPayableInstallment ? $record : $record->installments()->open()
            ->where('company_id', Filament::getTenant()?->id)->find($id);
    }

    private static function shouldAskCompetence(?AccountPayableInstallment $record, ?string $paymentDate): bool
    {
        if (blank($paymentDate) || ! $record?->due_date) {
            return false;
        }

        return ! Carbon::parse($paymentDate)->isSameMonth($record->due_date);
    }

    private static function competenceOptions(?AccountPayableInstallment $record, ?string $paymentDate): array
    {
        if (blank($paymentDate) || ! $record?->due_date) {
            return [];
        }

        $paymentDate = Carbon::parse($paymentDate)->toDateString();
        $dueDate = $record->due_date->toDateString();

        return [
            $dueDate => 'Competência do vencimento ('.$record->due_date->format('m/Y').')',
            $paymentDate => 'Competência do pagamento ('.Carbon::parse($paymentDate)->format('m/Y').')',
        ];
    }
}
