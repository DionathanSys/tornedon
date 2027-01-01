<?php

namespace App\Services\Fiscal\Certificates;

use App\Models\Company;
use App\Models\User;
use App\Services\Access\CompanyAuthorization;
use Filament\Facades\Filament;

class DigitalCertificateAccess
{
    public function allows(string $action = 'update'): bool
    {
        if (! in_array($action, ['view', 'update'], true)) {
            return false;
        }
        $company = Filament::getTenant();
        $user = Filament::auth()->user();
        if (! $company instanceof Company || ! $user instanceof User || ! $user->isActive() || ! $company->is_active || ! $user->canAccessTenant($company)) {
            return false;
        }
        $access = app(CompanyAuthorization::class);
        // Explicit company grants also apply to existing memberships not yet migrated to roles mode.
        if ($access->allows($user, $company, 'digital_certificate.'.$action)) {
            return true;
        }

        return ! $access->requiresRoleAuthorization($user, $company, Filament::getCurrentPanel()?->getId())
            && $access->membership($user, $company)?->role === 'owner';
    }
}
