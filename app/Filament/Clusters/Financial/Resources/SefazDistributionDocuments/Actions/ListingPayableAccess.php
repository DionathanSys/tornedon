<?php

namespace App\Filament\Clusters\Financial\Resources\SefazDistributionDocuments\Actions;

use App\Models\AccountPayable;
use App\Models\SefazDistributionDocument;
use App\Services\Access\CompanyAuthorization;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;

/** Permission snapshot owned by one table instance, never persisted by Livewire. */
final class ListingPayableAccess
{
    private array $gateDecisions = [];

    private ?bool $usesRoles = null;

    private ?array $permissions = null;

    public function allows(SefazDistributionDocument $document, string $operation = 'create', ?AccountPayable $payable = null): bool
    {
        $user = Filament::auth()->user();
        $tenant = Filament::getTenant();
        if (! $user || ! $tenant || (int) $document->company_id !== (int) $tenant->id
            || ($payable && (int) $payable->company_id !== (int) $tenant->id)) {
            return false;
        }

        // FinancialRecordPolicy::view checks the company and delegates to viewAny.
        $ability = $operation === 'create' ? 'create' : 'viewAny';
        if (! ($this->gateDecisions[$ability] ??= Gate::allows($ability, AccountPayable::class))) {
            return false;
        }

        $access = app(CompanyAuthorization::class);
        $this->usesRoles ??= $access->requiresRoleAuthorization($user, $tenant, Filament::getCurrentPanel()?->getId());
        if (! $this->usesRoles) {
            return true;
        }

        $this->permissions ??= $access->effectivePermissions($user, $tenant);
        // Gate::before applies the view scope to an individual financial record.
        if ($payable && ! $access->recordMatchesScopes($payable, $user, $this->permissions['account_payables.view'] ?? [])) {
            return false;
        }
        $scopes = $this->permissions['account_payables.'.$operation] ?? [];

        return $payable
            ? $access->recordMatchesScopes($payable, $user, $scopes)
            : $scopes !== [] && ($operation !== 'create' || ($this->permissions['account_payables.update'] ?? []) !== []);
    }
}
