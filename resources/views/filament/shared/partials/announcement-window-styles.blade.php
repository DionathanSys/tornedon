@once
    <style>
        .announcement-window {
            --aw-surface: #fff;
            --aw-soft: #f4f8f7;
            --aw-border: #dce5e3;
            --aw-text: #182d2a;
            --aw-muted: #526761;
            --aw-accent: #0f766e;
            position: fixed;
            z-index: 40;
            display: flex;
            flex-direction: column;
            width: min(26rem, calc(100vw - 24px));
            max-height: calc(100dvh - 24px);
            overflow: hidden;
            border: 1px solid var(--aw-border);
            border-radius: 1rem;
            background: var(--aw-surface);
            color: var(--aw-text);
            box-shadow: 0 16px 48px rgb(0 0 0 / 16%), 0 2px 8px rgb(0 0 0 / 6%);
        }
        .announcement-window[x-cloak] { display: none !important; }
        :is(.dark, [data-theme="dark"]) .announcement-window {
            --aw-surface: #182520;
            --aw-soft: #1c3029;
            --aw-border: #3b5047;
            --aw-text: #eaf2ee;
            --aw-muted: #afc2b8;
            --aw-accent: #7dd3c5;
        }
        .announcement-window svg { width: 1rem; height: 1rem; flex-shrink: 0; }
        .announcement-window-header { display: flex; align-items: center; flex-shrink: 0; gap: .5rem; padding: .65rem; background: var(--aw-soft); border-bottom: 1px solid var(--aw-border); }
        .announcement-window-handle { display: flex; align-items: center; gap: .7rem; min-width: 0; flex: 1; padding: .2rem; border-radius: .4rem; text-align: left; touch-action: none; cursor: grab; user-select: none; }
        .announcement-window.is-dragging .announcement-window-handle { cursor: grabbing; }
        .announcement-window-handle > span:nth-child(2) { flex: 1; font-size: .85rem; font-weight: 650; }
        .announcement-window-handle small { display: block; margin-top: .15rem; color: var(--aw-muted); font-size: .7rem; font-weight: 400; }
        .announcement-window-mark { display: grid; place-items: center; width: 2.25rem; height: 2.25rem; flex-shrink: 0; border-radius: .65rem; color: var(--aw-accent); background: var(--aw-surface); border: 1px solid var(--aw-border); }
        .announcement-window-grip { color: var(--aw-muted); }
        .announcement-window-toggle { display: grid; place-items: center; width: 2rem; height: 2rem; flex-shrink: 0; border-radius: .5rem; color: var(--aw-muted); }
        .announcement-window-toggle:hover { background: var(--aw-surface); color: var(--aw-accent); }
        .announcement-window button:focus-visible, .announcement-window summary:focus-visible { outline: 2px solid var(--aw-accent); outline-offset: 2px; }
        .announcement-window-body { min-height: 0; overflow-y: auto; overscroll-behavior: contain; }
        .announcement-window-item { padding: 1.15rem; overflow-wrap: anywhere; }
        .announcement-window-item + .announcement-window-item { border-top: 1px solid var(--aw-border); }
        .announcement-window-item h2 { margin-top: .65rem; font-size: 1rem; font-weight: 650; line-height: 1.5; }
        .announcement-window-item p { margin-top: .4rem; color: var(--aw-muted); font-size: .825rem; line-height: 1.75; }
        .announcement-window-item details { margin-top: .75rem; font-size: .8rem; }
        .announcement-window-item summary { width: fit-content; cursor: pointer; color: var(--aw-accent); font-weight: 550; }
        .announcement-window-details { margin-top: .65rem; padding: .875rem; border-radius: .5rem; background: var(--aw-soft); line-height: 1.85; }
        .announcement-window-item > .fi-btn { margin-top: 1rem; }
    </style>
@endonce
@include('filament.shared.partials.announcement-rich-content-styles')
