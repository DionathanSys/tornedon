@once
    <style>
        .movement-history { --mh-border: #e5e7eb; --mh-muted: #6b7280; --mh-surface: #f9fafb; display: grid; grid-auto-rows: max-content; gap: 1rem; max-height: 36rem; overflow-y: auto; padding: .25rem; scrollbar-gutter: stable; }
        .dark .movement-history { --mh-border: #374151; --mh-muted: #9ca3af; --mh-surface: #1f2937; }
        .movement-history__card { border: 1px solid var(--mh-border); border-radius: .75rem; overflow: hidden; }
        .movement-history__heading { display: flex; justify-content: space-between; align-items: center; gap: 1rem; padding: .75rem 1rem; background: var(--mh-surface); font-weight: 600; }
        .movement-history__link { font-size: .8125rem; color: #2563eb; text-decoration: underline; }
        .dark .movement-history__link { color: #93c5fd; }
        .movement-history__body { padding: 1rem; max-height: 18rem; overflow-y: auto; overflow-wrap: anywhere; }
        .movement-history__description { font-size: .875rem; margin-bottom: 1rem; }
        .movement-history__fields { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 210px), 1fr)); gap: 1rem; font-size: .8125rem; }
        .movement-history__fields dt { color: var(--mh-muted); margin-bottom: .25rem; }
        .movement-history__fields dd { font-weight: 500; margin: 0; }
    </style>
@endonce

<div class="movement-history" tabindex="0" role="region" aria-label="Registros de origem e movimentos relacionados">
    @forelse ($getState() as $entry)
        <article class="movement-history__card">
            <header class="movement-history__heading">
                <h3>{{ $entry['label'] }}</h3>
                @if ($entry['url'])
                    <a class="movement-history__link" href="{{ $entry['url'] }}">Abrir registro</a>
                @endif
            </header>
            <div class="movement-history__body">
                <p class="movement-history__description">{{ $entry['description'] }}</p>
                <dl class="movement-history__fields">
                    <div><dt>Data financeira</dt><dd>{{ $entry['date'] ? \Illuminate\Support\Carbon::parse($entry['date'])->format('d/m/Y') : 'Não informada' }}</dd></div>
                    <div><dt>Valor</dt><dd>{{ $entry['amount'] !== null ? 'R$ '.number_format((float) $entry['amount'], 2, ',', '.') : 'Não informado' }}</dd></div>
                    @foreach (['registered_at' => 'Registrado em', 'updated_at' => 'Última atualização', 'reversed_at' => 'Estornado em'] as $field => $label)
                        @if ($field !== 'reversed_at' || !empty($entry[$field]))
                            <div><dt>{{ $label }}</dt><dd>{{ !empty($entry[$field]) ? \Illuminate\Support\Carbon::parse($entry[$field])->setTimezone(config('app.timezone'))->format('d/m/Y H:i:s') : 'Não informado' }}</dd></div>
                        @endif
                    @endforeach
                    @if (!empty($entry['registered_by']))
                        <div><dt>Registrado por</dt><dd>{{ $entry['registered_by'] }}</dd></div>
                    @endif
                </dl>
            </div>
        </article>
    @empty
        <p>Nenhum vínculo disponível para esta movimentação.</p>
    @endforelse
</div>
