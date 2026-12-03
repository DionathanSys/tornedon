<?php

namespace App\Filament\Clusters\Financial\Resources\SefazDistributionDocuments\Actions;

use App\Models\SefazDistributionDocument;
use App\Services\Access\CompanyAuthorization;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;

/** One table/action instance only; permissions are re-evaluated on the next Livewire request. */
final class SefazListingAccess
{
    private ?bool $canEdit = null;

    private ?bool $canQuery = null;

    private ?bool $canView = null;

    private ?bool $usesRoles = null;

    private ?array $permissions = null;

    public function canViewDocument(SefazDistributionDocument $document): bool
    {
        $tenant = Filament::getTenant();
        $user = Filament::auth()->user();
        if (! $tenant || ! $user || (int) $document->company_id !== (int) $tenant->id) {
            return false;
        }
        if (! ($this->canView ??= Gate::allows('viewAny', SefazDistributionDocument::class) && $user->belongsToCompany((int) $tenant->id))) {
            return false;
        }
        $access = app(CompanyAuthorization::class);
        $this->usesRoles ??= $access->requiresRoleAuthorization($user, $tenant, Filament::getCurrentPanel()?->getId());
        if (! $this->usesRoles) {
            return true;
        }
        $this->permissions ??= $access->effectivePermissions($user, $tenant);

        return $access->recordMatchesScopes($document, $user, $this->permissions['sefaz_documents.view'] ?? []);
    }

    public function canEdit(SefazDistributionDocument $document): bool
    {
        $tenant = Filament::getTenant();
        $user = Filament::auth()->user();
        if (! $tenant || ! $user || (int) $document->company_id !== (int) $tenant->id) {
            return false;
        }

        return $this->canEdit ??= $user->isActive() && $user->isSuperAdmin() && $user->canAccessTenant($tenant);
    }

    public function canQueryNsu(int $companyId): bool
    {
        $tenant = Filament::getTenant();
        if (! $tenant || $companyId !== (int) $tenant->id) {
            return false;
        }

        return $this->canQuery ??= Gate::allows('update', new SefazDistributionDocument(['company_id' => $companyId]));
    }
}
