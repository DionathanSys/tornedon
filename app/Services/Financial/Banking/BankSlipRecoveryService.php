<?php

namespace App\Services\Financial\Banking;

use App\Jobs\QueryBankSlipJob;
use App\Models\BankSlip;
use App\Models\BankSlipRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Exactly one automatic title query per request, four hours after sending without a conclusion. */
final class BankSlipRecoveryService
{
    public function dispatchDue(int $limit): int
    {
        if (! config('banking.recovery.enabled', true)) {
            return 0;
        }
        $this->finishInterruptedQueries();
        $count = 0;
        $ids = $this->dueQuery()->orderBy('id')->limit(max(1, min($limit, 1000)))->pluck('id');
        foreach ($ids as $id) {
            $claimedAt = now();
            if ($this->dueQuery()->whereKey($id)->update(['query_dispatched_at' => $claimedAt]) !== 1) {
                continue;
            }
            $request = BankSlipRequest::findOrFail($id);
            try {
                QueryBankSlipJob::dispatch($request->bank_slip_id, automatic: true, requestId: $request->id);
                $count++;
            } catch (\Throwable $exception) {
                BankSlipRequest::whereKey($id)->where('query_dispatched_at', $claimedAt)->update(['query_dispatched_at' => null]);
                Log::error('Não foi possível agendar consulta única de boleto.', ['bank_slip_request_id' => $id, 'exception_class' => $exception::class]);
            }
        }

        return $count;
    }

    public function canQuery(BankSlip $charge): bool
    {
        return ! $charge->trashed() && filled($charge->provider_identification)
            && in_array($charge->connection?->status, ['active', 'suspended'], true)
            && (int) $charge->connection->company_id === (int) $charge->company_id;
    }

    public function beginQuery(BankSlip $charge, bool $automatic, ?int $requestId = null): bool
    {
        if ($automatic && ! config('banking.recovery.enabled', true)) {
            return false;
        }

        return DB::transaction(function () use ($charge, $automatic, $requestId): bool {
            $charge = BankSlip::lockForUpdate()->findOrFail($charge->id);
            if (! $this->canQuery($charge)) {
                return false;
            }
            if ($automatic) {
                $request = BankSlipRequest::where('bank_slip_id', $charge->id)->where('company_id', $charge->company_id)
                    ->where('attempt_id', $charge->operation_attempt_id)
                    ->when($requestId, fn (Builder $q) => $q->whereKey($requestId))->lockForUpdate()->first();
                if (! $request || ! $request->sent_at || ! $request->due_at || $request->due_at->isFuture()
                    || $request->completed_at !== null || $request->query_attempted_at !== null) {
                    return false;
                }
                // Claim before I/O. A timeout, crash or re-delivery can never authorize another API call.
                $request->update(['query_attempted_at' => now()]);
                $charge->update(['recovery_attempts' => 1, 'next_query_at' => null]);
            }
            $charge->update(['last_query_attempt_at' => now()]);

            return true;
        });
    }

    public function finishQuery(BankSlip $charge, bool $automatic = false, ?int $requestId = null): void
    {
        if (! $automatic) {
            return;
        }
        $request = $this->request($charge, $requestId);
        if ($request && $request->query_attempted_at !== null) {
            $request->update(['query_finished_at' => now()]);
            $charge->newQuery()->whereKey($charge->id)->where('operation_attempt_id', $request->attempt_id)->update(['next_query_at' => null,
                'recovery_exhausted_at' => $request->completed_at === null ? now() : null]);
        }
    }

    public function queryFailed(BankSlip $charge, ?int $requestId, string $message): void
    {
        if ($request = $this->request($charge, $requestId)) {
            app(BankSlipRequestService::class)->fail($request, $message);
        }
    }

    public function clearWhenResolved(BankSlip $charge): void
    {
        $request = app(BankSlipRequestService::class)->current($charge);
        if ($request?->completed_at !== null) {
            $charge->update(['next_query_at' => null, 'recovery_exhausted_at' => null]);
        }
    }

    private function request(BankSlip $charge, ?int $id): ?BankSlipRequest
    {
        return BankSlipRequest::where('bank_slip_id', $charge->id)->where('company_id', $charge->company_id)
            ->when($id, fn (Builder $q) => $q->whereKey($id), fn (Builder $q) => $q->where('attempt_id', $charge->operation_attempt_id))->first();
    }

    private function finishInterruptedQueries(): void
    {
        BankSlipRequest::whereNotNull('query_attempted_at')->whereNull('query_finished_at')
            ->where('query_attempted_at', '<=', now()->subMinutes(10))->orderBy('id')->limit(100)->get()
            ->each(function (BankSlipRequest $request): void {
                if ($request->completed_at === null) {
                    app(BankSlipRequestService::class)->fail($request, 'A consulta única foi interrompida ou não teve retorno confirmado. O resultado permanece desconhecido; acompanhe o webhook ou consulte manualmente.');
                }
                $request->update(['query_finished_at' => now()]);
            });
    }

    private function dueQuery(): Builder
    {
        return BankSlipRequest::whereNotNull('sent_at')->whereNull('completed_at')->whereNull('query_attempted_at')
            ->where('due_at', '<=', now())
            ->where(fn (Builder $q) => $q->whereNull('query_dispatched_at')
                ->orWhere('query_dispatched_at', '<=', now()->subSeconds(max(900, (int) config('banking.recovery.dispatch_lease_seconds', 900)))))
            ->whereHas('bankSlip', fn (Builder $q) => $q->whereNull('bank_slips.deleted_at')
                ->whereColumn('bank_slips.company_id', 'bank_slip_requests.company_id')
                ->whereColumn('bank_slips.operation_attempt_id', 'bank_slip_requests.attempt_id')
                ->whereNotIn('status', ['paid', 'payment_returned', 'canceled'])
                ->whereHas('connection', fn (Builder $connection) => $connection->whereIn('status', ['active', 'suspended'])
                    ->whereColumn('bank_account_connections.company_id', 'bank_slips.company_id')
                    ->whereHas('billingProvider', fn (Builder $provider) => $provider->where('is_active', true))));
    }
}
