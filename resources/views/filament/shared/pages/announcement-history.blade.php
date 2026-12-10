<x-filament-panels::page>
    @php($announcements = $this->announcements())
    <p>Consulte os comunicados deste painel, incluindo os já lidos e os encerrados.</p>
    @forelse ($announcements as $announcement)
        <x-filament::section :heading="$announcement->title">
            <x-filament::badge>{{ \App\Models\Announcement::TYPES[$announcement->type] ?? 'Novidade' }}</x-filament::badge>
            @if ($announcement->read_at)
                <p style="margin-top: .5rem; font-size: .875rem;">Lido em {{ \Illuminate\Support\Carbon::parse($announcement->read_at)->format('d/m/Y H:i') }}</p>
            @endif
            <p style="margin-top: .5rem;">{{ $announcement->summary }}</p>
            <details style="margin-top: .75rem;">
                <summary style="cursor: pointer;">Ver detalhes</summary>
                <div style="white-space: pre-wrap; overflow-wrap: anywhere; margin-top: .5rem;">{{ $announcement->details }}</div>
            </details>
        </x-filament::section>
    @empty
        <p>Nenhum comunicado publicado neste painel.</p>
    @endforelse
    {{ $announcements->links() }}
</x-filament-panels::page>
