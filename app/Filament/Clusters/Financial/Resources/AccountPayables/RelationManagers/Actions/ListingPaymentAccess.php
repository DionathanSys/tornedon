<?php

namespace App\Filament\Clusters\Financial\Resources\AccountPayables\RelationManagers\Actions;

use App\Models\AccountPayable;
use App\Models\AccountPayableInstallment;
use App\Services\Access\CompanyAuthorization;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;

/** Display-only permission snapshot owned by one action instance/request. */
final class ListingPaymentAccess
{
    private array $contexts = [];

    public function allows(AccountPayable|AccountPayableInstallment $record): bool
    {
        $user = Filament::auth()->user();
        $tenant = Filament::getTenant();
        if (! $user || ! $tenant || (int) $record->company_id !== (int) $tenant->id) {
            return false;
        }

        $parent = $record instanceof AccountPayable ? $record : $record->accountPayable;
        if (! $parent || (int) $parent->company_id !== (int) $tenant->id) {
            return false;
        }

        $key = implode(':', [$user->id, $tenant->id, Filament::getCurrentPanel()?->getId(), $record::class]);
        $access = app(CompanyAuthorization::class);
        if (! array_key_exists($key, $this->contexts)) {
            // FinancialRecordPolicy::update on installments only adds the tenant check
            // to viewAny; the role gate additionally checks update scopes on the parent.
            $usesRoles = $access->requiresRoleAuthorization($user, $tenant, Filament::getCurrentPanel()?->getId());
            $this->contexts[$key] = [
                'allowed' => Gate::allows('viewAny', $record::class),
                'roles' => $usesRoles,
                'permissions' => $usesRoles ? $access->effectivePermissions($user, $tenant) : [],
            ];
        }

        $context = $this->contexts[$key];
        if (! $context['allowed']) {
            return false;
        }
        if (! $context['roles']) {
            return true;
        }

        $ability = $record instanceof AccountPayable ? 'view' : 'update';

        return $access->recordMatchesScopes($parent, $user, $context['permissions']['account_payables.'.$ability] ?? []);
    }
}
