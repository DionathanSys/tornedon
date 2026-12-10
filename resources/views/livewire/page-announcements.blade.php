<div>
    @if (count($announcements))
        @include('filament.shared.partials.announcement-window-styles')

        @teleport('body')
        <aside
            class="announcement-window"
            aria-label="Novidades desta página"
            x-data="{
                minimized: false,
                dragging: false,
                x: 0,
                y: 0,
                origin: null,
                init() {
                    this.$nextTick(() => {
                        this.x = window.innerWidth - this.$el.offsetWidth - 20;
                        this.y = window.innerHeight - this.$el.offsetHeight - 96;
                        this.clamp();
                    });
                },
                clamp() {
                    this.x = Math.max(12, Math.min(this.x, window.innerWidth - this.$el.offsetWidth - 12));
                    this.y = Math.max(12, Math.min(this.y, window.innerHeight - this.$el.offsetHeight - 12));
                },
                start(event) {
                    if (event.button !== 0) return;
                    this.origin = { x: this.x, y: this.y, pointerX: event.clientX, pointerY: event.clientY };
                    this.dragging = true;
                    event.currentTarget.setPointerCapture(event.pointerId);
                },
                move(event) {
                    if (!this.dragging) return;
                    this.x = this.origin.x + event.clientX - this.origin.pointerX;
                    this.y = this.origin.y + event.clientY - this.origin.pointerY;
                    this.clamp();
                },
                nudge(dx, dy) {
                    this.x += dx;
                    this.y += dy;
                    this.clamp();
                },
                toggle() {
                    this.minimized = !this.minimized;
                    this.$nextTick(() => this.clamp());
                }
            }"
            :style="{ left: x + 'px', top: y + 'px' }"
            :class="{ 'is-dragging': dragging }"
            @resize.window.debounce.100ms="clamp()"
            @toggle.capture="$nextTick(() => clamp())"
            x-cloak
        >
            <header class="announcement-window-header">
                <button
                    type="button"
                    class="announcement-window-handle"
                    aria-label="Mover novidades. Arraste ou use as teclas de direção."
                    title="Arraste para mover"
                    @pointerdown="start($event)"
                    @pointermove="move($event)"
                    @pointerup="dragging = false"
                    @pointercancel="dragging = false"
                    @lostpointercapture="dragging = false"
                    @keydown.left.prevent="nudge(-20, 0)"
                    @keydown.right.prevent="nudge(20, 0)"
                    @keydown.up.prevent="nudge(0, -20)"
                    @keydown.down.prevent="nudge(0, 20)"
                >
                    <span class="announcement-window-mark"><x-filament::icon icon="heroicon-o-megaphone" /></span>
                    <span>Novidades desta página <small>{{ count($announcements) }} {{ count($announcements) === 1 ? 'comunicado não lido' : 'comunicados não lidos' }}</small></span>
                    <x-filament::icon icon="heroicon-o-bars-2" class="announcement-window-grip" />
                </button>
                <button type="button" class="announcement-window-toggle" @click="toggle()" :aria-expanded="(!minimized).toString()" :aria-label="minimized ? 'Expandir novidades' : 'Minimizar novidades'" :title="minimized ? 'Expandir novidades' : 'Minimizar novidades'">
                    <x-filament::icon icon="heroicon-o-chevron-down" x-show="!minimized" />
                    <x-filament::icon icon="heroicon-o-chevron-up" x-show="minimized" />
                </button>
            </header>

            <div class="announcement-window-body" x-show="!minimized">
                @foreach ($announcements as $announcement)
                    <section wire:key="announcement-{{ $announcement['id'] }}" class="announcement-window-item" aria-label="Comunicado">
                        <x-filament::badge color="{{ $announcement['type'] === 'rule' ? 'warning' : 'info' }}">
                            {{ \App\Models\Announcement::TYPES[$announcement['type']] ?? 'Novidade' }}
                        </x-filament::badge>
                        <h2>{{ $announcement['title'] }}</h2>
                        <p>{{ $announcement['summary'] }}</p>
                        <details>
                            <summary>Ver detalhes</summary>
                            <div class="announcement-window-details announcement-rich-content">{{ \App\Support\AnnouncementContent::render($announcement['details']) }}</div>
                        </details>
                        <x-filament::button size="sm" color="gray" wire:click="markRead({{ $announcement['id'] }})" wire:loading.attr="disabled">
                            Marcar como lido
                        </x-filament::button>
                    </section>
                @endforeach
            </div>
        </aside>
        @endteleport
    @endif
</div>
