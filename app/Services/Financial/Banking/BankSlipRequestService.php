<?php

namespace App\Services\Financial\Banking;

use App\Filament\Clusters\Financial\Resources\BankSlips\BankSlipResource;
use App\Models\BankingEvent;
use App\Models\BankSlip;
use App\Models\BankSlipRequest;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\DatabaseNotification;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

final class BankSlipRequestService
{
    /** Caller holds the charge lock. The actor is captured at the originating action, never guessed in a worker. */
    public function prepare(BankSlip $charge, string $kind, ?int $requestedBy = null): BankSlipRequest
    {
        if (! $charge->operation_attempt_id || $charge->operation_kind !== $kind) {
            $charge->update(['operation_attempt_id' => (string) Str::uuid(), 'operation_kind' => $kind]);
        }

        return BankSlipRequest::firstOrCreate(['bank_slip_id' => $charge->id, 'attempt_id' => $charge->operation_attempt_id], [
            'company_id' => $charge->company_id, 'kind' => $kind,
            'requested_by' => $requestedBy && User::whereKey($requestedBy)->exists() ? $requestedBy : null,
        ]);
    }

    public function markSent(BankSlip $charge): void
    {
        $request = $this->prepare($charge, $charge->operation_kind);
        if ($request->sent_at === null) {
            $request->update(['sent_at' => now(), 'due_at' => now()->addHours(4)]);
            $charge->update(['next_query_at' => $request->due_at, 'recovery_attempts' => 0, 'recovery_exhausted_at' => null]);
        }
    }

    public function current(BankSlip $charge): ?BankSlipRequest
    {
        return BankSlipRequest::where('bank_slip_id', $charge->id)->where('company_id', $charge->company_id)
            ->where('attempt_id', $charge->operation_attempt_id)->first();
    }

    public function observe(BankSlip $charge, BankingEvent $event): void
    {
        if (data_get($event->payload, 'ignored_reason')) {
            return;
        }
        $kind = match ($event->operation) {
            'GERACAO' => 'register', 'ALTERACAO' => 'update', 'CANCELAMENTO' => 'cancel',
            'register', 'update', 'cancel' => $event->operation,
            default => null,
        };
        if (in_array($event->operation, ['TESTE', 'IMPRESSAO'], true)) {
            return;
        }
        $query = BankSlipRequest::where('bank_slip_id', $charge->id)->where('company_id', $charge->company_id);
        $attempt = data_get($event->payload, 'query_context.operation_attempt_id');
        if ($event->source === 'query' && $attempt !== null) {
            $query->where('attempt_id', $attempt);
        } elseif ($kind !== null) {
            $query->where('kind', $kind);
            if ($remoteId = data_get($event->payload, 'response.evento_id')) {
                $query->where(fn ($q) => $q->where('provider_operation_id', $remoteId)
                    ->orWhere(fn ($pending) => $pending->whereNull('provider_operation_id')->where('attempt_id', $charge->operation_attempt_id)));
            }
        } else {
            $query->where('attempt_id', $charge->operation_attempt_id);
        }
        $request = $query->latest('id')->first();
        if (! $request) {
            return;
        }
        if ($id = data_get($event->payload, 'operation_id')) {
            $request->update(['provider_operation_id' => $id]);
        }
        $state = (string) data_get($event->payload, 'charge_status');
        $code = (string) data_get($event->payload, 'response_code');
        $successful = (bool) data_get($event->payload, 'successful');
        $error = $event->status === 'needs_review' || $state === '9'
            || (! $successful && ! in_array($code, ['3', '4'], true));
        if ($error) {
            $message = $event->error ?: $charge->last_error ?: data_get($event->payload, 'message') ?: 'Não foi possível confirmar a solicitação no banco.';
            $conclusive = ! data_get($event->payload, 'retryable', false)
                && (($event->source === 'request' && in_array($event->operation, ['register', 'update', 'cancel'], true))
                    || $code === '16' || in_array($state, ['2', '3', '4', '7', '9'], true));
            $this->fail($request, $message, complete: $conclusive);

            return;
        }
        $complete = $successful && (
            ($request->kind === 'register' && $state === '2' && $event->operation !== 'event_query')
            || ($request->kind === 'update' && $charge->pending_update === null && $charge->status->value === 'registered')
            || ($request->kind === 'cancel' && $state === '4' && $event->operation !== 'event_query')
            || in_array($charge->status->value, ['paid', 'payment_returned', 'canceled'], true)
        );
        if ($complete) {
            $request->update(['completed_at' => $request->completed_at ?? now()]);
            if ($request->attempt_id === $charge->operation_attempt_id) {
                $charge->update(['next_query_at' => null]);
            }
        }
    }

    public function fail(BankSlipRequest $request, string $message, bool $complete = false): void
    {
        DB::transaction(function () use ($request, $message, $complete): void {
            $request = BankSlipRequest::lockForUpdate()->findOrFail($request->id);
            $request->update(['error_message' => $message,
                'completed_at' => $complete ? ($request->completed_at ?? now()) : $request->completed_at]);
            if ($request->error_notified_at !== null || ! $request->requester || ! $request->bankSlip) {
                return;
            }
            $charge = $request->bankSlip;
            $recipient = $request->requester;
            if (! $recipient->isActive() || (int) $request->company_id !== (int) $charge->company_id
                || ! $recipient->canAccessTenant($charge->company) || ! Gate::forUser($recipient)->allows('view', $charge)) {
                return;
            }
            $operation = match ($request->kind) {
                'register' => 'emissão', 'update' => 'alteração', 'cancel' => 'cancelamento', default => 'operação',
            };
            $notification = Notification::make()->title('Falha '.($request->kind === 'cancel' ? 'no ' : 'na ').$operation.' do boleto')->danger()
                ->body('Boleto '.$charge->provider_identification
                    .' — '.($charge->installment?->accountReceivable?->customer?->name ?? 'Pagador não identificado')
                    .' — Código: '.($charge->provider_response_code ?: $charge->provider_status_code ?: 'não informado')
                    .' — '.Str::limit(strip_tags($message), 1000))
                ->actions([Action::make('view_bank_slip')->label('Ver boleto')
                    ->url(BankSlipResource::getUrl(tenant: $charge->company, panel: 'admin', parameters: ['tableSearch' => $charge->provider_identification]))]);
            // Persist synchronously with the request marker: queue retries and webhooks cannot duplicate this alert.
            $recipient->notifications()->create(['id' => (string) Str::uuid(), 'type' => DatabaseNotification::class,
                'data' => [...$notification->getDatabaseMessage(), 'company_id' => $request->company_id, 'bank_slip_request_id' => $request->id],
                'read_at' => null]);
            $request->update(['error_notified_at' => now()]);
        });
    }
}
