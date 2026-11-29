<?php

namespace App\Services\Financial;

use App\Models\AccountPayableInstallment;
use App\Models\AccountReceivableInstallment;
use App\Models\Company;
use App\Models\User;
use App\Services\Access\CompanyAuthorization;
use App\Services\Access\UserAccessService;
use App\Services\AccountPayable\AccountPayableService;
use App\Services\AccountReceivable\AccountReceivableService;
use App\Support\Financial\InstallmentPaymentGuard;
use App\Support\Financial\Money;
use BackedEnum;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class BulkRegisterInstallmentPaymentsService
{
    public function __construct(
        private readonly AccountReceivableService $receivableService = new AccountReceivableService,
        private readonly AccountPayableService $payableService = new AccountPayableService,
        private readonly CompanyAuthorization $authorization = new CompanyAuthorization,
        private readonly UserAccessService $userAccess = new UserAccessService,
    ) {}

    public function register(Collection $installments, Company $company, User $user, array $data, ?string $panel = null, bool $payable = false): array
    {
        $model = $payable ? AccountPayableInstallment::class : AccountReceivableInstallment::class;
        $module = $payable ? 'account_payables' : 'account_receivables';
        $relationship = $payable ? 'accountPayable' : 'accountReceivable';
        $foreignKey = $payable ? 'account_payable_id' : 'account_receivable_id';
        $service = $payable ? $this->payableService : $this->receivableService;
        $useDueDate = filter_var($data['use_due_date'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $validated = Validator::make($data, [
            'use_due_date' => ['nullable', 'boolean'],
            'payment_date' => [
                Rule::requiredIf(! $useDueDate),
                'nullable',
                'date',
            ],
            'financial_account_id' => ['required', 'integer', Rule::exists('financial_accounts', 'id')->where('company_id', $company->id)],
            'financial_category_id' => ['nullable', 'integer', Rule::exists('financial_categories', 'id')->where('company_id', $company->id)],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], [
            'payment_date.required' => 'Informe a data da baixa.',
            'payment_date.date' => 'A data da baixa deve ser válida.',
            'financial_account_id.required' => 'Selecione a conta financeira para registrar as baixas.',
            'financial_account_id.exists' => 'Conta financeira não encontrada para a empresa informada.',
            'financial_category_id.exists' => 'Categoria financeira não encontrada para a empresa informada.',
        ])->validate();

        abort_unless($installments->every(fn ($installment): bool => $installment instanceof $model
            && (int) $installment->company_id === (int) $company->id), 403);
        abort_unless($this->userAccess->allows($user, $company, $module.'.access', $panel), 403);

        return DB::transaction(function () use ($installments, $company, $user, $panel, $validated, $useDueDate, $module, $relationship, $foreignKey, $service): array {
            $processed = 0;
            $skipped = 0;
            $amountCents = 0;
            $requiresRoleAuthorization = $this->authorization->requiresRoleAuthorization($user, $company, $panel);

            $installments = $installments->sortBy(fn ($installment): string => sprintf(
                '%020d:%020d',
                $installment->{$foreignKey},
                $installment->id,
            ));

            foreach ($installments as $installment) {
                $locked = InstallmentPaymentGuard::lock($installment);
                $parent = $locked->{$relationship};
                abort_unless($parent && (int) $parent->company_id === (int) $company->id, 403);

                if ($requiresRoleAuthorization) {
                    abort_unless($this->authorization->allowsRecord($user, $company, $module.'.settle', $parent), 403);
                }

                if ($locked->ignored_at
                    || self::statusValue($locked->status) === 'cancelled'
                    || self::statusValue($parent->status) === 'cancelled'
                    || Money::stored($locked, 'balance_amount') <= 0) {
                    $skipped++;

                    continue;
                }

                $paymentDate = $useDueDate
                    ? $locked->due_date->toDateString()
                    : (string) $validated['payment_date'];
                $payment = $service->registerInstallmentPayment(
                    $locked,
                    Money::decimal(Money::stored($locked, 'balance_amount')),
                    $paymentDate,
                    [
                        'user_id' => $user->id,
                        'financial_account_id' => (int) $validated['financial_account_id'],
                        'financial_category_id' => $validated['financial_category_id'] ?? null,
                        'competence_date' => $paymentDate,
                        'origin' => $useDueDate ? 'due_date' : 'manual',
                        'notes' => $validated['notes'] ?? null,
                    ],
                );

                if ($payment === null || $service->hasError()) {
                    throw ValidationException::withMessages([
                        'payment' => $service->getMessageUser() ?: "Não foi possível quitar a parcela #{$locked->id}.",
                    ]);
                }

                $processed++;
                $amountCents += Money::stored($payment);
            }

            return [
                'processed' => $processed,
                'skipped' => $skipped,
                'amount_cents' => $amountCents,
            ];
        });
    }

    private static function statusValue(mixed $status): ?string
    {
        return $status instanceof BackedEnum ? $status->value : $status;
    }
}
