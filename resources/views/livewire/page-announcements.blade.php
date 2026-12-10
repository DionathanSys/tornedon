<div>
    @if (! \Filament\Facades\Filament::getPanel($panel)->hasTenancy() || \Filament\Facades\Filament::getTenant())
        <div style="text-align: right; margin-bottom: .5rem; font-size: .875rem;">
            <a href="{{ \App\Filament\Shared\Pages\AnnouncementHistory::getUrl(panel: $panel) }}" style="text-decoration: underline;">Novidades</a>
        </div>
    @endif
    @foreach ($announcements as $announcement)
        <section wire:key="announcement-{{ $announcement['id'] }}" style="margin-bottom: 1rem; padding: 1rem; border: 1px solid #a1a1aa; border-radius: .75rem;" aria-label="Comunicado">
            <x-filament::badge color="{{ $announcement['type'] === 'rule' ? 'warning' : 'info' }}">
                {{ \App\Models\Announcement::TYPES[$announcement['type']] ?? 'Novidade' }}
            </x-filament::badge>
            <h2 style="font-weight: 600; margin-top: .5rem;">{{ $announcement['title'] }}</h2>
            <p style="margin-top: .25rem;">{{ $announcement['summary'] }}</p>
            <details style="margin-top: .75rem;">
                <summary style="cursor: pointer;">Ver detalhes</summary>
                <div style="white-space: pre-wrap; overflow-wrap: anywhere; margin-top: .5rem;">{{ $announcement['details'] }}</div>
            </details>
            <x-filament::button size="sm" color="gray" style="margin-top: .75rem;" wire:click="markRead({{ $announcement['id'] }})" wire:loading.attr="disabled">
                Marcar como lido
            </x-filament::button>
        </section>
    @endforeach
</div>
