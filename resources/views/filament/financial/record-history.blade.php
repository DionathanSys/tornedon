<div class="space-y-4">
    <p class="text-sm text-gray-500">
        Até 100 eventos mais recentes. Operações de negócio e alterações dos registros são exibidas separadamente.
        Eventos antigos podem estar nos arquivos de auditoria, conforme a política de retenção.
    </p>
    @forelse ($entries as $entry)
        <div class="rounded-lg border border-gray-200 p-4 dark:border-gray-700 space-y-2">
            <p class="font-medium">{{ $entry->summary }}</p>
            <p class="text-sm text-gray-500">
                {{ $entry->occurred_at?->format('d/m/Y H:i:s') }} · {{ $entry->actor_name ?? 'Sistema' }}
                · {{ $entry->source_label }} · {{ $entry->entity_label }} #{{ $entry->auditable_id }}
            </p>
            <details>
                <summary class="cursor-pointer text-sm">Ver alterações</summary>
                <pre class="mt-2 overflow-auto whitespace-pre-wrap text-xs">{{ json_encode($entry->diff ?? ['antes' => $entry->before, 'depois' => $entry->after], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
            </details>
        </div>
    @empty
        <p class="text-sm text-gray-500">Nenhum evento de auditoria disponível para este registro.</p>
    @endforelse
</div>
