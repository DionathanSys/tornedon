<?php

namespace App\Policies;

use App\Models\BankAccountConnection;
use App\Models\User;
use App\Services\Access\UserAccessService;
use Filament\Facades\Filament;

class BankAccountConnectionPolicy
{
    public function viewAny(User $user): bool
    {
        if (Filament::getCurrentPanel()?->getId() === 'management') {
            return $user->canManageProviders();
        }
        $company = Filament::getTenant();

        return $user->isActive() && Filament::getCurrentPanel()?->getId() === 'admin' && $company
            && app(UserAccessService::class)->allows($user, $company, 'settings.manage', 'admin');
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function view(User $user, BankAccountConnection $record): bool
    {
        return $this->viewAny($user) && (Filament::getCurrentPanel()?->getId() === 'management'
            || (int) $record->company_id === (int) Filament::getTenant()?->id);
    }

    public function update(User $user, BankAccountConnection $record): bool
    {
        return $this->view($user, $record);
    }

    public function delete(User $user, BankAccountConnection $record): bool
    {
        return false;
    }
}
