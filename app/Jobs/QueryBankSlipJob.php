<?php

namespace App\Jobs;

use App\Models\BankSlip;
use App\Services\Financial\Banking\BankingEventService;
use App\Services\Financial\Banking\BankSlipProviderRegistry;
use App\Services\Financial\Banking\BankSlipRecoveryService;
use App\Services\Financial\Banking\BankSlipRequestService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

final class QueryBankSlipJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 300;

    public int $uniqueFor = 900;

    // A declared default also initializes jobs serialized before automatic recovery existed.
    private bool $automatic = false;

    private ?int $requestId = null;

    public function __construct(private readonly int $bankSlipId, bool $automatic = false, ?int $requestId = null)
    {
        $this->automatic = $automatic;
        $this->requestId = $requestId;
        $this->queue = 'banking';
    }

    public function uniqueId(): string
    {
        return (string) $this->bankSlipId;
    }

    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function handle(BankSlipProviderRegistry $registry): void
    {
        $lock = Cache::lock('banking-charge:boleto:'.$this->bankSlipId, 330);
        if (! $lock->get()) {
            $this->release(max(1, (int) config('banking.recovery.lock_release_seconds', 60)));

            return;
        }
        try {
            $charge = BankSlip::find($this->bankSlipId);
            $recovery = app(BankSlipRecoveryService::class);
            if (! $charge || ! $recovery->canQuery($charge)) {
                return;
            }
            if (! $this->reserveApiCall($charge)) {
                return;
            }
            if (! $recovery->beginQuery($charge, $this->automatic, $this->requestId)) {
                return;
            }
            $charge = $charge->fresh();
            if ($this->automatic && $this->requestId === null) {
                $this->requestId = app(BankSlipRequestService::class)->current($charge)?->id;
            }
            try {
                $provider = $registry->resolve($charge->connection);
                $service = app(BankingEventService::class);
                if (! $this->automatic && $charge->provider_operation_id && in_array($charge->status->value, ['cancel_pending', 'update_pending'], true)
                    && $charge->operation_status !== 'confirmed') {
                    $operation = $provider->queryEvent($charge, $charge->provider_operation_id);
                    $service->observe($charge, $operation, 'event_query', queryContext: $this->queryContext($charge));
                    if ($operation->retryable) {
                        throw new \RuntimeException($operation->message ?: 'Falha transitória ao consultar evento.');
                    }
                    if (! $this->reserveApiCall($charge)) {
                        return;
                    }
                }
                $queriedCharge = $charge->fresh();
                $result = $this->automatic ? $provider->query($queriedCharge, singleAttempt: true) : $provider->query($queriedCharge);
                $service->observe($queriedCharge, $result, 'query', queryContext: $this->queryContext($queriedCharge));
                if ($result->retryable) {
                    throw new \RuntimeException($result->message ?: 'Falha transitória ao consultar boleto.');
                }
            } catch (\Throwable $exception) {
                if (! $this->automatic) {
                    throw $exception;
                }
                $recovery->queryFailed($charge, $this->requestId, 'Falha na consulta única: '.$exception->getMessage());
            } finally {
                $recovery->finishQuery($charge, $this->automatic, $this->requestId);
            }
        } finally {
            $lock->release();
        }
    }

    public function failed(\Throwable $exception): void
    {
        BankSlip::whereKey($this->bankSlipId)->update(['last_error' => $exception->getMessage()]);
        if ($this->automatic && ($charge = BankSlip::find($this->bankSlipId))) {
            $recovery = app(BankSlipRecoveryService::class);
            $recovery->queryFailed($charge, $this->requestId, 'A consulta única não foi concluída: '.$exception->getMessage());
            $recovery->finishQuery($charge, true, $this->requestId);
        }
    }

    private function reserveApiCall(BankSlip $charge): bool
    {
        if (RateLimiter::attempt('banking-query:connection:'.$charge->bank_account_connection_id,
            max(1, (int) config('banking.recovery.queries_per_connection_per_minute', 10)), fn () => true, 60)) {
            return true;
        }
        $this->release(60);

        return false;
    }

    private function queryContext(BankSlip $charge): array
    {
        return ['operation_attempt_id' => $charge->operation_attempt_id, 'provider_operation_id' => $charge->provider_operation_id];
    }
}
