<?php

namespace App\Services\Financial\BankStatement;

use App\Models\Partner;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class SearchBankReconciliationCandidates
{
    public function search(int $companyId, Collection $lines, string $type, string $search = '', int $page = 1): array
    {
        $first = $lines->first();
        if (! $first || $lines->contains(fn ($line) => (int) $line->company_id !== $companyId)) {
            throw ValidationException::withMessages(['selection' => 'Selecione lançamentos da empresa atual.']);
        }
        $installmentType = $first->isInflow() ? 'receivable' : 'payable';
        if (! in_array($type, ['cash_movement', $installmentType], true)) {
            throw ValidationException::withMessages(['selection' => 'Tipo de registro incompatível com o extrato.']);
        }

        $movement = $type === 'cash_movement';
        $amountColumn = $movement ? 'amount' : 'balance_amount';
        $dateColumn = $movement ? 'transaction_date' : 'due_date';
        $parent = $type === 'receivable' ? 'accountReceivable' : 'accountPayable';
        $party = $type === 'receivable' ? 'customer' : 'supplier';
        $eligibility = app(BankStatementCandidateEligibilityService::class);
        $query = $movement
            ? $eligibility->movementsForLine($first)->with([
                'counterpartyPartner',
                'payablePayment.installment.accountPayable.supplier',
                'receivablePayment.installment.accountReceivable.customer',
            ])
            : $eligibility->installmentsForLine($first)->with($parent.'.'.$party);

        $search = mb_substr(trim($search), 0, 150);
        if ($search !== '') {
            $query->where(function (Builder $query) use ($search, $movement, $parent, $party, $amountColumn) {
                $query->where('description', 'like', '%'.$search.'%');
                if (ctype_digit(ltrim($search, '#'))) {
                    $query->orWhere('id', (int) ltrim($search, '#'));
                }
                $amount = $this->searchAmount($search);
                if ($amount !== null) {
                    $query->orWhere($amountColumn, $amount);
                }
                if ($movement) {
                    $query->orWhere('manual_counterparty_name', 'like', '%'.$search.'%')
                        ->orWhere('participants_snapshot->counterparty_partner_name', 'like', '%'.$search.'%')
                        ->orWhereIn('counterparty_partner_id', Partner::query()->select('id')->where('name', 'like', '%'.$search.'%'));
                } else {
                    $query->orWhereHas($parent, fn (Builder $query) => $query
                        ->where('manual_counterparty_name', 'like', '%'.$search.'%')
                        ->orWhere('description', 'like', '%'.$search.'%')
                        ->orWhereHas($party, fn (Builder $query) => $query->where('name', 'like', '%'.$search.'%')));
                }
            });
        }

        $total = (int) $lines->sum(fn ($line) => round((float) $line->amount * 100));
        $page = max(1, min($page, 10000));
        $results = $query->orderByRaw('ABS('.$amountColumn.' - ?)', [$total])
            ->orderBy($dateColumn)->orderBy('id')->offset(($page - 1) * 20)->limit(21)->get();
        $presenter = app(BankReconciliationCandidatePresenter::class);

        return [
            'has_more' => $results->count() > 20,
            'records' => $results->take(20)->map(fn ($record) => $presenter->present($record, $lines, $type))->values()->all(),
        ];
    }

    private function searchAmount(string $search): ?int
    {
        $value = trim(str_replace(['R$', ' '], '', $search));
        if (str_contains($value, ',')) {
            $value = str_replace(',', '.', str_replace('.', '', $value));
        }
        if (! preg_match('/^\d+(?:\.\d{1,2})?$/', $value)) {
            return null;
        }

        return (int) round((float) $value * 100);
    }
}
