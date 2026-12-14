<?php

namespace App\Policies;

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;

class IntegraBancosIntegrationPolicy
{
    public function viewAny(User $user): bool
    {
        return Filament::getCurrentPanel()?->getId() === 'management' && $user->canManageProviders();
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function view(User $user, Model $record): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, Model $record): bool
    {
        return $this->viewAny($user);
    }

    public function delete(User $user, Model $record): bool
    {
        return false;
    }
}
