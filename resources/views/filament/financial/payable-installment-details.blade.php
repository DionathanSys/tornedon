<div class="space-y-6">
    <x-filament::section heading="Detalhes da parcela" compact>
        <dl class="space-y-3 text-sm">
            @foreach (['Valor atualizado' => $installment->due_amount, 'Valor liquidado' => $installment->paid_amount, 'Saldo' => $installment->balance_amount] as $label => $amount)
                <div class="flex justify-between gap-4"><dt>{{ $label }}</dt><dd class="font-semibold">R$ {{ number_format($amount, 2, ',', '.') }}</dd></div>
            @endforeach
            <div><dt class="text-gray-500">Forma de pagamento</dt><dd>{{ $installment->payment_method?->description() ?? 'Não informada' }}</dd></div>
            <div><dt class="text-gray-500">Código do boleto</dt><dd class="break-all">{{ $installment->bank_slip_code ?: 'Não informado' }}</dd></div>
            @if ($installment->description && $installment->description !== $installment->accountPayable?->description)
                <div><dt class="text-gray-500">Descrição da parcela</dt><dd>{{ $installment->description }}</dd></div>
            @endif
            @if ($installment->notes)
                <div><dt class="text-gray-500">Observações</dt><dd>{{ $installment->notes }}</dd></div>
            @endif
        </dl>
    </x-filament::section>
    <x-filament::section heading="Pagamentos vinculados" compact>
        <div class="space-y-4">
            @forelse ($payments as $payment)
                <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700 space-y-2 text-sm" wire:key="installment-payment-{{ $payment->id }}">
                    <div class="flex justify-between gap-4">
                        <span>{{ $payment->payment_date?->format('d/m/Y') }} · #{{ $payment->id }}</span>
                        <strong>R$ {{ number_format($payment->amount, 2, ',', '.') }}</strong>
                    </div>
                    <p>{{ $payment->financialAccount?->name ?? 'Conta financeira não informada' }}</p>
                    @if ($payment->reconciliationComponent)
                        <x-filament::badge color="gray">Conciliação #{{ $payment->reconciliationComponent->bank_reconciliation_group_id }} · {{ $payment->reconciliationComponent->group?->status }}</x-filament::badge>
                    @else
                        @php($reconciled = $payment->cashMovements->contains(fn ($movement) => $movement->hasStatementLinks()))
                        <x-filament::badge :color="$reconciled ? 'success' : 'gray'">{{ $reconciled ? 'Com conciliação bancária' : 'Sem conciliação bancária' }}</x-filament::badge>
                    @endif
                    @if ($payment->returned_amount > 0)
                        <p>Valor devolvido/estornado: R$ {{ number_format($payment->returned_amount, 2, ',', '.') }}</p>
                    @endif
                    <p class="text-gray-500">{{ $payment->description }}</p>
                </div>
            @empty
                <p class="text-sm text-gray-500 dark:text-gray-400">Nenhum pagamento vinculado. Utilize “Registrar pagamento” abaixo quando disponível.</p>
            @endforelse
        </div>
    </x-filament::section>
</div>
