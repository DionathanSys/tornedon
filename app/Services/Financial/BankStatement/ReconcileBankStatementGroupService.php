<?php

namespace App\Services\Financial\BankStatement;

use App\Enum\Financial\BankStatementLineStatus;
use App\Models\AccountPayableInstallment;
use App\Models\AccountPayableInstallmentPayment;
use App\Models\AccountReceivableInstallment;
use App\Models\AccountReceivableInstallmentPayment;
use App\Models\BankStatementLine;
use App\Models\CashMovement;
use App\Services\AccountPayable\AccountPayableService;
use App\Services\AccountReceivable\AccountReceivableService;
use App\Services\Audit\AuditRecorder;
use App\Services\Financial\CashMovementService;
use App\Services\Financial\FinancialClassificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ReconcileBankStatementGroupService
{
    /** Each item has an id and an amount in reais. Existing movements are linked in full. */
    public function reconcile(int $companyId, array $lineIds, string $type, array $items, ?int $userId, ?string $exceptionReason = null, ?string $evaluationToken = null): void
    {
        DB::transaction(function () use ($companyId, $lineIds, $type, $items, $userId, $exceptionReason, $evaluationToken) {
            $lineIds = array_unique($lineIds);
            $lines = BankStatementLine::query()->where('company_id', $companyId)
                ->whereIn('id', $lineIds)->orderBy('id')->lockForUpdate()->get();
            $this->ensure($lines->isNotEmpty() && $lines->count() === count($lineIds), 'Selecione linhas válidas da empresa atual.');
            $first = $lines->first();
            foreach ($lines as $line) {
                $this->ensure($line->reconciliation_status?->canResolve() === true && ! $line->hasFinancialEffect(), 'Todas as linhas devem estar pendentes e sem vínculo financeiro.');
                $this->ensure($line->financial_account_id === $first->financial_account_id && $line->direction() === $first->direction() && $line->direction() !== null, 'Selecione linhas da mesma conta bancária e da mesma direção.');
            }
            $this->ensure(in_array($type, ['cash_movement', 'receivable', 'payable'], true), 'Tipo de conciliação inválido.');
            $this->ensure($type === 'cash_movement' || ($type === 'receivable' ? $first->isInflow() : $first->isOutflow()), 'O tipo de conta não corresponde à direção do extrato.');
            $this->ensure($items !== [] && count(array_unique(array_column($items, 'id'))) === count($items), 'Selecione itens distintos para conciliar.');
            $total = $lines->sum(fn ($line) => $this->cents($line->amount));
            $prepared = [];
            // Lock targets in a deterministic order before registering any financial effects.
            usort($items, fn ($a, $b) => (int) $a['id'] <=> (int) $b['id']);
            foreach ($items as $item) {
                $model = match ($type) {
                    'receivable' => AccountReceivableInstallment::class,
                    'payable' => AccountPayableInstallment::class,
                    default => CashMovement::class,
                };
                $query = $type === 'cash_movement'
                    ? $model::query()->effective()->where('company_id', $companyId)
                    : app(BankStatementCandidateEligibilityService::class)->installmentsForLine($first);
                $target = $query->lockForUpdate()->find($item['id']);
                $this->ensure($target !== null, 'Item não encontrado na empresa atual.');
                $amount = $type === 'cash_movement' ? $this->cents($target->amount) : $this->cents($item['amount'] ?? 0);
                $this->ensure($amount > 0, 'Informe um valor positivo para cada parcela.');
                $charges = [];
                foreach (['interest_amount', 'fine_amount', 'discount_amount'] as $field) {
                    $value = array_key_exists($field, $item) ? $item[$field] : 0;
                    $this->ensure(is_numeric($value) && is_finite((float) $value) && (float) $value >= 0, 'Juros, multa e desconto devem ser valores válidos e não negativos.');
                    $charges[$field] = $this->cents($value);
                }
                if ($type === 'cash_movement') {
                    $this->ensure(array_sum($charges) === 0, 'Movimentos já registrados não podem receber juros, multa ou desconto pela conciliação.');
                    $this->ensure($target->financial_account_id === $first->financial_account_id && $target->direction === $first->direction(), 'Movimento de outra conta bancária ou direção.');
                    $this->ensure($target->isReconcilable() && ! $target->hasStatementLinks(), 'Movimento estornado ou já conciliado.');
                    $days = max(0, (int) ($first->financialAccount?->reconciliation_date_tolerance_days ?? 3));
                    foreach ($lines as $line) {
                        $this->ensure(abs($line->transaction_date->diffInDays($target->transaction_date)) <= $days || filled($exceptionReason), 'Informe justificativa para conciliar movimentos fora da margem de data.');
                    }
                } else {
                    $adjustedBalance = $this->cents($target->balance_amount) + $charges['interest_amount'] + $charges['fine_amount'] - $charges['discount_amount'];
                    $this->ensure($amount <= $adjustedBalance, 'O valor distribuído excede o saldo da parcela ajustado por juros, multa e desconto.');
                    if (! $target->financial_category_id) {
                        $classification = Validator::make($item, [
                            'financial_category_id' => ['required', 'integer'],
                        ], [
                            'financial_category_id.required' => 'Informe a categoria financeira para cada parcela sem classificação.',
                        ])->validate();
                        $categoryId = (int) $classification['financial_category_id'];
                        $chartAccountId = app(FinancialClassificationService::class)
                            ->resolveChartAccountIdFromCategoryId($categoryId, $companyId, $type);
                        $target->update([
                            'financial_category_id' => $categoryId,
                            'chart_account_id' => $chartAccountId,
                        ]);
                    }
                }
                $prepared[] = ['target' => $target, 'remaining' => $amount, 'charges' => $charges, 'adjustments_applied' => false, 'notes' => $item['notes'] ?? null];
            }
            $this->ensure(array_sum(array_column($prepared, 'remaining')) === $total, 'A soma dos valores distribuídos deve ser igual ao total do extrato.');
            $quality = app(BankReconciliationQualityService::class);
            $selectedTargets = array_map(fn ($item) => $quality->target($type, $item['target'], $item['remaining']), $prepared);
            $groupId = DB::table('bank_reconciliation_groups')->insertGetId([
                'company_id' => $companyId, 'metadata' => json_encode([]), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $payments = [];
            foreach ($lines as $line) {
                $remaining = $this->cents($line->amount);
                foreach ($prepared as &$item) {
                    $allocated = min($remaining, $item['remaining']);
                    if ($allocated <= 0) {
                        continue;
                    }
                    $movement = $item['target'];
                    if ($type !== 'cash_movement') {
                        $service = app($type === 'receivable' ? AccountReceivableService::class : AccountPayableService::class);
                        // Apply the installment's adjustments once, on its first bank payment.
                        // Later payments consume the adjusted balance without repeating the charges.
                        $charges = array_map(fn (int $value) => $item['adjustments_applied'] ? 0 : $value / 100, $item['charges']);
                        $payment = $service->registerInstallmentPayment($item['target'], $allocated / 100, $line->transaction_date->toDateString(), [
                            ...$charges,
                            'financial_account_id' => $line->financial_account_id, 'origin' => 'bank_statement',
                            'notes' => filled($item['notes']) ? $item['notes'] : $line->description, 'user_id' => $userId,
                        ]);
                        $this->ensure($payment !== null && ! $service->hasError(), $service->getMessageUser() ?: 'Não foi possível registrar a baixa.');
                        $movement = CashMovement::query()->where('origin_type', $payment::class)->where('origin_id', $payment->id)->lockForUpdate()->first();
                        $this->ensure($movement !== null, 'Movimento da baixa não encontrado.');
                        $payments[] = ['type' => $type, 'id' => $payment->id];
                        $item['adjustments_applied'] = true;
                    }
                    $line->cashMovements()->attach($movement->id, ['amount' => $allocated]);
                    $remaining -= $allocated;
                    $item['remaining'] -= $allocated;
                }
                unset($item);
                $metadata = $line->metadata ?? [];
                if (isset($metadata['decision'])) {
                    $metadata['decision_history'][] = $metadata['decision'];
                }
                $metadata['decision'] = ['type' => 'group', 'group_id' => $groupId, 'resolved_by' => $userId, 'resolved_at' => now()->toDateTimeString()];
                $line->update(['bank_reconciliation_group_id' => $groupId, 'reconciliation_status' => 'reconciled', 'reconciled_at' => now(), 'metadata' => $metadata]);
                $this->audit($line, 'group_reconciled', $userId, ['group_id' => $groupId, 'type' => $type, 'exception_reason' => $exceptionReason]);
            }
            DB::table('bank_reconciliation_groups')->where('id', $groupId)->update(['metadata' => json_encode(['payments' => $payments, 'type' => $type, 'items' => $items, 'exception_reason' => $exceptionReason, 'resolved_by' => $userId])]);
            $quality->confirm($lines, $selectedTargets, $userId, $groupId, $evaluationToken);
        });
    }

    public function reverse(BankStatementLine $line, ?int $userId, string $reason, bool $deleteCreated = true): void
    {
        if (DB::table('bank_reconciliation_groups')->where('id', $line->bank_reconciliation_group_id)->where('company_id', $line->company_id)->where('operation_type', 'retained_receipt_return')->exists()) {
            app(ReconcileRetainedReceiptReturnService::class)->unlink($line, (int) $userId, $reason);

            return;
        }
        if ($deleteCreated && DB::table('bank_reconciliation_groups')->where('id', $line->bank_reconciliation_group_id)->where('company_id', $line->company_id)->where('operation_type', 'retained_receipt')->exists()) {
            app(ReceiptWithRetainedExpensesReversalService::class)->correct($line->company_id, $line->bank_reconciliation_group_id, (int) $userId, $reason);

            return;
        }
        DB::transaction(function () use ($line, $userId, $reason, $deleteCreated) {
            $this->ensure(filled($reason), 'Informe o motivo do desfazimento.');
            $group = DB::table('bank_reconciliation_groups')->where('id', $line->bank_reconciliation_group_id)->where('company_id', $line->company_id)->lockForUpdate()->first();
            $this->ensure($group !== null, 'Grupo de conciliação não encontrado.');
            $lines = BankStatementLine::query()->where('company_id', $line->company_id)->where('bank_reconciliation_group_id', $group->id)->orderBy('id')->lockForUpdate()->get();
            $this->ensure($lines->count() === DB::table('bank_statement_lines')->where('company_id', $line->company_id)->where('bank_reconciliation_group_id', $group->id)->count(), 'Não é possível desfazer parcialmente um grupo com linhas fora de suas permissões.');
            foreach ($lines as $member) {
                $this->ensure(in_array($member->reconciliation_status, [BankStatementLineStatus::RECONCILED, BankStatementLineStatus::NEEDS_REVIEW], true), 'O grupo contém linhas em situação incompatível.');
                $member->cashMovements()->detach();
            }
            $metadata = json_decode($group->metadata, true, flags: JSON_THROW_ON_ERROR);
            // Undo the latest payments first so their remaining balance is restored before
            // removing the earlier payment that introduced the installment's adjustments.
            foreach ($deleteCreated ? array_reverse($metadata['payments'] ?? []) : [] as $item) {
                $receivable = $item['type'] === 'receivable';
                $model = $receivable ? AccountReceivableInstallmentPayment::class : AccountPayableInstallmentPayment::class;
                $payment = $model::query()->where('company_id', $line->company_id)->lockForUpdate()->find($item['id']);
                $this->ensure($payment !== null, 'Baixa do grupo não encontrada. O desfazimento foi cancelado.');
                $movement = CashMovement::query()->where('company_id', $line->company_id)->where('origin_type', $payment::class)->where('origin_id', $payment->id)->lockForUpdate()->first();
                $this->ensure($movement !== null, 'Movimento da baixa não encontrado.');
                $this->ensure(! $movement->reversals()->exists(), 'A baixa possui estornos posteriores. Desfaça somente o vínculo e confira a exclusão do conjunto no Extrato Financeiro.');
                $cash = app(CashMovementService::class);
                $this->ensure($cash->deleteSafely($movement->fresh(), $userId), $cash->getMessageUser() ?: 'Não foi possível desfazer a baixa.');
            }
            foreach ($lines as $member) {
                $history = $member->metadata ?? [];
                $history['decision_history'][] = $history['decision'] ?? [];
                $history['decision'] = ['type' => 'reconciliation_reversed', 'group_id' => $group->id, 'reason' => $reason, 'delete_created' => $deleteCreated, 'resolved_by' => $userId, 'resolved_at' => now()->toDateTimeString()];
                $member->update(['bank_reconciliation_group_id' => null, 'cash_movement_id' => null, 'reconciliation_status' => 'pending', 'reconciled_at' => null, 'needs_review_at' => null, 'review_reason' => null, 'metadata' => $history]);
                $this->audit($member, 'group_reversed', $userId, ['group_id' => $group->id, 'reason' => $reason, 'delete_created' => $deleteCreated]);
            }
            $metadata['unlink'] = ['delete_created' => $deleteCreated, 'reason' => $reason, 'user_id' => $userId, 'at' => now()->toDateTimeString()];
            $changes = ['metadata' => json_encode($metadata), 'updated_at' => now()];
            // A retained receipt is also a financial operation: unlinking must not cancel its effects.
            if ($group->operation_type !== 'retained_receipt') {
                $changes += ['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $userId, 'cancellation_reason' => $reason];
            }
            DB::table('bank_reconciliation_groups')->where('company_id', $line->company_id)->where('id', $group->id)->update($changes);
            app(BankReconciliationQualityService::class)->reverse($line, $reason, $group->id);
        });
    }

    private function audit(BankStatementLine $line, string $event, ?int $userId, array $metadata): void
    {
        $audit = app(AuditRecorder::class);
        $import = $line->import;
        $audit->recordModelEvent($import, 'bank_statement_import.'.$event, "Conciliação composta da linha #{$line->id}", null, $audit->snapshot($import), $userId, null, ['bank_statement_line_id' => $line->id, ...$metadata]);
    }

    private function cents(mixed $amount): int
    {
        $this->ensure(is_numeric($amount) && is_finite((float) $amount), 'Valor monetário inválido.');

        return (int) round((float) $amount * 100);
    }

    private function ensure(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['reconciliation' => [$message]]);
        }
    }
}
