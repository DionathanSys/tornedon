<?php

namespace App\Filament\Clusters\Financial\Concerns;

use App\Models\AccountPayable;
use App\Models\AccountPayableInstallment;
use App\Models\AccountReceivable;
use App\Models\AccountReceivableInstallment;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

trait HasFinancialTabs
{
    protected function installmentTabQuery(string $tab, Builder $query): Builder
    {
        return $query->withGlobalScope('financial_tab', fn (Builder $scoped) => $this->applyInstallmentTabQuery($tab, $scoped));
    }

    private function applyInstallmentTabQuery(string $tab, Builder $query): Builder
    {
        if ($query->getModel() instanceof AccountPayable || $query->getModel() instanceof AccountReceivable) {
            return match ($tab) {
                'pending' => $query->whereHas('installments', fn (Builder $q) => $q->open()),
                'overdue' => $query->whereHas('installments', fn (Builder $q) => $q->open()->where('due_date', '<', today()->toDateString())),
                'today' => $query->whereHas('installments', fn (Builder $q) => $q->open()->where('due_date', '>=', today()->toDateString())->where('due_date', '<', today()->addDay()->toDateString())),
                'settled' => $query->whereIn('status', ['paid', 'received']),
                'cancelled' => $query->where('status', 'cancelled'),
                'ignored' => $query->whereHas('installments', fn (Builder $q) => $q->whereNotNull('ignored_at')),
                default => $query,
            };
        }

        return match ($tab) {
            'pending' => $query->open(),
            'overdue' => $query->open()->where('due_date', '<', today()->toDateString()),
            'today' => $query->open()->where('due_date', '>=', today()->toDateString())->where('due_date', '<', today()->addDay()->toDateString()),
            'settled' => $query->considered()->where('balance_amount', '<=', 0)->where('status', '!=', 'cancelled'),
            'cancelled' => $query->where('status', 'cancelled'),
            'ignored' => $query->whereNotNull('ignored_at'),
            default => $query,
        };
    }

    protected function installmentTabCount(string $tab): int
    {
        // Start without the active tab; apply exactly the table's filters and search.
        $query = static::getResource()::getEloquentQuery();
        $this->applyFiltersToTableQuery($query);
        $this->applySearchToTableQuery($query);

        return $this->installmentTabQuery($tab, $query)->count();
    }

    public function getTabs(): array
    {
        $tabs = [];
        $counts = null;
        foreach (['pending' => 'Em aberto', 'overdue' => 'Vencidas', 'today' => 'Vencem hoje', 'settled' => 'Liquidadas', 'cancelled' => 'Canceladas', 'ignored' => 'Ignoradas', 'all' => 'Todas'] as $key => $label) {
            $tabs[$key] = Tab::make($label)
                ->modifyQueryUsing(fn (Builder $query) => $this->installmentTabQuery($key, $query))
                ->badge(function () use ($key, &$counts): int {
                    $model = static::getResource()::getModel();
                    if (! in_array($model, [AccountPayableInstallment::class, AccountReceivableInstallment::class], true)) {
                        return $this->installmentTabCount($key);
                    }

                    $counts ??= $this->installmentTabCounts();

                    return (int) $counts[$key];
                })
                ->badgeColor(match ($key) {
                    'overdue' => 'danger', 'settled' => 'success', default => 'gray'
                });
        }

        return $tabs;
    }

    protected function installmentTabCounts(): array
    {
        $query = static::getResource()::getEloquentQuery();
        $this->applyFiltersToTableQuery($query);
        $this->applySearchToTableQuery($query);
        $aggregate = $query->toBase()->reorder();
        $aggregate->selectRaw('COUNT(*) as all_count');

        foreach (['pending', 'overdue', 'today', 'settled', 'cancelled', 'ignored'] as $tab) {
            // Compile the same predicates used by the table, including parent cancellation.
            $condition = $this->applyInstallmentTabQuery($tab, $query->getModel()->newQueryWithoutScopes())->toBase();
            $where = substr($condition->getGrammar()->compileWheres($condition), 6);
            $aggregate->selectRaw("COALESCE(SUM(CASE WHEN {$where} THEN 1 ELSE 0 END), 0) as {$tab}", $condition->getBindings());
        }

        $counts = (array) $aggregate->first();
        $counts['all'] = $counts['all_count'];

        return $counts;
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return 'pending';
    }
}
