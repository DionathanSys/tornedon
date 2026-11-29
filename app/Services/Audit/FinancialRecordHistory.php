<?php

namespace App\Services\Audit;

use App\Models\AccountPayable;
use App\Models\AccountPayableInstallment;
use App\Models\AccountPayableInstallmentPayment;
use App\Models\AccountReceivable;
use App\Models\AccountReceivableInstallment;
use App\Models\AccountReceivableInstallmentPayment;
use App\Models\AuditEntry;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class FinancialRecordHistory
{
    public function query(Model $record): Builder
    {
        $tenant = Filament::getTenant();
        abort_unless(Auth::user()?->canViewAuditLogs() && $tenant
            && (int) $tenant->id === (int) $record->company_id
            && Auth::user()->canAccessTenant($tenant), 403);

        return AuditEntry::query()->where('company_id', $tenant->id)
            ->where(function (Builder $query) use ($record): void {
                $this->direct($query, $record);

                if ($record instanceof AccountPayable || $record instanceof AccountReceivable) {
                    $payable = $record instanceof AccountPayable;
                    $query->orWhere('metadata->'.($payable ? 'account_payable_id' : 'account_receivable_id'), $record->id);
                    $installments = $record->installments()->pluck('id');
                    $payments = $record->payments()->pluck($payable
                        ? 'account_payable_installment_payments.id' : 'account_receivable_installment_payments.id');
                    $query->orWhere(fn (Builder $q) => $q
                        ->where('auditable_type', $record->installments()->getRelated()->getMorphClass())
                        ->whereIn('auditable_id', $installments));
                    $query->orWhere(fn (Builder $q) => $q
                        ->where('auditable_type', $record->payments()->getRelated()->getMorphClass())
                        ->whereIn('auditable_id', $payments));
                }

                if ($record instanceof AccountPayableInstallment || $record instanceof AccountReceivableInstallment) {
                    $query->orWhere('metadata->'.($record instanceof AccountPayableInstallment
                        ? 'account_payable_installment_id' : 'account_receivable_installment_id'), $record->id);
                    $parent = $record instanceof AccountPayableInstallment ? $record->accountPayable : $record->accountReceivable;
                    $query->orWhere(function (Builder $q) use ($parent, $record): void {
                        $this->direct($q, $parent);
                        $q->where('metadata->installment_id', $record->id);
                    });
                    $paymentType = $record->payments()->getRelated()->getMorphClass();
                    $query->orWhere(fn (Builder $q) => $q->where('auditable_type', $paymentType)
                        ->whereIn('auditable_id', $record->payments()->select('id')));
                }

                if ($record instanceof AccountPayableInstallmentPayment || $record instanceof AccountReceivableInstallmentPayment) {
                    $parent = $record instanceof AccountPayableInstallmentPayment
                        ? $record->installment->accountPayable : $record->installment->accountReceivable;
                    $query->orWhere(function (Builder $q) use ($parent, $record): void {
                        $this->direct($q, $parent);
                        $q->where('metadata->payment_id', $record->id);
                    });
                }
            });
    }

    private function direct(Builder $query, Model $record): void
    {
        $query->where('auditable_type', $record->getMorphClass())->where('auditable_id', $record->getKey());
    }
}
