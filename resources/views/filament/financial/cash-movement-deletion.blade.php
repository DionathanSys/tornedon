<div class="cash-movement-deletion">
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
        <div class="cash-movement-deletion__list">
            @foreach ($movements as $movement)
                <div class="cash-movement-deletion__card" wire:key="deletion-movement-{{ $movement->id }}">
                    <div class="cash-movement-deletion__header">
                        <div class="cash-movement-deletion__badges">
                            <strong>{{ $movement->reversal_of_id ? 'Estorno' : 'Movimento original' }} #{{ $movement->id }}</strong>
                            @if ($movement->id === $selectedId)
                                <x-filament::badge color="info">Registro selecionado</x-filament::badge>
                            @endif
                        </div>
                        <x-filament::badge :color="$linkedIds->contains($movement->id) ? 'warning' : 'success'">
                            {{ $linkedIds->contains($movement->id) ? 'Precisa desfazer conciliação' : 'Sem vínculo bancário' }}
                        </x-filament::badge>
                    </div>
                    <p class="cash-movement-deletion__description">{{ $movement->description }}</p>
                    <dl class="cash-movement-deletion__details">
                        <div><dt>Data e valor</dt><dd>{{ $movement->transaction_date->format('d/m/Y') }} · R$ {{ number_format($movement->amount, 2, ',', '.') }} · {{ $movement->direction?->description() }}</dd></div>
                        <div><dt>Conta financeira</dt><dd>{{ $movement->financialAccount?->name ?? 'Não informada' }}</dd></div>
                        <div><dt>Parceiro</dt><dd>{{ $movement->counterparty_label }}</dd></div>
                        <div><dt>Origem</dt><dd>{{ $movement->origin_label }}</dd></div>
                    </dl>
                </div>
            @endforeach
        </div>
    </x-filament::section>

    @if ($blocked)
        <x-filament::section heading="Conciliações que precisam ser desfeitas" compact>
            <div class="cash-movement-deletion__list">
                @foreach ($links as $line)
                    @php($movementIds = $allocations->where('bank_statement_line_id', $line->id)->pluck('cash_movement_id')->push($line->cash_movement_id)->filter()->unique())
                    <div class="cash-movement-deletion__card" wire:key="deletion-bank-line-{{ $line->id }}">
                        <strong>Item bancário #{{ $line->id }} · {{ $line->description }}</strong>
                        <p>{{ $line->transaction_date->format('d/m/Y') }} · R$ {{ number_format($line->amount, 2, ',', '.') }} · {{ $line->financialAccount?->name }}</p>
                        <p>Importação #{{ $line->bank_statement_import_id }} · {{ $line->import?->file_name }}</p>
                        <p>Vinculado aos movimentos: {{ $movementIds->map(fn ($id) => '#'.$id)->implode(', ') }}.</p>
                        @if ($line->bank_reconciliation_group_id)
                            <p class="font-semibold">Conciliação composta #{{ $line->bank_reconciliation_group_id }}: todos os vínculos do grupo serão desfeitos, inclusive os demais itens abaixo. As baixas e os movimentos serão preservados nesta etapa.</p>
                            <ul class="cash-movement-deletion__group">
                                @foreach ($groups->get($line->bank_reconciliation_group_id, collect()) as $member)
                                    <li>
                                        Item bancário #{{ $member->id }} · {{ $member->transaction_date->format('d/m/Y') }} · {{ $member->description }} · R$ {{ number_format($member->amount, 2, ',', '.') }}
                                        <ul class="cash-movement-deletion__group">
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

@once
    {{-- The admin panel uses Filament's prebuilt CSS, without this view's Tailwind utilities. --}}
    <style>
        .cash-movement-deletion {
            display: grid;
            gap: 1.5rem;
            font-size: .875rem;
            line-height: 1.5;
        }

        .cash-movement-deletion__list {
            display: grid;
            gap: 1.25rem;
        }

        .cash-movement-deletion__card {
            display: grid;
            min-width: 0;
            gap: 1rem;
            padding: 1.25rem;
            border: 1px solid var(--gray-200, #e5e7eb);
            border-radius: .75rem;
            overflow-wrap: anywhere;
        }

        .dark .cash-movement-deletion__card {
            border-color: var(--gray-700, #374151);
        }

        .cash-movement-deletion__header,
        .cash-movement-deletion__badges {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: .625rem;
        }

        .cash-movement-deletion__header {
            justify-content: space-between;
        }

        .cash-movement-deletion__description {
            margin: 0;
            font-weight: 500;
        }

        .cash-movement-deletion__details {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 1rem 1.5rem;
            margin: 0;
        }

        .cash-movement-deletion__details dt {
            color: var(--gray-500, #6b7280);
        }

        .dark .cash-movement-deletion__details dt {
            color: var(--gray-400, #9ca3af);
        }

        .cash-movement-deletion__details dd {
            margin: .25rem 0 0;
        }

        .cash-movement-deletion__group {
            display: grid;
            gap: .75rem;
            margin: 0;
            padding-left: 1.25rem;
            list-style: disc;
        }

        .cash-movement-deletion__group .cash-movement-deletion__group {
            margin-top: .625rem;
        }

        @media (max-width: 640px) {
            .cash-movement-deletion__details {
                grid-template-columns: minmax(0, 1fr);
            }
        }
    </style>
@endonce
