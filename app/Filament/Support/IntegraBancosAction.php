<?php

namespace App\Filament\Support;

use App\Services\Financial\Banking\Providers\IntegraBancosAuthenticationException;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class IntegraBancosAction
{
    public static function run(Action $action, \Closure $callback): void
    {
        try {
            $callback();
        } catch (ValidationException $exception) {
            Notification::make()->title('Não foi possível concluir a operação')->body(implode(' ', Arr::flatten($exception->errors())))->danger()->send();
            $action->halt();
        } catch (IntegraBancosAuthenticationException|LockTimeoutException) {
            Notification::make()->title('Não foi possível autenticar agora')->body('Confira a integração da softhouse ou aguarde a operação em andamento.')->danger()->send();
            $action->halt();
        }
    }
}
