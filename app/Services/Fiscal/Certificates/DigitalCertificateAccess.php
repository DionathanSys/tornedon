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
        $company = Filament::getTenant();
        $user = Filament::auth()->user();
        if (! $company instanceof Company || ! $user instanceof User || ! $user->isActive() || ! $company->is_active || ! $user->canAccessTenant($company)) {
            return false;
        }
        $access = app(CompanyAuthorization::class);
        if ($access->requiresRoleAuthorization($user, $company, Filament::getCurrentPanel()?->getId())) {
            return $access->allows($user, $company, 'digital_certificate.'.$action);
        }

        return $access->membership($user, $company)?->role === 'owner';
    }
}
