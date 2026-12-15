<?php

namespace App\Services\Financial\Banking;

use App\Models\BankingEvent;
use App\Models\BankSlip;
use App\Models\PixCharge;
use App\Services\AccountReceivable\AccountReceivableService;
use App\Services\Financial\Banking\Providers\IntegraBancosResponse;
use App\Support\Financial\BankReceiptMatcher;
use App\Support\Financial\InstallmentPaymentGuard;
use App\Support\Financial\Money;
use Illuminate\Validation\ValidationException;

final class BankSettlementService
{
    /** Caller locks the observation and charge in the same transaction. */
    public function settle(BankSlip|PixCharge $charge, BankingEvent $event): void
    {
        $events = app(BankingEventService::class);
        if (BankingEvent::query()->where('company_id', $charge->company_id)
            ->where($charge instanceof BankSlip ? 'bank_slip_id' : 'pix_charge_id', $charge->id)
            ->where('operation', 'incorrect_payment_reversal')->exists()) {
            $events->review($event, $charge, 'Cobrança com recebimento indevido estornado. Confira o pagamento e utilize a resolução explícita.');

            return;
        }
        if (! $charge->installment || (int) $charge->company_id !== (int) $charge->installment->company_id
            || (int) $charge->connection?->company_id !== (int) $charge->company_id) {
            $events->review($event, $charge, 'Liquidação sem parcela/conexão válida da mesma empresa.');

            return;
        }
        $installment = InstallmentPaymentGuard::lock($charge->installment);
        $body = (array) data_get($event->payload, 'response', []);
        $field = $charge instanceof BankSlip ? 'bank_slip_id' : 'pix_charge_id';
        $accountId = (int) ($charge->financial_account_id ?? $charge->connection->financial_account_id);
        $isWebhook = $event->source === 'webhook';
        $amount = $isWebhook ? ($body['valor'] ?? null) : (IntegraBancosResponse::paidAmount($body)
            ?? data_get($body, 'dados.valor') ?? data_get($body, 'data.valor') ?? $body['valor'] ?? null);
        $event->update(['payload' => [...$event->payload,
            'amount_semantics' => 'cumulative', 'bank_payment_policy' => 'single_payment_per_charge',
        ]]);
        try {
            $amountCents = is_numeric($amount) ? Money::cents($amount, true) : 0;
        } catch (ValidationException) {
            $amountCents = 0;
        }
        if ($amountCents <= 0) {
            $events->review($event, $charge, 'Pagamento informado sem total bancário positivo e válido.');

            return;
        }
        $amount = $amountCents / 100;
        if ($installment->status->value === 'cancelled' || $installment->accountReceivable->status->value === 'cancelled'
            || in_array($charge->status->value, ['canceled', 'payment_returned'], true)) {
            $events->review($event, $charge, 'Pagamento recebido após cancelamento/devolução; exige tratamento explícito.');

            return;
        }
        $confirmed = $installment->payments()->where('company_id', $charge->company_id)
            ->where($field, $charge->id)->whereNotNull('bank_confirmed_at')->get();
        if ($confirmed->isNotEmpty()) {
            $hasReturn = $confirmed->contains(fn ($payment) => Money::stored($payment, 'returned_amount') > 0);
            if (! $hasReturn && Money::sum($confirmed, 'amount') === $amountCents && $this->fullyCovered($charge)) {
                // Same bank total, even with another event ID/source/time: never create another receipt.
                $charge->update(['status' => 'paid', 'paid_at' => $charge->paid_at ?? $confirmed->sortBy('payment_date')->last()->payment_date,
                    'operation_status' => 'confirmed', 'last_error' => null]);
            } else {
                $events->review($event, $charge, 'A cobrança possui recebimento bancário confirmado. Total diferente, devolução ou composição pendente exige revisão; não foi criada uma baixa incremental.');
            }

            return;
        }
        $dateValue = $isWebhook ? ($body['data_hora'] ?? null) : IntegraBancosResponse::paymentDate($body);
        $date = IntegraBancosResponse::date($dateValue);
        if (! $date) {
            $events->review($event, $charge, 'Pagamento informado sem valor ou data bancária válida; não foi presumida a data de processamento.');

            return;
        }
        $event->update(['payload' => [
            ...$event->payload,
            'financial_date_source' => $isWebhook ? 'provider_event_time' : 'provider_payment_date',
            'financial_date_value' => $date->toIso8601String(),
        ]]);
        $existing = BankReceiptMatcher::dueDatePayment($installment, $field, $charge->id, $amount, $accountId);
        if ($existing) {
            $principal = Money::stored($existing) - Money::stored($existing, 'interest_amount')
                - Money::stored($existing, 'fine_amount') + Money::stored($existing, 'discount_amount');
            if ($principal !== Money::stored($charge)) {
                $events->review($event, $charge, 'A baixa automática corresponde ao valor recebido, mas sua composição diverge da cobrança.');

                return;
            }
            $existing->update(array_filter([
                'bank_confirmed_at' => now(), 'banking_event_id' => $event->id,
                'bank_slip_event_id' => data_get($event->payload, 'legacy_event_id'),
            ], fn ($value) => $value !== null));
            $charge->update(['status' => 'paid', 'paid_at' => $date, 'operation_status' => 'confirmed', 'last_error' => null]);

            return;
        }
        if ($amountCents !== Money::stored($charge)) {
            $events->review($event, $charge, 'O total pago no banco difere do valor da cobrança. Confirme juros, multa, desconto ou outras diferenças; não foi presumido pagamento incremental.');

            return;
        }
        if (! $isWebhook && (filled(data_get($charge->request_snapshot, 'pagamento.mora'))
            || filled(data_get($charge->request_snapshot, 'pagamento.multa')) || filled(data_get($charge->request_snapshot, 'pagamento.desconto')))) {
            $events->review($event, $charge, 'A cobrança possui encargos/desconto sem composição bancária homologada; confirme a composição do total pago.');

            return;
        }
        if ((int) round($amount * 100) > (int) round((float) $installment->balance_amount * 100)
            || ($charge instanceof PixCharge && (int) round($amount * 100) !== (int) round((float) $charge->amount * 100))) {
            $events->review($event, $charge, 'Valor bancário diverge do saldo/cobrança. Verifique encargos, descontos ou baixas anteriores.');

            return;
        }
        $service = app(AccountReceivableService::class);
        $payment = $service->registerInstallmentPayment($installment, $amount, $date->toDateString(), [
            'financial_account_id' => $accountId, $field => $charge->id,
            'banking_event_id' => $event->id,
            'bank_slip_event_id' => data_get($event->payload, 'legacy_event_id'),
            'description' => 'Recebimento bancário '.$charge->provider_identification,
        ]);
        if (! $payment || $service->hasError()) {
            throw new \RuntimeException($service->getMessageUser());
        }
        $payment->update(['bank_confirmed_at' => now()]);
        $fullyCovered = $this->fullyCovered($charge);
        $charge->update([
            'status' => $fullyCovered ? 'paid' : 'partially_paid',
            'paid_at' => $fullyCovered ? $date : null, 'operation_status' => 'confirmed', 'last_error' => null,
        ]);
    }

    public function fullyCovered(BankSlip|PixCharge $charge): bool
    {
        $field = $charge instanceof BankSlip ? 'bank_slip_id' : 'pix_charge_id';
        $principal = $charge->installment->payments()->where('company_id', $charge->company_id)->where($field, $charge->id)->whereNotNull('bank_confirmed_at')->get()
            ->sum(fn ($payment) => (float) $payment->returned_amount > 0 ? 0 : (float) $payment->amount - (float) $payment->interest_amount - (float) $payment->fine_amount + (float) $payment->discount_amount);

        return (int) round($principal * 100) >= (int) round((float) $charge->amount * 100);
    }
}
