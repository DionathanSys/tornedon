<?php

namespace App\Support\Financial;

use App\Models\AccountPayable;
use App\Models\AccountReceivable;
use Carbon\CarbonImmutable;

/** Read model: amounts use the same integer cents as the financial services. */
final readonly class FinancialAccountSummaryData
{
    public function __construct(
        public int $updatedAmount,
        public int $settledAmount,
        public int $outstandingAmount,
        public int $overdueAmount,
        public int $consideredOutstandingAmount,
        public int $installmentsCount,
        public int $settledInstallmentsCount,
        public int $openInstallmentsCount,
        public int $overdueInstallmentsCount,
        public int $ignoredInstallmentsCount,
        public ?CarbonImmutable $oldestOverdueDate,
        public ?CarbonImmutable $nextDueDate,
        public float $settlementPercentage,
        public bool $cancelled,
    ) {}

    public static function fromAccount(AccountPayable|AccountReceivable $account): self
    {
        // Never derive the real obligation from scopeOpen(): it excludes ignored balances.
        $installments = $account->installments()->where('company_id', $account->company_id)->get();
        $cancelled = $account->status->value === 'cancelled';
        $active = $installments->filter(fn ($item) => ! $cancelled && $item->status->value !== 'cancelled');
        $open = $active->filter(fn ($item) => Money::stored($item, 'balance_amount') > 0);
        $today = CarbonImmutable::today(config('app.timezone'));
        $overdue = $open->filter(fn ($item) => $item->due_date !== null && $item->due_date->toDateString() < $today->toDateString());
        $future = $open->filter(fn ($item) => $item->due_date?->toDateString() >= $today->toDateString());
        // Match the persisted header totals, including adjustments and historical cancellations.
        $updated = Money::sum($installments, 'due_amount');
        $settled = Money::sum($installments, $account instanceof AccountPayable ? 'paid_amount' : 'received_amount');

        return new self(
            updatedAmount: $updated,
            settledAmount: $settled,
            outstandingAmount: Money::sum($open, 'balance_amount'),
            overdueAmount: Money::sum($overdue, 'balance_amount'),
            consideredOutstandingAmount: Money::sum($open->whereNull('ignored_at'), 'balance_amount'),
            installmentsCount: $installments->count(),
            settledInstallmentsCount: $active->filter(fn ($item) => Money::stored($item, 'balance_amount') <= 0)->count(),
            openInstallmentsCount: $open->count(),
            overdueInstallmentsCount: $overdue->count(),
            ignoredInstallmentsCount: $installments->whereNotNull('ignored_at')->count(),
            oldestOverdueDate: ($date = $overdue->min('due_date')) ? CarbonImmutable::instance($date) : null,
            nextDueDate: ($date = $future->min('due_date')) ? CarbonImmutable::instance($date) : null,
            settlementPercentage: $updated > 0 ? round($settled / $updated * 100, 2) : 0,
            cancelled: $cancelled,
        );
    }

    public function visualPercentage(): float
    {
        return $this->cancelled ? 0 : max(0, min(100, $this->settlementPercentage));
    }
}
