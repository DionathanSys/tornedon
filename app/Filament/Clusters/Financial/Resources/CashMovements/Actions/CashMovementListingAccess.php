<?php

namespace App\Filament\Clusters\Financial\Resources\CashMovements\Actions;

use App\Models\BankStatementImport;
use App\Models\CashMovement;
use App\Services\Access\CompanyAuthorization;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;

final class CashMovementListingAccess
{
    private ?bool $canBank = null;

    private ?bool $canView = null;

    private ?bool $usesRoles = null;

    private ?array $permissions = null;

    public function allowsBank(): bool
    {
        if (! Filament::getTenant() || ! Filament::auth()->user()) {
            return false;
        }

        return $this->canBank ??= Gate::allows('viewAny', BankStatementImport::class);
    }

    public function allows(CashMovement $record, string $ability): bool
    {
        $tenant = Filament::getTenant();
        $user = Filament::auth()->user();
        if (! $tenant || ! $user || (int) $record->company_id !== (int) $tenant->id) {
            return false;
        }
        if (! ($this->canView ??= Gate::allows('viewAny', CashMovement::class))) {
            return false;
        }
        $access = app(CompanyAuthorization::class);
        $this->usesRoles ??= $access->requiresRoleAuthorization($user, $tenant, Filament::getCurrentPanel()?->getId());
        if (! $this->usesRoles) {
            return true;
        }
        $this->permissions ??= $access->effectivePermissions($user, $tenant);
        $ability = $ability === 'reverse' ? 'update' : $ability;

        return $access->recordMatchesScopes($record, $user, $this->permissions['cash_movements.view'] ?? [])
            && $access->recordMatchesScopes($record, $user, $this->permissions['cash_movements.'.$ability] ?? []);
    }
}
