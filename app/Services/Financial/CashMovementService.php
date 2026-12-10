<?php

namespace App\Services\Financial;

use App\Enum\Financial\CashMovementDirection;
use App\Models\AccountPayableInstallmentPayment;
use App\Models\AccountReceivableInstallmentPayment;
use App\Models\CashMovement;
use App\Models\Company;
use App\Models\FinancialAccount;
use App\Models\FinancialCategory;
use App\Models\Partner;
use App\Services\Access\RoleRecordScope;
use App\Services\AccountPayable\AccountPayableService;
use App\Services\AccountPayable\Actions\Installment\SyncAccountPayableStatusFromInstallmentsAction;
use App\Services\AccountReceivable\AccountReceivableService;
use App\Services\Audit\AuditRecorder;
use App\Support\Financial\GroupedFinancialEffect;
use App\Support\Financial\InstallmentDescription;
use App\Support\Financial\InstallmentPaymentGuard;
use App\Support\Financial\Money;
use App\Traits\HandlesServiceResponse;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CashMovementService
{
    use HandlesServiceResponse;

    public function __construct(
        private readonly FinancialClassificationService $classificationService = new FinancialClassificationService,
    ) {}

    public function syncForPayablePayment(AccountPayableInstallmentPayment $payment, ?int $userId = null): ?CashMovement
    {
        return $this->syncFromPayment(
            payment: $payment->loadMissing('installment.accountPayable.supplier'),
            direction: CashMovementDirection::OUTFLOW,
            categoryScope: 'payable',
            descriptionPrefix: 'Pagamento',
            userId: $userId,
        );
    }

    public function syncForReceivablePayment(AccountReceivableInstallmentPayment $payment, ?int $userId = null): ?CashMovement
    {
        return $this->syncFromPayment(
            payment: $payment->loadMissing('installment.accountReceivable.customer'),
            direction: CashMovementDirection::INFLOW,
            categoryScope: 'receivable',
            descriptionPrefix: 'Recebimento',
            userId: $userId,
        );
    }

    public function reverseForPayablePayment(AccountPayableInstallmentPayment $payment, ?int $userId = null, ?string $date = null): ?CashMovement
    {
        return $this->reverseForOrigin(AccountPayableInstallmentPayment::class, $payment->id, $userId, $date);
    }

    public function reverseForReceivablePayment(AccountReceivableInstallmentPayment $payment, ?int $userId = null, ?string $date = null): ?CashMovement
    {
        return $this->reverseForOrigin(AccountReceivableInstallmentPayment::class, $payment->id, $userId, $date);
    }

    public function deleteOrReverseForPayablePayment(AccountPayableInstallmentPayment $payment, ?int $userId = null): ?CashMovement
    {
        return $this->deleteOrReverseForOrigin(AccountPayableInstallmentPayment::class, $payment->id, $userId);
    }

    public function deleteOrReverseForReceivablePayment(AccountReceivableInstallmentPayment $payment, ?int $userId = null): ?CashMovement
    {
        return $this->deleteOrReverseForOrigin(AccountReceivableInstallmentPayment::class, $payment->id, $userId);
    }

    public function createManual(array $data, ?int $userId = null): ?CashMovement
    {
        $this->resetResponse();

        try {
            return DB::transaction(function () use ($data, $userId) {
                $audit = app(AuditRecorder::class);
                $this->assertAmountIsPositive((float) ($data['amount'] ?? 0));

                $companyId = (int) $data['company_id'];
                $account = $this->resolveFinancialAccount((int) $data['financial_account_id'], $companyId);
                $category = $this->classificationService->assertCategoryIsUsable(
                    (int) $data['financial_category_id'],
                    $companyId,
                    'cash_movement'
                );
                $costCenterId = $this->classificationService->assertCostCenterBelongsToCompany(
                    isset($data['cost_center_id']) && filled($data['cost_center_id']) ? (int) $data['cost_center_id'] : null,
                    $companyId,
                );
                $resultCenterId = $this->classificationService->assertResultCenterBelongsToCompany(
                    isset($data['result_center_id']) && filled($data['result_center_id']) ? (int) $data['result_center_id'] : null,
                    $companyId,
                );
                $counterpartyPartner = $this->resolveCounterpartyPartner($data['counterparty_partner_id'] ?? null);
                $manualCounterpartyName = $this->normalizeCounterpartyName($data['manual_counterparty_name'] ?? null);
                $counterpartyFinancialAccount = $this->resolveCounterpartyFinancialAccount(
                    companyId: $companyId,
                    financialAccountId: $account->id,
                    counterpartyFinancialAccountId: $data['counterparty_financial_account_id'] ?? null,
                );

                $movement = CashMovement::create([
                    'company_id' => $companyId,
                    'financial_account_id' => $account->id,
                    'financial_category_id' => $category->id,
                    'chart_account_id' => $category->chart_account_id,
                    'cost_center_id' => $costCenterId,
                    'result_center_id' => $resultCenterId,
                    'direction' => $data['direction'],
                    'transaction_date' => $data['transaction_date'],
                    'competence_date' => $data['competence_date'] ?? $data['transaction_date'],
                    'amount' => $data['amount'],
                    'description' => $data['description'],
                    'origin_type' => 'manual',
                    'origin_id' => null,
                    'counterparty_partner_id' => $counterpartyPartner?->id,
                    'manual_counterparty_name' => $manualCounterpartyName,
                    'counterparty_financial_account_id' => $counterpartyFinancialAccount?->id,
                    'transfer_group_id' => $data['transfer_group_id'] ?? null,
                    'notes' => $data['notes'] ?? null,
                    'participants_snapshot' => $this->buildParticipantsSnapshot(
                        companyId: $companyId,
                        financialAccount: $account,
                        counterpartyPartner: $counterpartyPartner,
                        manualCounterpartyName: $manualCounterpartyName,
                        counterpartyFinancialAccount: $counterpartyFinancialAccount,
                    ),
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ]);

                $audit->recordModelEvent(
                    $movement,
                    'cash_movement.created',
                    'Movimento financeiro criado',
                    null,
                    $audit->snapshot($movement),
                    $userId,
                );

                $this->setSuccess('Movimento financeiro criado com sucesso.');

                return $movement;
            });
        } catch (ValidationException $e) {
            $this->setError('Falha de validação do movimento financeiro.', $e->errors(), 422);

            return null;
        } catch (\Exception $e) {
            $this->setError('Erro ao criar movimento financeiro.');

            Log::error($this->getMessage(), [
                'metodo' => __METHOD__.'@'.__LINE__,
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'payload' => $data,
            ]);

            return null;
        }
    }

    public function deleteSafely(CashMovement $movement, ?int $userId = null): bool
    {
        $this->resetResponse();

        try {
            return DB::transaction(function () use ($movement, $userId): bool {
                $movement = CashMovement::query()->where('company_id', $movement->company_id)->lockForUpdate()->find($movement->id);

                if (! $movement) {
                    $this->setSuccess('Movimento financeiro já removido.');

                    return true;
                }

                if ($movement->reversal_of_id) {
                    $movement = CashMovement::query()->where('company_id', $movement->company_id)->lockForUpdate()->findOrFail($movement->reversal_of_id);
                }

                if ($movement->isTransfer()) {
                    throw ValidationException::withMessages([
                        'movement' => ['Transferencias devem ser estornadas pela acao propria.'],
                    ]);
                }

                $related = $movement->reversals()->withoutGlobalScope(RoleRecordScope::class)->orderBy('id')->lockForUpdate()->get();
                foreach ($related as $reversal) {
                    if ((int) $reversal->financial_account_id !== (int) $movement->financial_account_id || $reversal->direction === $movement->direction || $reversal->reversals()->exists()) {
                        throw ValidationException::withMessages(['movement' => ['O conjunto de estornos possui vínculos incompatíveis para exclusão.']]);
                    }
                }
                foreach ($related->prepend($movement) as $item) {
                    if ((int) $item->company_id !== (int) $movement->company_id
                        || DB::table('bank_statement_lines')->where('cash_movement_id', $item->id)->exists()
                        || DB::table('bank_statement_allocations')->where('cash_movement_id', $item->id)->exists()) {
                        throw ValidationException::withMessages(['movement' => ['Desfaça a conciliação do registro original e de seus estornos antes de excluir.']]);
                    }
                    GroupedFinancialEffect::assertMutable($item);
                }

                // Delete the complete correction pair, never an isolated reversal.
                foreach ($related->where('id', '!=', $movement->id) as $reversal) {
                    $this->deleteStandaloneMovement($reversal, $userId);
                }

                if ($movement->origin_type === AccountReceivableInstallmentPayment::class && $movement->origin_id !== null) {
                    $payment = AccountReceivableInstallmentPayment::query()->where('company_id', $movement->company_id)->find($movement->origin_id);

                    if (! $payment) {
                        if (DB::table('account_receivable_installment_payments')->where('id', $movement->origin_id)->exists()) {
                            throw ValidationException::withMessages(['movement' => ['A baixa vinculada não está disponível para exclusão nesta empresa ou com suas permissões.']]);
                        }

                        return $this->deleteStandaloneMovement($movement, $userId);
                    }

                    $service = app(AccountReceivableService::class);

                    if (Money::stored($payment, 'returned_amount') > 0 && $related->count() > 1
                        && ! $payment->bank_confirmed_at && ! $payment->bank_slip_id && ! $payment->pix_charge_id
                        && Money::sum($related->where('id', '!=', $movement->id), 'amount') === Money::stored($payment, 'returned_amount')) {
                        $payment->update(['returned_amount' => '0.00']);
                    }

                    if (! $service->deleteInstallmentPayment($payment, correction: true)) {
                        throw ValidationException::withMessages([
                            'movement' => [$service->getMessageUser() ?: $service->getMessage() ?: 'Nao foi possivel desfazer o recebimento vinculado.'],
                        ]);
                    }

                    $this->setSuccess('Recebimento vinculado desfeito com sucesso.');

                    return true;
                }

                if ($movement->origin_type === AccountPayableInstallmentPayment::class && $movement->origin_id !== null) {
                    $payment = AccountPayableInstallmentPayment::query()->where('company_id', $movement->company_id)->find($movement->origin_id);

                    if (! $payment) {
                        if (DB::table('account_payable_installment_payments')->where('id', $movement->origin_id)->exists()) {
                            throw ValidationException::withMessages(['movement' => ['A baixa vinculada não está disponível para exclusão nesta empresa ou com suas permissões.']]);
                        }

                        return $this->deleteStandaloneMovement($movement, $userId);
                    }

                    $service = app(AccountPayableService::class);

                    if (! $service->deleteInstallmentPayment($payment)) {
                        throw ValidationException::withMessages([
                            'movement' => [$service->getMessageUser() ?: $service->getMessage() ?: 'Nao foi possivel desfazer o pagamento vinculado.'],
                        ]);
                    }

                    $this->setSuccess('Pagamento vinculado desfeito com sucesso.');

                    return true;
                }

                return $this->deleteStandaloneMovement($movement, $userId);
            });
        } catch (ValidationException $e) {
            $this->setError('Falha ao excluir movimento financeiro.', $e->errors(), 422);

            return false;
        } catch (\Exception $e) {
            $this->setError('Erro ao excluir movimento financeiro.');

            Log::error($this->getMessage(), [
                'metodo' => __METHOD__.'@'.__LINE__,
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'movement_id' => $movement->id,
            ]);

            return false;
        }
    }

    /** An actual return is distinct from unlinking a bank reconciliation or deleting a mistake. */
    public function reverseMovement(CashMovement $movement, string $date, string $reason, ?int $userId = null): ?CashMovement
    {
        $this->resetResponse();

        try {
            Validator::make(compact('date', 'reason'), [
                'date' => ['required', 'date_format:Y-m-d'], 'reason' => ['required', 'string', 'max:2000'],
            ])->validate();

            return DB::transaction(function () use ($movement, $date, $reason, $userId) {
                $movement = CashMovement::query()->where('company_id', $movement->company_id)->lockForUpdate()->findOrFail($movement->id);
                GroupedFinancialEffect::assertMutable($movement);
                if ($movement->isTransfer() || $movement->reversal_of_id || $movement->reversed_at || $movement->reversals()->exists()) {
                    throw ValidationException::withMessages(['movement' => 'Use o fluxo próprio para transferências. Um registro já estornado não pode ser estornado novamente.']);
                }
                if ($date < $movement->transaction_date->toDateString()) {
                    throw ValidationException::withMessages(['date' => 'A data do estorno não pode ser anterior ao movimento original.']);
                }
                $payment = match ($movement->origin_type) {
                    AccountReceivableInstallmentPayment::class => AccountReceivableInstallmentPayment::query()->where('company_id', $movement->company_id)->lockForUpdate()->findOrFail($movement->origin_id),
                    AccountPayableInstallmentPayment::class => AccountPayableInstallmentPayment::query()->where('company_id', $movement->company_id)->lockForUpdate()->findOrFail($movement->origin_id),
                    default => null,
                };
                if ($payment && ($payment->bank_confirmed_at || $payment->getAttribute('bank_slip_id') || $payment->getAttribute('pix_charge_id') || Money::stored($payment, 'returned_amount') > 0)) {
                    throw ValidationException::withMessages(['movement' => 'Pagamento bancário confirmado ou já devolvido exige o fluxo próprio de devolução.']);
                }
                $audit = app(AuditRecorder::class);
                $before = $audit->snapshot($movement);
                $reversal = new CashMovement($movement->only($movement->getFillable()));
                $reversal->fill([
                    'direction' => $movement->direction === CashMovementDirection::INFLOW ? CashMovementDirection::OUTFLOW : CashMovementDirection::INFLOW,
                    'transaction_date' => $date, 'competence_date' => $date,
                    'description' => 'Estorno: '.$movement->description, 'notes' => $reason,
                    'origin_type' => CashMovement::FINANCIAL_RETURN, 'origin_id' => null, 'transfer_group_id' => null,
                    'reversal_of_id' => $movement->id, 'reversed_at' => null,
                    'created_by' => $userId, 'updated_by' => $userId,
                ]);
                $reversal->save();
                $movement->update(['reversed_at' => now(), 'updated_by' => $userId]);
                if ($payment) {
                    InstallmentPaymentGuard::lock($payment->installment);
                    $payment->update(['returned_amount' => Money::decimal(Money::stored($payment))]);
                    if ($payment instanceof AccountReceivableInstallmentPayment) {
                        app(AccountReceivableService::class)->resynchronizeAfterBankReturn($payment->installment->fresh());
                    } else {
                        app(AccountPayableService::class)->recalculatePayableInstallment($payment->installment->fresh());
                        $sync = new SyncAccountPayableStatusFromInstallmentsAction($payment->installment->accountPayable);
                        if ($sync->execute() === null || $sync->hasError()) {
                            throw ValidationException::withMessages(['movement' => 'Não foi possível atualizar a conta a pagar.']);
                        }
                    }
                }
                $audit->recordModelEvent($movement, 'cash_movement.reversed', 'Estorno financeiro registrado', $before, $audit->snapshot($movement->fresh()), $userId, metadata: ['reason' => $reason, 'date' => $date, 'reversal_id' => $reversal->id]);
                $this->setSuccess('Estorno registrado na data informada.');

                return $reversal;
            });
        } catch (ValidationException $e) {
            $this->setError('Não foi possível estornar o movimento.', $e->errors(), 422);

            return null;
        } catch (\Exception $e) {
            Log::error('Erro ao estornar movimento financeiro.', ['movement_id' => $movement->id, 'exception' => $e]);
            $this->setError('Erro ao estornar movimento financeiro.');

            return null;
        }
    }

    public function updateManual(CashMovement $movement, array $data, ?int $userId = null): ?CashMovement
    {
        $this->resetResponse();

        try {
            return DB::transaction(function () use ($movement, $data, $userId) {
                $movement = CashMovement::query()->lockForUpdate()->findOrFail($movement->id);
                if ($movement->origin_type !== 'manual' || $movement->reversal_of_id !== null || $movement->reversed_at !== null || $movement->hasStatementLinks()) {
                    throw ValidationException::withMessages([
                        'movement' => ['Somente movimentos manuais não conciliados e não estornados podem ser editados.'],
                    ]);
                }
                $audit = app(AuditRecorder::class);
                $before = $audit->snapshot($movement);

                if ($this->isTransferMovement($movement)) {
                    throw ValidationException::withMessages([
                        'transfer_group_id' => ['Transferencias devem ser editadas pelo fluxo especifico de transferencia.'],
                    ]);
                }

                $accountId = (int) ($data['financial_account_id'] ?? $movement->financial_account_id);
                $companyId = (int) $movement->company_id;
                if (isset($data['company_id']) && (int) $data['company_id'] !== $companyId) {
                    throw ValidationException::withMessages(['company_id' => ['Não é possível alterar a empresa do movimento.']]);
                }
                $categoryId = (int) ($data['financial_category_id'] ?? $movement->financial_category_id);
                $this->assertAmountIsPositive((float) ($data['amount'] ?? $movement->amount));

                $account = $this->resolveFinancialAccount($accountId, $companyId);
                $category = $this->classificationService->assertCategoryIsUsable($categoryId, $companyId, 'cash_movement');
                $costCenterId = $this->classificationService->assertCostCenterBelongsToCompany(
                    array_key_exists('cost_center_id', $data) && filled($data['cost_center_id']) ? (int) $data['cost_center_id'] : $movement->cost_center_id,
                    $companyId,
                );
                $resultCenterId = $this->classificationService->assertResultCenterBelongsToCompany(
                    array_key_exists('result_center_id', $data) && filled($data['result_center_id']) ? (int) $data['result_center_id'] : $movement->result_center_id,
                    $companyId,
                );
                $counterpartyPartner = $this->resolveCounterpartyPartner(
                    array_key_exists('counterparty_partner_id', $data)
                        ? $data['counterparty_partner_id']
                        : $movement->counterparty_partner_id
                );
                $manualCounterpartyName = $this->normalizeCounterpartyName(
                    array_key_exists('manual_counterparty_name', $data)
                        ? $data['manual_counterparty_name']
                        : $movement->manual_counterparty_name
                );
                $counterpartyFinancialAccount = $this->resolveCounterpartyFinancialAccount(
                    companyId: $companyId,
                    financialAccountId: $account->id,
                    counterpartyFinancialAccountId: array_key_exists('counterparty_financial_account_id', $data)
                        ? $data['counterparty_financial_account_id']
                        : $movement->counterparty_financial_account_id,
                );

                $movement->update([
                    'financial_account_id' => $account->id,
                    'financial_category_id' => $category->id,
                    'chart_account_id' => $category->chart_account_id,
                    'cost_center_id' => $costCenterId,
                    'result_center_id' => $resultCenterId,
                    'direction' => $data['direction'] ?? $movement->direction?->value,
                    'transaction_date' => $data['transaction_date'] ?? $movement->transaction_date?->toDateString(),
                    'competence_date' => $data['competence_date'] ?? $movement->competence_date?->toDateString() ?? $data['transaction_date'] ?? $movement->transaction_date?->toDateString(),
                    'amount' => $data['amount'] ?? $movement->amount,
                    'description' => $data['description'] ?? $movement->description,
                    'counterparty_partner_id' => $counterpartyPartner?->id,
                    'manual_counterparty_name' => $manualCounterpartyName,
                    'counterparty_financial_account_id' => $counterpartyFinancialAccount?->id,
                    'transfer_group_id' => $data['transfer_group_id'] ?? $movement->transfer_group_id,
                    'notes' => $data['notes'] ?? $movement->notes,
                    'participants_snapshot' => $this->buildParticipantsSnapshot(
                        companyId: $companyId,
                        financialAccount: $account,
                        counterpartyPartner: $counterpartyPartner,
                        manualCounterpartyName: $manualCounterpartyName,
                        counterpartyFinancialAccount: $counterpartyFinancialAccount,
                    ),
                    'updated_by' => $userId,
                ]);

                $movement->refresh();
                $audit->recordModelEvent(
                    $movement,
                    'cash_movement.updated',
                    'Movimento financeiro atualizado',
                    $before,
                    $audit->snapshot($movement),
                    $userId,
                );

                $this->setSuccess('Movimento financeiro atualizado com sucesso.');

                return $movement->fresh();
            });
        } catch (ValidationException $e) {
            $this->setError('Falha de validação do movimento financeiro.', $e->errors(), 422);

            return null;
        } catch (\Exception $e) {
            $this->setError('Erro ao atualizar movimento financeiro.');

            Log::error($this->getMessage(), [
                'metodo' => __METHOD__.'@'.__LINE__,
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'movement_id' => $movement->id,
                'payload' => $data,
            ]);

            return null;
        }
    }

    public function createTransfer(array $data, ?int $userId = null): ?CashMovement
    {
        $this->resetResponse();

        try {
            return DB::transaction(function () use ($data, $userId) {
                $audit = app(AuditRecorder::class);
                $companyId = (int) $data['company_id'];
                $amount = (float) ($data['amount'] ?? 0);
                $this->assertAmountIsPositive($amount);

                $sourceAccount = $this->resolveFinancialAccount((int) $data['source_financial_account_id'], $companyId);
                $destinationAccount = $this->resolveCounterpartyFinancialAccount(
                    companyId: $companyId,
                    financialAccountId: $sourceAccount->id,
                    counterpartyFinancialAccountId: $data['destination_financial_account_id'] ?? null,
                );
                $category = $this->classificationService->assertCategoryIsUsable(
                    (int) $data['financial_category_id'],
                    $companyId,
                    'cash_movement'
                );
                $transferGroupId = (string) Str::uuid();

                $outflow = $this->createTransferMovement(
                    companyId: $companyId,
                    account: $sourceAccount,
                    counterpartyAccount: $destinationAccount,
                    category: $category,
                    direction: CashMovementDirection::OUTFLOW,
                    transactionDate: (string) $data['transaction_date'],
                    amount: $amount,
                    description: (string) $data['description'],
                    notes: $data['notes'] ?? null,
                    transferGroupId: $transferGroupId,
                    userId: $userId,
                );

                $this->createTransferMovement(
                    companyId: $companyId,
                    account: $destinationAccount,
                    counterpartyAccount: $sourceAccount,
                    category: $category,
                    direction: CashMovementDirection::INFLOW,
                    transactionDate: (string) $data['transaction_date'],
                    amount: $amount,
                    description: (string) $data['description'],
                    notes: $data['notes'] ?? null,
                    transferGroupId: $transferGroupId,
                    userId: $userId,
                );

                $outflow->refresh();
                $audit->recordModelEvent(
                    $outflow,
                    'cash_movement.transfer_created',
                    'Transferência entre contas criada',
                    null,
                    $audit->snapshot($outflow),
                    $userId,
                    null,
                    [
                        'transfer_group_id' => $transferGroupId,
                        'destination_financial_account_id' => $destinationAccount->id,
                    ],
                );

                $this->setSuccess('Transferencia entre contas criada com sucesso.', [
                    'transfer_group_id' => $transferGroupId,
                ]);

                return $outflow->fresh();
            });
        } catch (ValidationException $e) {
            $this->setError('Falha de validação da transferência.', $e->errors(), 422);

            return null;
        } catch (\Exception $e) {
            $this->setError('Erro ao criar transferência entre contas.');

            Log::error($this->getMessage(), [
                'metodo' => __METHOD__.'@'.__LINE__,
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'payload' => $data,
            ]);

            return null;
        }
    }

    public function updateTransfer(CashMovement $movement, array $data, ?int $userId = null): ?CashMovement
    {
        $this->resetResponse();

        try {
            return DB::transaction(function () use ($movement, $data, $userId) {
                $audit = app(AuditRecorder::class);
                [$outflow, $inflow] = $this->resolveTransferPair($movement);
                $before = $audit->snapshot($movement);

                if ($outflow->reversed_at !== null || $inflow->reversed_at !== null) {
                    throw ValidationException::withMessages([
                        'transfer_group_id' => ['Transferencias estornadas nao podem ser editadas.'],
                    ]);
                }

                if ($outflow->hasStatementLinks() || $inflow->hasStatementLinks()) {
                    throw ValidationException::withMessages(['movement' => ['Desfaça a conciliação antes de editar a transferência.']]);
                }

                $companyId = (int) $movement->company_id;
                if (isset($data['company_id']) && (int) $data['company_id'] !== $companyId) {
                    throw ValidationException::withMessages(['company_id' => ['Não é possível alterar a empresa da transferência.']]);
                }
                $amount = (float) ($data['amount'] ?? $movement->amount);
                $this->assertAmountIsPositive($amount);

                $sourceAccount = $this->resolveFinancialAccount((int) $data['source_financial_account_id'], $companyId);
                $destinationAccount = $this->resolveCounterpartyFinancialAccount(
                    companyId: $companyId,
                    financialAccountId: $sourceAccount->id,
                    counterpartyFinancialAccountId: $data['destination_financial_account_id'] ?? null,
                );
                $category = $this->classificationService->assertCategoryIsUsable(
                    (int) $data['financial_category_id'],
                    $companyId,
                    'cash_movement'
                );

                $commonData = [
                    'company_id' => $companyId,
                    'financial_category_id' => $category->id,
                    'chart_account_id' => $category->chart_account_id,
                    'transaction_date' => $data['transaction_date'],
                    'amount' => $amount,
                    'description' => $data['description'],
                    'notes' => $data['notes'] ?? null,
                    'updated_by' => $userId,
                ];

                $outflow->update([
                    ...$commonData,
                    'financial_account_id' => $sourceAccount->id,
                    'direction' => CashMovementDirection::OUTFLOW->value,
                    'counterparty_financial_account_id' => $destinationAccount->id,
                    'participants_snapshot' => $this->buildParticipantsSnapshot(
                        companyId: $companyId,
                        financialAccount: $sourceAccount,
                        counterpartyPartner: null,
                        manualCounterpartyName: null,
                        counterpartyFinancialAccount: $destinationAccount,
                    ),
                ]);

                $inflow->update([
                    ...$commonData,
                    'financial_account_id' => $destinationAccount->id,
                    'direction' => CashMovementDirection::INFLOW->value,
                    'counterparty_financial_account_id' => $sourceAccount->id,
                    'participants_snapshot' => $this->buildParticipantsSnapshot(
                        companyId: $companyId,
                        financialAccount: $destinationAccount,
                        counterpartyPartner: null,
                        manualCounterpartyName: null,
                        counterpartyFinancialAccount: $sourceAccount,
                    ),
                ]);

                $targetMovement = $movement->direction === CashMovementDirection::OUTFLOW
                    ? $outflow->fresh()
                    : $inflow->fresh();

                $audit->recordModelEvent(
                    $targetMovement,
                    'cash_movement.updated',
                    'Transferência entre contas atualizada',
                    $before,
                    $audit->snapshot($targetMovement),
                    $userId,
                    null,
                    [
                        'transfer_group_id' => $movement->transfer_group_id,
                        'source_financial_account_id' => $sourceAccount->id,
                        'destination_financial_account_id' => $destinationAccount->id,
                    ],
                );

                $this->setSuccess('Transferencia entre contas atualizada com sucesso.');

                return $targetMovement;
            });
        } catch (ValidationException $e) {
            $this->setError('Falha de validação da transferência.', $e->errors(), 422);

            return null;
        } catch (\Exception $e) {
            $this->setError('Erro ao atualizar transferência entre contas.');

            Log::error($this->getMessage(), [
                'metodo' => __METHOD__.'@'.__LINE__,
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'movement_id' => $movement->id,
                'payload' => $data,
            ]);

            return null;
        }
    }

    public function reverseTransfer(CashMovement $movement, ?int $userId = null): ?CashMovement
    {
        $this->resetResponse();

        try {
            return DB::transaction(function () use ($movement, $userId) {
                $audit = app(AuditRecorder::class);
                [$outflow, $inflow] = $this->resolveTransferPair($movement);
                $before = $audit->snapshot($movement);

                if (
                    $outflow->reversed_at !== null
                    || $inflow->reversed_at !== null
                    || $outflow->reversals()->exists()
                    || $inflow->reversals()->exists()
                ) {
                    throw ValidationException::withMessages([
                        'transfer_group_id' => ['Esta transferencia ja foi estornada anteriormente.'],
                    ]);
                }

                $outflowReversal = CashMovement::create([
                    'company_id' => $outflow->company_id,
                    'financial_account_id' => $outflow->financial_account_id,
                    'financial_category_id' => $outflow->financial_category_id,
                    'chart_account_id' => $outflow->chart_account_id,
                    'cost_center_id' => $outflow->cost_center_id,
                    'result_center_id' => $outflow->result_center_id,
                    'direction' => CashMovementDirection::INFLOW->value,
                    'transaction_date' => now()->toDateString(),
                    'competence_date' => now()->toDateString(),
                    'amount' => $outflow->amount,
                    'description' => 'Estorno: '.$outflow->description,
                    'origin_type' => 'manual',
                    'origin_id' => null,
                    'counterparty_partner_id' => null,
                    'counterparty_financial_account_id' => $outflow->counterparty_financial_account_id,
                    'transfer_group_id' => $outflow->transfer_group_id,
                    'notes' => $outflow->notes,
                    'participants_snapshot' => $outflow->participants_snapshot,
                    'reversal_of_id' => $outflow->id,
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ]);

                CashMovement::create([
                    'company_id' => $inflow->company_id,
                    'financial_account_id' => $inflow->financial_account_id,
                    'financial_category_id' => $inflow->financial_category_id,
                    'chart_account_id' => $inflow->chart_account_id,
                    'cost_center_id' => $inflow->cost_center_id,
                    'result_center_id' => $inflow->result_center_id,
                    'direction' => CashMovementDirection::OUTFLOW->value,
                    'transaction_date' => now()->toDateString(),
                    'competence_date' => now()->toDateString(),
                    'amount' => $inflow->amount,
                    'description' => 'Estorno: '.$inflow->description,
                    'origin_type' => 'manual',
                    'origin_id' => null,
                    'counterparty_partner_id' => null,
                    'counterparty_financial_account_id' => $inflow->counterparty_financial_account_id,
                    'transfer_group_id' => $inflow->transfer_group_id,
                    'notes' => $inflow->notes,
                    'participants_snapshot' => $inflow->participants_snapshot,
                    'reversal_of_id' => $inflow->id,
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ]);

                $timestamp = now();

                $outflow->update([
                    'reversed_at' => $timestamp,
                    'updated_by' => $userId,
                ]);

                $inflow->update([
                    'reversed_at' => $timestamp,
                    'updated_by' => $userId,
                ]);

                $this->setSuccess('Transferencia entre contas estornada com sucesso.');

                $targetMovement = $movement->id === $outflow->id
                    ? $outflowReversal->fresh()
                    : $movement->fresh()?->reversals()->latest('id')->first();

                if ($targetMovement) {
                    $audit->recordModelEvent(
                        $targetMovement,
                        'cash_movement.transfer_reversed',
                        'Transferência entre contas estornada',
                        $before,
                        $audit->snapshot($targetMovement),
                        $userId,
                        null,
                        [
                            'transfer_group_id' => $movement->transfer_group_id,
                        ],
                    );
                }

                return $targetMovement;
            });
        } catch (ValidationException $e) {
            $this->setError('Falha de validação do estorno da transferência.', $e->errors(), 422);

            return null;
        } catch (\Exception $e) {
            $this->setError('Erro ao estornar transferência entre contas.');

            Log::error($this->getMessage(), [
                'metodo' => __METHOD__.'@'.__LINE__,
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'movement_id' => $movement->id,
            ]);

            return null;
        }
    }

    private function syncFromPayment(
        AccountPayableInstallmentPayment|AccountReceivableInstallmentPayment $payment,
        CashMovementDirection $direction,
        string $categoryScope,
        string $descriptionPrefix,
        ?int $userId = null,
    ): ?CashMovement {
        $this->resetResponse();

        try {
            return DB::transaction(function () use ($payment, $direction, $categoryScope, $descriptionPrefix, $userId) {
                $audit = app(AuditRecorder::class);
                $account = $this->resolveFinancialAccount((int) $payment->financial_account_id, (int) $payment->company_id);
                $counterpartyPartner = $this->resolvePaymentCounterpartyPartner($payment);
                $manualCounterpartyName = $this->resolvePaymentManualCounterpartyName($payment);

                $installment = $payment->installment;
                $categoryId = $installment->financial_category_id
                    ? $this->classificationService->assertCategoryIsUsable(
                        (int) $installment->financial_category_id,
                        (int) $payment->company_id,
                        $categoryScope
                    )->id
                    : null;

                $movement = CashMovement::query()->lockForUpdate()->firstOrNew([
                    'origin_type' => $payment::class,
                    'origin_id' => $payment->id,
                ]);
                $before = $movement->exists ? $audit->snapshot($movement) : null;
                $isNewMovement = ! $movement->exists;

                if ($movement->exists && ($movement->reversed_at !== null || $movement->reversal_of_id !== null || $movement->hasStatementLinks())) {
                    throw ValidationException::withMessages([
                        'movement' => ['Desfaça a conciliação ou trate o estorno antes de alterar a baixa.'],
                    ]);
                }

                $movement->fill([
                    'company_id' => $payment->company_id,
                    'financial_account_id' => $account->id,
                    'financial_category_id' => $categoryId,
                    'chart_account_id' => $installment->chart_account_id,
                    'cost_center_id' => $installment->cost_center_id,
                    'result_center_id' => $installment->result_center_id,
                    'direction' => $direction->value,
                    'transaction_date' => $payment->payment_date?->toDateString(),
                    'competence_date' => $installment->competence_date?->toDateString() ?? $payment->payment_date?->toDateString(),
                    'amount' => Money::decimal(Money::stored($payment)),
                    'description' => $this->buildPaymentDescription($payment, $descriptionPrefix),
                    'notes' => $payment->notes,
                    'counterparty_partner_id' => $counterpartyPartner?->id,
                    'manual_counterparty_name' => $manualCounterpartyName,
                    'counterparty_financial_account_id' => null,
                    'participants_snapshot' => $this->buildParticipantsSnapshot(
                        companyId: (int) $payment->company_id,
                        financialAccount: $account,
                        counterpartyPartner: $counterpartyPartner,
                        manualCounterpartyName: $manualCounterpartyName,
                        counterpartyFinancialAccount: null,
                    ),
                    'reversed_at' => null,
                    'reversal_of_id' => null,
                    'updated_by' => $userId,
                ]);

                if (! $movement->exists) {
                    $movement->created_by = $userId;
                }

                $movement->save();
                $movement = $movement->fresh();

                $audit->recordModelEvent(
                    $movement,
                    $isNewMovement ? 'cash_movement.created' : 'cash_movement.updated',
                    $isNewMovement ? 'Movimento financeiro criado a partir de baixa' : 'Movimento financeiro atualizado a partir de baixa',
                    $before,
                    $audit->snapshot($movement),
                    $userId,
                    null,
                    [
                        'origin_type' => $payment::class,
                        'origin_id' => $payment->id,
                    ],
                );

                $this->setSuccess('Movimento financeiro sincronizado com sucesso.');

                return $movement;
            });
        } catch (ValidationException $e) {
            $this->setError('Falha de validação do movimento financeiro.', $e->errors(), 422);

            return null;
        } catch (\Exception $e) {
            $this->setError('Erro ao sincronizar movimento financeiro.');

            Log::error($this->getMessage(), [
                'metodo' => __METHOD__.'@'.__LINE__,
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'payment_id' => $payment->id,
                'origin_type' => $payment::class,
            ]);

            return null;
        }
    }

    private function reverseForOrigin(string $originType, int $originId, ?int $userId = null, ?string $date = null): ?CashMovement
    {
        $this->resetResponse();

        try {
            return DB::transaction(function () use ($originType, $originId, $userId, $date) {
                $movement = CashMovement::query()
                    ->where('origin_type', $originType)
                    ->where('origin_id', $originId)
                    ->lockForUpdate()
                    ->first();

                if (! $movement) {
                    $this->setSuccess('Nenhum movimento financeiro precisava ser revertido.');

                    return null;
                }

                if ($movement->reversed_at !== null) {
                    $this->setSuccess('Movimento financeiro já revertido anteriormente.');

                    return $movement->reversals()->latest('id')->first();
                }

                $reversal = CashMovement::create([
                    'company_id' => $movement->company_id,
                    'financial_account_id' => $movement->financial_account_id,
                    'financial_category_id' => $movement->financial_category_id,
                    'chart_account_id' => $movement->chart_account_id,
                    'cost_center_id' => $movement->cost_center_id,
                    'result_center_id' => $movement->result_center_id,
                    'direction' => $movement->direction === CashMovementDirection::INFLOW
                        ? CashMovementDirection::OUTFLOW->value
                        : CashMovementDirection::INFLOW->value,
                    'transaction_date' => $date ?? now()->toDateString(),
                    'competence_date' => $date ?? now()->toDateString(),
                    'amount' => Money::decimal(Money::stored($movement)),
                    'description' => 'Estorno: '.$movement->description,
                    'counterparty_partner_id' => $movement->counterparty_partner_id,
                    'counterparty_financial_account_id' => $movement->counterparty_financial_account_id,
                    'notes' => $movement->notes,
                    'participants_snapshot' => $movement->participants_snapshot,
                    'transfer_group_id' => $movement->transfer_group_id ?? (string) Str::uuid(),
                    'reversal_of_id' => $movement->id,
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ]);

                $movement->update([
                    'reversed_at' => now(),
                    'updated_by' => $userId,
                ]);

                $this->setSuccess('Movimento financeiro revertido com sucesso.');

                return $reversal;
            });
        } catch (\Exception $e) {
            $this->setError('Erro ao reverter movimento financeiro.');

            Log::error($this->getMessage(), [
                'metodo' => __METHOD__.'@'.__LINE__,
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'origin_type' => $originType,
                'origin_id' => $originId,
            ]);

            return null;
        }
    }

    private function deleteOrReverseForOrigin(string $originType, int $originId, ?int $userId = null): ?CashMovement
    {
        $this->resetResponse();

        try {
            return DB::transaction(function () use ($originType, $originId, $userId) {
                $movement = CashMovement::query()
                    ->where('origin_type', $originType)
                    ->where('origin_id', $originId)
                    ->first();

                if (! $movement) {
                    $this->setSuccess('Nenhum movimento financeiro precisava ser removido.');

                    return null;
                }

                if ($movement->hasStatementLinks()) {
                    return $this->reverseForOrigin($originType, $originId, $userId);
                }

                $movement->delete();

                $this->setSuccess('Movimento financeiro removido com sucesso.');

                return $movement;
            });
        } catch (\Exception $e) {
            $this->setError('Erro ao remover ou reverter movimento financeiro.');

            Log::error($this->getMessage(), [
                'metodo' => __METHOD__.'@'.__LINE__,
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'origin_type' => $originType,
                'origin_id' => $originId,
            ]);

            return null;
        }
    }

    private function deleteStandaloneMovement(CashMovement $movement, ?int $userId = null): bool
    {
        if ($movement->hasStatementLinks()) {
            throw ValidationException::withMessages([
                'movement' => ['Movimento conciliado nao pode ser excluido diretamente. Desfaca a conciliacao ou use estorno quando aplicavel.'],
            ]);
        }

        $audit = app(AuditRecorder::class);
        $before = $audit->snapshot($movement);
        $movementId = $movement->id;

        $movement->delete();

        $audit->recordModelEvent(
            $movement,
            'cash_movement.deleted',
            'Movimento financeiro excluido',
            $before,
            null,
            $userId,
            null,
            [
                'cash_movement_id' => $movementId,
            ],
        );

        $this->setSuccess('Movimento financeiro excluído com sucesso.');

        return true;
    }

    private function resolveFinancialAccount(int $financialAccountId, int $companyId): FinancialAccount
    {
        $account = FinancialAccount::query()
            ->where('company_id', $companyId)
            ->find($financialAccountId);

        if (! $account) {
            throw ValidationException::withMessages([
                'financial_account_id' => ['Conta financeira nao encontrada para a empresa informada.'],
            ]);
        }

        if (! $account->is_active) {
            throw ValidationException::withMessages([
                'financial_account_id' => ['A conta financeira selecionada esta inativa.'],
            ]);
        }

        return $account;
    }

    private function assertAmountIsPositive(float $amount): void
    {
        if ($amount <= 0) {
            throw ValidationException::withMessages([
                'amount' => ['O valor deve ser maior que zero.'],
            ]);
        }
    }

    private function resolveCounterpartyPartner(int|string|null $counterpartyPartnerId): ?Partner
    {
        if ($counterpartyPartnerId === null || $counterpartyPartnerId === '') {
            return null;
        }

        $partner = Partner::query()->find((int) $counterpartyPartnerId);

        if (! $partner) {
            throw ValidationException::withMessages([
                'counterparty_partner_id' => ['Parceiro contraparte nao encontrado.'],
            ]);
        }

        return $partner;
    }

    private function resolveCounterpartyFinancialAccount(
        int $companyId,
        int $financialAccountId,
        int|string|null $counterpartyFinancialAccountId,
    ): ?FinancialAccount {
        if ($counterpartyFinancialAccountId === null || $counterpartyFinancialAccountId === '') {
            return null;
        }

        $counterpartyFinancialAccountId = (int) $counterpartyFinancialAccountId;

        if ($counterpartyFinancialAccountId === $financialAccountId) {
            throw ValidationException::withMessages([
                'counterparty_financial_account_id' => ['A conta contraparte deve ser diferente da conta principal.'],
            ]);
        }

        return $this->resolveFinancialAccount($counterpartyFinancialAccountId, $companyId);
    }

    /**
     * @return array{0: CashMovement, 1: CashMovement}
     */
    private function resolveTransferPair(CashMovement $movement): array
    {
        if ($movement->reversal_of_id !== null) {
            throw ValidationException::withMessages([
                'transfer_group_id' => ['Lancamentos de estorno nao podem ser editados como transferencia.'],
            ]);
        }

        if (! $this->isTransferMovement($movement)) {
            throw ValidationException::withMessages([
                'transfer_group_id' => ['O movimento informado nao pertence a uma transferencia valida.'],
            ]);
        }

        /** @var Collection<int, CashMovement> $group */
        $group = CashMovement::query()
            ->where('company_id', $movement->company_id)
            ->where('transfer_group_id', $movement->transfer_group_id)
            ->where('origin_type', 'manual')
            ->whereNull('reversal_of_id')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $outflow = $group->first(fn (CashMovement $item) => $item->direction === CashMovementDirection::OUTFLOW);
        $inflow = $group->first(fn (CashMovement $item) => $item->direction === CashMovementDirection::INFLOW);

        if (! $outflow || ! $inflow) {
            throw ValidationException::withMessages([
                'transfer_group_id' => ['Nao foi possivel localizar os dois lados da transferencia.'],
            ]);
        }

        return [$outflow, $inflow];
    }

    private function isTransferMovement(CashMovement $movement): bool
    {
        return $movement->isTransfer();
    }

    private function createTransferMovement(
        int $companyId,
        FinancialAccount $account,
        FinancialAccount $counterpartyAccount,
        FinancialCategory $category,
        CashMovementDirection $direction,
        string $transactionDate,
        float $amount,
        string $description,
        ?string $notes,
        string $transferGroupId,
        ?int $userId,
    ): CashMovement {
        return CashMovement::create([
            'company_id' => $companyId,
            'financial_account_id' => $account->id,
            'financial_category_id' => $category->id,
            'chart_account_id' => $category->chart_account_id,
            'cost_center_id' => null,
            'result_center_id' => null,
            'direction' => $direction->value,
            'transaction_date' => $transactionDate,
            'competence_date' => $transactionDate,
            'amount' => $amount,
            'description' => $description,
            'origin_type' => 'manual',
            'origin_id' => null,
            'counterparty_partner_id' => null,
            'counterparty_financial_account_id' => $counterpartyAccount->id,
            'transfer_group_id' => $transferGroupId,
            'notes' => $notes,
            'participants_snapshot' => $this->buildParticipantsSnapshot(
                companyId: $companyId,
                financialAccount: $account,
                counterpartyPartner: null,
                manualCounterpartyName: null,
                counterpartyFinancialAccount: $counterpartyAccount,
            ),
            'created_by' => $userId,
            'updated_by' => $userId,
        ]);
    }

    private function buildParticipantsSnapshot(
        int $companyId,
        FinancialAccount $financialAccount,
        ?Partner $counterpartyPartner,
        ?string $manualCounterpartyName,
        ?FinancialAccount $counterpartyFinancialAccount,
    ): array {
        $company = Company::query()->find($companyId);

        return array_filter([
            'company_name' => $company?->name,
            'financial_account_name' => $financialAccount->display_name,
            'counterparty_partner_name' => $counterpartyPartner?->name ?? $manualCounterpartyName,
            'counterparty_financial_account_name' => $counterpartyFinancialAccount?->display_name,
        ], static fn ($value) => $value !== null && $value !== '');
    }

    private function normalizeCounterpartyName(?string $counterpartyName): ?string
    {
        $counterpartyName = trim((string) $counterpartyName);

        return $counterpartyName === '' ? null : $counterpartyName;
    }

    private function resolvePaymentCounterpartyPartner(
        AccountPayableInstallmentPayment|AccountReceivableInstallmentPayment $payment,
    ): ?Partner {
        $installment = $payment->installment;

        return $payment instanceof AccountPayableInstallmentPayment
            ? $installment->accountPayable?->supplier
            : $installment->accountReceivable?->customer;
    }

    private function resolvePaymentManualCounterpartyName(
        AccountPayableInstallmentPayment|AccountReceivableInstallmentPayment $payment,
    ): ?string {
        $installment = $payment->installment;

        if ($payment instanceof AccountPayableInstallmentPayment) {
            return $installment->accountPayable?->supplier_id === null
                ? $this->normalizeCounterpartyName($installment->accountPayable?->manual_counterparty_name)
                : null;
        }

        return $installment->accountReceivable?->customer_id === null
            ? $this->normalizeCounterpartyName($installment->accountReceivable?->manual_counterparty_name)
            : null;
    }

    private function buildPaymentDescription(
        AccountPayableInstallmentPayment|AccountReceivableInstallmentPayment $payment,
        string $prefix,
    ): string {
        $description = $payment instanceof AccountPayableInstallmentPayment
            ? InstallmentDescription::forPayablePayment($payment)
            : InstallmentDescription::forReceivablePayment($payment);
        $sequence = $payment->installment?->sequence_number ? "parcela {$payment->installment->sequence_number}" : 'parcela';

        return trim("{$prefix} {$sequence} - {$description}", ' -');
    }
}
