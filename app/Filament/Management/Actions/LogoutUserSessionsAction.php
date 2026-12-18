<?php

namespace App\Filament\Management\Actions;

use App\Models\User;
use App\Services\Management\UserAdministrationService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\Gate;

class LogoutUserSessionsAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'logoutSessions';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label('Deslogar de todos os dispositivos')
            ->icon(Heroicon::OutlinedArrowRightOnRectangle)
            ->color('warning')
            ->requiresConfirmation()
            ->modalHeading('Encerrar todas as sessões')
            ->modalDescription(fn (User $record): string => "Todas as sessões de {$record->name} serão encerradas, inclusive neste dispositivo se for o seu usuário. Será necessário entrar novamente.")
            ->modalSubmitActionLabel('Encerrar sessões')
            ->visible(fn (User $record): bool => Gate::allows('logoutSessions', $record))
            ->action(function (User $record) {
                /** @var SessionGuard $guard */
                $guard = Filament::auth();
                /** @var User $actor */
                $actor = $guard->user();

                app(UserAdministrationService::class)->logoutSessions($actor, $record);

                if ($actor->is($record)) {
                    $guard->logoutCurrentDevice();
                    session()->invalidate();
                    session()->regenerateToken();

                    return redirect()->to(Filament::getLoginUrl());
                }

                Notification::make()
                    ->title('Todas as sessões do usuário foram encerradas.')
                    ->success()
                    ->send();
            });
    }
}
