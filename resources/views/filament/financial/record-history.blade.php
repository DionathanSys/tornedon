@once
    <style>
        .financial-history { --history-border: #e5e7eb; --history-muted: #6b7280; --history-surface: #f9fafb; --history-after: #f0fdf4; color: #111827; font-size: .875rem; }
        .dark .financial-history { --history-border: #374151; --history-muted: #9ca3af; --history-surface: #1f2937; --history-after: #132d24; color: #f3f4f6; }
        .financial-history__intro { color: var(--history-muted); line-height: 1.6; margin-bottom: 1rem; }
        .financial-history__events { display: grid; grid-auto-rows: max-content; gap: 1rem; max-height: 65vh; overflow-y: auto; padding-right: .35rem; scrollbar-gutter: stable; }
        .financial-history__event { min-width: 0; border: 1px solid var(--history-border); border-radius: .75rem; overflow: hidden; }
        .financial-history__header { padding: 1rem; background: var(--history-surface); }
        .financial-history__title { font-weight: 600; margin: 0 0 .5rem; }
        .financial-history__meta { display: flex; flex-wrap: wrap; gap: .4rem 1rem; color: var(--history-muted); font-size: .75rem; }
        .financial-history__summary { cursor: pointer; padding: .75rem 1rem; font-weight: 500; }
        .financial-history__summary:focus-visible { outline: 2px solid #3b82f6; outline-offset: -3px; }
        .financial-history__count { color: var(--history-muted); font-size: .75rem; margin-left: .5rem; }
        .financial-history__changes { height: 20rem; max-height: 45vh; overflow: auto; border-top: 1px solid var(--history-border); overscroll-behavior: contain; scrollbar-gutter: stable; }
        .financial-history__table { width: 100%; min-width: 560px; border-collapse: separate; border-spacing: 0; table-layout: fixed; font-size: .8125rem; }
        .financial-history__table th { background: var(--history-surface); text-align: left; font-weight: 600; }
        .financial-history__table thead th { position: sticky; top: 0; z-index: 1; }
        .financial-history__table th, .financial-history__table td { padding: .75rem 1rem; border-bottom: 1px solid var(--history-border); vertical-align: top; overflow-wrap: anywhere; }
        .financial-history__table th:first-child { width: 28%; }
        .financial-history__value { white-space: pre-wrap; margin: 0; font: inherit; }
        .financial-history__before { color: var(--history-muted); }
        .financial-history__after { background: var(--history-after); }
        .financial-history__empty { padding: 1rem; color: var(--history-muted); }
    </style>
@endonce

<div class="financial-history">
    <p class="financial-history__intro">
        Até 100 eventos mais recentes. Operações de negócio e alterações dos registros são exibidas separadamente.
        Eventos antigos podem estar nos arquivos de auditoria, conforme a política de retenção.
    </p>
    <div class="financial-history__events">
    @forelse ($entries as $entry)
        @php($changes = \App\Support\Audit\FinancialHistoryPresentation::changes($entry))
        <article class="financial-history__event">
            <header class="financial-history__header">
                <h3 class="financial-history__title">{{ $entry->summary }}</h3>
                <div class="financial-history__meta">
                    <time>{{ $entry->occurred_at?->format('d/m/Y H:i:s') }}</time>
                    <span>{{ $entry->actor_name ?? 'Sistema' }}</span>
                    <span>{{ $entry->source_label }}</span>
                    <span>{{ $entry->entity_label }} #{{ $entry->auditable_id }}</span>
                </div>
            </header>
            @if ($changes !== [])
                <details @if ($loop->first) open @endif>
                    <summary class="financial-history__summary">
                        Ver alterações <span class="financial-history__count">{{ count($changes) }} {{ count($changes) === 1 ? 'campo' : 'campos' }}</span>
                    </summary>
                    <div class="financial-history__changes" tabindex="0" role="region" aria-label="Alterações: {{ $entry->summary }}">
                        <table class="financial-history__table" aria-label="Comparação dos campos alterados">
                            <thead><tr><th scope="col">Campo</th><th scope="col">Antes</th><th scope="col">Depois</th></tr></thead>
                            <tbody>
                                @foreach ($changes as $change)
                                    <tr>
                                        <th scope="row" title="{{ $change['field'] }}">{{ $change['label'] }}</th>
                                        <td class="financial-history__before"><p class="financial-history__value">{{ $change['before'] }}</p></td>
                                        <td class="financial-history__after"><p class="financial-history__value">{{ $change['after'] }}</p></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </details>
            @else
                <p class="financial-history__empty">Evento sem alterações de campos registradas.</p>
            @endif
        </article>
    @empty
        <p class="financial-history__empty">Nenhum evento de auditoria disponível para este registro.</p>
    @endforelse
    </div>
</div>
