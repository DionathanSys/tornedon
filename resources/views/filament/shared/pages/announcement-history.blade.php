<x-filament-panels::page>
    @php
        $announcements = $this->announcements();
        $total = $announcements->total();
    @endphp

    @include('filament.shared.partials.announcement-history-styles')

    <div class="announcements-history">
        <section class="announcements-intro" aria-labelledby="announcements-intro-title">
            <div class="announcements-intro-copy">
                <span class="announcements-eyebrow"><span class="announcements-live-dot" aria-hidden="true"></span>Em constante evolução</span>
                <h2 id="announcements-intro-title">Um lugar para acompanhar o que muda.</h2>
                <p>Novos recursos, melhorias e mudanças de regras. Tudo o que você precisa saber sobre as atualizações deste painel.</p>
                <span class="announcements-intro-note"><x-filament::icon icon="heroicon-o-bookmark" />Os comunicados continuam aqui mesmo depois da leitura.</span>
            </div>
            <div class="announcements-intro-aside">
                <span class="announcements-intro-icon" aria-hidden="true"><x-filament::icon icon="heroicon-o-megaphone" /></span>
                <span class="announcements-total"><strong>{{ number_format($total, 0, ',', '.') }}</strong>{{ $total === 1 ? 'comunicado publicado' : 'comunicados publicados' }}</span>
            </div>
        </section>

        @if ($total)
            <div class="announcements-list-heading">
                <h2>Últimas atualizações</h2>
                <span><x-filament::icon icon="heroicon-o-clock" />Mais recentes primeiro</span>
            </div>

            <div class="announcements-feed">
                @foreach ($announcements as $announcement)
                    @php
                        $type = array_key_exists($announcement->type, \App\Models\Announcement::TYPES) ? $announcement->type : 'feature';
                        $icon = match ($type) {
                            'rule' => 'heroicon-o-clipboard-document-check',
                            'improvement' => 'heroicon-o-arrow-trending-up',
                            default => 'heroicon-o-sparkles',
                        };
                        $publishedAt = $announcement->starts_at ?? $announcement->created_at;
                        $expired = $announcement->ends_at?->isPast();
                    @endphp
                    <article class="announcement-card {{ $announcement->read_at ? 'is-read' : 'is-unread' }}" wire:key="history-announcement-{{ $announcement->id }}" aria-labelledby="announcement-title-{{ $announcement->id }}">
                        <div class="announcement-card-main">
                            <span class="announcement-type-icon is-{{ $type }}" aria-hidden="true"><x-filament::icon :icon="$icon" /></span>
                            <div class="announcement-card-copy">
                                <div class="announcement-meta">
                                    <span class="announcement-type is-{{ $type }}">{{ \App\Models\Announcement::TYPES[$type] }}</span>
                                    <span class="announcement-meta-dot" aria-hidden="true">·</span>
                                    <time datetime="{{ $publishedAt->toIso8601String() }}" title="Publicado em {{ $publishedAt->format('d/m/Y H:i') }}">{{ $publishedAt->translatedFormat('d \d\e M \d\e Y') }}</time>
                                    @if ($expired)
                                        <span class="announcement-expired">Encerrado</span>
                                    @endif
                                </div>
                                <h3 id="announcement-title-{{ $announcement->id }}">{{ $announcement->title }}</h3>
                                <p class="announcement-summary">{{ $announcement->summary }}</p>
                            </div>
                            <span class="announcement-read-status {{ $announcement->read_at ? 'is-read' : 'is-unread' }}">
                                <x-filament::icon :icon="$announcement->read_at ? 'heroicon-o-check-circle' : 'heroicon-o-envelope'" />
                                {{ $announcement->read_at ? 'Lido' : 'Não lido' }}
                            </span>
                        </div>
                        <details class="announcement-details">
                            <summary>
                                <span class="announcement-details-closed">Ver detalhes</span>
                                <span class="announcement-details-open">Recolher detalhes</span>
                                <x-filament::icon icon="heroicon-o-chevron-down" />
                            </summary>
                            <div class="announcement-details-content announcement-rich-content">{{ \App\Support\AnnouncementContent::render($announcement->details) }}</div>
                        </details>
                        @if ($announcement->read_at)
                            <footer class="announcement-card-footer">
                                <x-filament::icon icon="heroicon-o-check" />
                                <span>Lido em <time datetime="{{ \Illuminate\Support\Carbon::parse($announcement->read_at)->toIso8601String() }}">{{ \Illuminate\Support\Carbon::parse($announcement->read_at)->format('d/m/Y \à\s H:i') }}</time></span>
                            </footer>
                        @endif
                    </article>
                @endforeach
            </div>

            @if ($announcements->hasPages())
                <div class="announcements-pagination">{{ $announcements->links() }}</div>
            @endif
        @else
            <section class="announcements-empty" aria-labelledby="announcements-empty-title">
                <span class="announcements-empty-icon" aria-hidden="true"><x-filament::icon icon="heroicon-o-sparkles" /></span>
                <h2 id="announcements-empty-title">As próximas novidades chegam por aqui</h2>
                <p>Nenhum comunicado publicado neste painel.</p>
                <span>Quando houver uma atualização, você poderá consultar todos os detalhes neste espaço.</span>
            </section>
        @endif
    </div>
</x-filament-panels::page>
