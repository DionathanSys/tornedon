<?php

namespace App\Filament\Bpo\Resources\Pages;

use App\Filament\Bpo\Concerns\HasFinancialTitlePermissions;
use App\Filament\Bpo\Concerns\HasWorkbenchHeader;
use App\Filament\Clusters\Financial\Concerns\HasFinancialTabs;
use App\Models\AccountPayableInstallment;
use App\Models\AccountReceivableInstallment;
use App\Models\FinancialCategory;
use App\Services\Access\CompanyAuthorization;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Gate;

abstract class ListFinancialInstallments extends ListRecords
{
    use HasFinancialTabs;
    use HasFinancialTitlePermissions;
    use HasWorkbenchHeader;

    protected static string $layout = 'components.bpo.layout';

    protected string $view = 'filament.bpo.pages.workbench-list';

    private ?array $categoryLabels = null;

    public function getTitle(): string
    {
        return static::getResource()::$module === 'account_payables' ? 'Contas a Pagar' : 'Contas a Receber';
    }

    public function workbenchEyebrow(): string
    {
        return static::getResource()::$module === 'account_payables' ? 'DESPESAS · CONTAS A PAGAR' : 'RECEITAS · CONTAS A RECEBER';
    }

    public function workbenchDescription(): string
    {
        return 'Acompanhe cada conta, seu vencimento, valor, saldo e baixas.';
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('create_account')->label('Nova conta')
            ->authorize(fn (): bool => $this->canOperateTitle('create'))
            ->url(static::getResource()::accountResource()::getUrl('create'))];
    }

    public function canOperateInstallment(string $ability, AccountPayableInstallment|AccountReceivableInstallment $record): bool
    {
        $parent = $record->{static::getResource()::accountRelationship()};

        return (int) $record->company_id === (int) Filament::getTenant()->id
            && $parent
            && $this->canOperateTitle('view', $parent)
            && $this->canOperateTitle($ability, $parent)
            && ($ability !== 'change_status_without_movement' || $this->canOperateTitle('update', $parent));
    }

    public function categoryLabel(AccountPayableInstallment|AccountReceivableInstallment $record): ?string
    {
        if (! $record->financial_category_id) {
            return null;
        }

        $this->categoryLabels ??= FinancialCategory::hierarchyOptionsForCompany(Filament::getTenant()->id);

        return $this->categoryLabels[$record->financial_category_id] ?? null;
    }

    public function authorizeInstallment(string $ability, AccountPayableInstallment|AccountReceivableInstallment $record): void
    {
        abort_unless((int) $record->company_id === (int) Filament::getTenant()->id, 403);
        Gate::authorize('view', $record);
        $parent = $record->{static::getResource()::accountRelationship()};
        abort_unless($parent && app(CompanyAuthorization::class)->allowsRecord(
            Filament::auth()->user(), Filament::getTenant(), static::getResource()::$module.'.'.$ability, $parent,
        ), 403);

        if ($ability === 'change_status_without_movement') {
            Gate::authorize('update', $record);
        }
    }
}
