<div class="space-y-6 text-sm">
    @if ($blocked)
        <x-filament::callout color="warning" icon="heroicon-o-exclamation-triangle" heading="Ação necessária: existem conciliações impedindo a exclusão." role="alert">
            <x-slot name="description">Você não precisa apagar outro registro antes. Primeiro, desfaça os vínculos bancários indicados abaixo. O original e seus estornos serão excluídos juntos na confirmação final.</x-slot>
            @if (! $unlinking)
                <x-slot name="footer">
                    @if ($canUnlink)
                        <p>Use <strong>Desfazer conciliações pendentes</strong> neste modal. Depois, o botão <strong>Excluir os registros listados</strong> será liberado.</p>
                    @else
                        <p class="font-semibold">Seu usuário não tem permissão para desfazer todas as conciliações envolvidas. Solicite a regularização a um responsável com acesso.</p>
                    @endif
                </x-slot>
            @endif
        </x-filament::callout>
    @else
        <x-filament::callout color="success" icon="heroicon-o-check-circle" heading="Sem conciliações pendentes. A exclusão pode ser confirmada." role="status">
            <x-slot name="description">A baixa, quando houver, será desfeita e o saldo da parcela recalculado. Nenhum novo estorno será criado.</x-slot>
        </x-filament::callout>
    @endif

    <x-filament::section heading="Registros que serão excluídos juntos" compact>
        <div class="space-y-4">
            @foreach ($movements as $movement)
                <div class="space-y-3 rounded-lg border border-gray-200 p-4 dark:border-gray-700" wire:key="deletion-movement-{{ $movement->id }}">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex flex-wrap items-center gap-2">
                            <strong>{{ $movement->reversal_of_id ? 'Estorno' : 'Movimento original' }} #{{ $movement->id }}</strong>
                            @if ($movement->id === $selectedId)
                                <x-filament::badge color="info">Registro selecionado</x-filament::badge>
                            @endif
                        </div>
                        <x-filament::badge :color="$linkedIds->contains($movement->id) ? 'warning' : 'success'">
                            {{ $linkedIds->contains($movement->id) ? 'Precisa desfazer conciliação' : 'Sem vínculo bancário' }}
                        </x-filament::badge>
                    </div>
                    <p class="font-medium">{{ $movement->description }}</p>
                    <dl class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div><dt class="text-gray-500">Data e valor</dt><dd>{{ $movement->transaction_date->format('d/m/Y') }} · R$ {{ number_format($movement->amount, 2, ',', '.') }} · {{ $movement->direction?->description() }}</dd></div>
                        <div><dt class="text-gray-500">Conta financeira</dt><dd>{{ $movement->financialAccount?->name ?? 'Não informada' }}</dd></div>
                        <div><dt class="text-gray-500">Parceiro</dt><dd>{{ $movement->counterparty_label }}</dd></div>
                        <div><dt class="text-gray-500">Origem</dt><dd>{{ $movement->origin_label }}</dd></div>
                    </dl>
                </div>
            @endforeach
        </div>
    </x-filament::section>

    @if ($blocked)
        <x-filament::section heading="Conciliações que precisam ser desfeitas" compact>
            <div class="space-y-4">
                @foreach ($links as $line)
                    @php($movementIds = $allocations->where('bank_statement_line_id', $line->id)->pluck('cash_movement_id')->push($line->cash_movement_id)->filter()->unique())
                    <div class="space-y-2 rounded-lg border border-gray-200 p-4 dark:border-gray-700" wire:key="deletion-bank-line-{{ $line->id }}">
                        <strong>Item bancário #{{ $line->id }} · {{ $line->description }}</strong>
                        <p>{{ $line->transaction_date->format('d/m/Y') }} · R$ {{ number_format($line->amount, 2, ',', '.') }} · {{ $line->financialAccount?->name }}</p>
                        <p>Importação #{{ $line->bank_statement_import_id }} · {{ $line->import?->file_name }}</p>
                        <p>Vinculado aos movimentos: {{ $movementIds->map(fn ($id) => '#'.$id)->implode(', ') }}.</p>
                        @if ($line->bank_reconciliation_group_id)
                            <p class="font-semibold">Conciliação composta #{{ $line->bank_reconciliation_group_id }}: todos os vínculos do grupo serão desfeitos, inclusive os demais itens abaixo. As baixas e os movimentos serão preservados nesta etapa.</p>
                            <ul class="list-inside list-disc">
                                @foreach ($groups->get($line->bank_reconciliation_group_id, collect()) as $member)
                                    <li>
                                        Item bancário #{{ $member->id }} · {{ $member->transaction_date->format('d/m/Y') }} · {{ $member->description }} · R$ {{ number_format($member->amount, 2, ',', '.') }}
                                        <ul class="ml-4 list-inside list-disc">
                                            @foreach ($member->cashMovements->merge($member->cashMovement ? [$member->cashMovement] : []) as $affected)
                                                <li>Movimento #{{ $affected->id }} · {{ $affected->description }} · {{ $affected->financialAccount?->name }} · R$ {{ number_format($affected->amount, 2, ',', '.') }} — somente o vínculo será desfeito nesta etapa.</li>
                                            @endforeach
                                        </ul>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                @endforeach
                @if ($hiddenLinkCount > 0)
                    <p class="font-semibold">Existem {{ $hiddenLinkCount }} vínculo(s) fora das suas permissões de consulta. Um responsável com acesso precisa desfazê-los antes da exclusão.</p>
                @endif
            </div>
        </x-filament::section>
    @endif
</div>
