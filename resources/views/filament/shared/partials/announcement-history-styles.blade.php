@once
    <style>
        .announcements-history {
            --ah-surface: #fff;
            --ah-soft: #f8fafc;
            --ah-border: #e2e8f0;
            --ah-text: #182330;
            --ah-muted: #526174;
            --ah-teal: #0f766e;
            --ah-teal-soft: #edf8f5;
            --ah-blue: #1d4ed8;
            --ah-blue-soft: #eff6ff;
            --ah-amber: #92400e;
            --ah-amber-soft: #fffbeb;
            width: 100%;
            max-width: 1080px;
            margin-inline: auto;
            color: var(--ah-text);
        }
        :is(.dark, [data-theme="dark"]) .announcements-history {
            --ah-surface: #181f29;
            --ah-soft: #1c2633;
            --ah-border: #344151;
            --ah-text: #eaf0f6;
            --ah-muted: #a7b5c5;
            --ah-teal: #7dd3c5;
            --ah-teal-soft: #16372f;
            --ah-blue: #93c5fd;
            --ah-blue-soft: #1b304d;
            --ah-amber: #fcd38a;
            --ah-amber-soft: #3b2e1b;
        }
        .announcements-history svg { width: 1rem; height: 1rem; flex-shrink: 0; }
        .announcements-intro {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 2rem;
            padding: 2rem;
            border: 1px solid var(--ah-border);
            border-radius: 1rem;
            background: linear-gradient(115deg, var(--ah-surface) 35%, var(--ah-teal-soft));
        }
        .announcements-intro-copy { max-width: 40rem; }
        .announcements-eyebrow {
            display: inline-flex; align-items: center; gap: .5rem;
            color: var(--ah-teal); font-size: .7rem; font-weight: 700;
            letter-spacing: .1em; text-transform: uppercase;
        }
        .announcements-live-dot { width: .4rem; height: .4rem; border-radius: 50%; background: currentColor; }
        .announcements-intro h2 { margin: .65rem 0; font-size: 1.625rem; font-weight: 700; line-height: 1.25; letter-spacing: -.025em; text-wrap: balance; }
        .announcements-intro p { color: var(--ah-muted); font-size: .925rem; line-height: 1.75; }
        .announcements-intro-note { display: flex; align-items: center; gap: .45rem; margin-top: 1.25rem; color: var(--ah-muted); font-size: .75rem; line-height: 1.6; }
        .announcements-intro-aside { display: grid; justify-items: center; flex-shrink: 0; gap: 1rem; min-width: 9rem; text-align: center; }
        .announcements-intro-icon { display: grid; place-items: center; width: 4rem; height: 4rem; border-radius: 1.2rem; background: var(--ah-surface); border: 1px solid var(--ah-border); color: var(--ah-teal); transform: rotate(-6deg); }
        .announcements-intro-icon svg { width: 1.75rem; height: 1.75rem; }
        .announcements-total { display: grid; gap: .25rem; color: var(--ah-muted); font-size: .7rem; }
        .announcements-total strong { color: var(--ah-text); font-size: 1.75rem; line-height: 1; font-weight: 700; font-variant-numeric: tabular-nums; }
        .announcements-list-heading { display: flex; justify-content: space-between; align-items: center; gap: .75rem; margin: 2rem 0 1rem; }
        .announcements-list-heading h2 { font-size: .9rem; font-weight: 650; }
        .announcements-list-heading > span { display: inline-flex; align-items: center; gap: .4rem; color: var(--ah-muted); font-size: .75rem; }
        .announcements-feed { display: grid; gap: 1rem; }
        .announcement-card { min-width: 0; overflow: hidden; border: 1px solid var(--ah-border); border-radius: .875rem; background: var(--ah-surface); box-shadow: 0 2px 4px rgb(0 0 0 / 2%); }
        .announcement-card.is-unread { border-inline-start: 3px solid var(--ah-teal); }
        .announcement-card-main { display: flex; align-items: flex-start; gap: 1rem; padding: 1.5rem 1.5rem 1rem; }
        .announcement-type-icon { display: grid; place-items: center; flex-shrink: 0; width: 2.65rem; height: 2.65rem; border-radius: .8rem; }
        .announcement-type-icon svg { width: 1.25rem; height: 1.25rem; }
        .announcement-type-icon.is-feature { color: var(--ah-teal); background: var(--ah-teal-soft); }
        .announcement-type-icon.is-improvement { color: var(--ah-blue); background: var(--ah-blue-soft); }
        .announcement-type-icon.is-rule { color: var(--ah-amber); background: var(--ah-amber-soft); }
        .announcement-card-copy { flex: 1; min-width: 0; overflow-wrap: anywhere; }
        .announcement-meta { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; color: var(--ah-muted); font-size: .7rem; line-height: 1.5; }
        .announcement-type { font-weight: 650; }
        .announcement-type.is-feature { color: var(--ah-teal); }
        .announcement-type.is-improvement { color: var(--ah-blue); }
        .announcement-type.is-rule { color: var(--ah-amber); }
        .announcement-meta-dot { opacity: .6; }
        .announcement-expired { border: 1px solid var(--ah-border); border-radius: .35rem; padding: .05rem .4rem; font-size: .65rem; }
        .announcement-card h3 { margin: .5rem 0; color: var(--ah-text); font-size: 1.075rem; font-weight: 650; line-height: 1.45; letter-spacing: -.015em; }
        .announcement-summary { margin: 0; color: var(--ah-muted); font-size: .875rem; line-height: 1.75; }
        .announcement-read-status { display: inline-flex; align-items: center; gap: .35rem; flex-shrink: 0; border-radius: 2rem; padding: .3rem .6rem; font-size: .675rem; font-weight: 550; white-space: nowrap; }
        .announcement-read-status svg { width: .85rem; height: .85rem; }
        .announcement-read-status.is-read { color: var(--ah-muted); background: var(--ah-soft); }
        .announcement-read-status.is-unread { color: var(--ah-teal); background: var(--ah-teal-soft); }
        .announcement-details { margin: 0 1.5rem 1.25rem 5.15rem; }
        .announcement-details summary { display: flex; align-items: center; gap: .5rem; width: fit-content; padding-block: .35rem; border-radius: .25rem; color: var(--ah-teal); font-size: .8rem; font-weight: 600; cursor: pointer; list-style: none; }
        .announcement-details summary::-webkit-details-marker { display: none; }
        .announcement-details summary:hover { text-decoration: underline; text-underline-offset: .2rem; }
        .announcement-details summary:focus-visible { outline: 2px solid var(--ah-teal); outline-offset: 4px; }
        .announcement-details summary svg { width: .85rem; height: .85rem; }
        .announcement-details-open, .announcement-details[open] .announcement-details-closed { display: none; }
        .announcement-details[open] .announcement-details-open { display: inline; }
        .announcement-details[open] summary svg { transform: rotate(180deg); }
        .announcement-details-content { margin-top: .875rem; padding: 1rem 1.25rem; border: 1px solid var(--ah-border); border-radius: .65rem; background: var(--ah-soft); color: var(--ah-text); font-size: .875rem; line-height: 1.9; overflow-wrap: anywhere; }
        .announcement-card-footer { display: flex; align-items: center; gap: .4rem; padding: .7rem 1.5rem .7rem 5.15rem; border-top: 1px solid var(--ah-border); color: var(--ah-muted); font-size: .7rem; }
        .announcement-card-footer svg { width: .85rem; height: .85rem; }
        .announcements-pagination { margin-top: 1.5rem; padding: 1rem; background: var(--ah-surface); border: 1px solid var(--ah-border); border-radius: .875rem; }
        .announcements-empty { display: grid; justify-items: center; gap: .65rem; padding: 3.5rem 1.5rem; margin-top: 1.5rem; border: 1px dashed var(--ah-border); border-radius: 1rem; background: var(--ah-surface); text-align: center; }
        .announcements-empty-icon { display: grid; place-items: center; width: 3.5rem; height: 3.5rem; margin-bottom: .5rem; border-radius: 1rem; color: var(--ah-teal); background: var(--ah-teal-soft); }
        .announcements-empty-icon svg { width: 1.5rem; height: 1.5rem; }
        .announcements-empty h2 { font-size: 1rem; font-weight: 650; text-wrap: balance; }
        .announcements-empty p { color: var(--ah-muted); font-size: .875rem; }
        .announcements-empty > span:last-child { max-width: 26rem; color: var(--ah-muted); font-size: .8rem; line-height: 1.75; }
        @media (max-width: 640px) {
            .announcements-intro { gap: 1.25rem; align-items: flex-start; padding: 1.25rem; }
            .announcements-intro h2 { font-size: 1.25rem; }
            .announcements-intro p { font-size: .825rem; }
            .announcements-intro-note { font-size: .7rem; align-items: flex-start; }
            .announcements-intro-note svg { margin-top: .15rem; }
            .announcements-intro-aside { display: none; }
            .announcements-list-heading { margin-top: 1.5rem; }
            .announcements-list-heading > span { font-size: .65rem; }
            .announcements-list-heading > span svg { display: none; }
            .announcement-card-main { position: relative; flex-wrap: wrap; gap: .75rem; padding: 1.25rem 1rem .75rem; }
            .announcement-type-icon { width: 2.25rem; height: 2.25rem; border-radius: .65rem; }
            .announcement-card-copy { flex-basis: calc(100% - 3rem); }
            .announcement-card h3 { font-size: 1rem; }
            .announcement-read-status { margin-left: 3rem; }
            .announcement-details { margin: 0 1rem 1rem; }
            .announcement-details-content { padding: .875rem; }
            .announcement-card-footer { padding: .7rem 1rem; }
            .announcements-empty { padding: 2.5rem 1.25rem; }
        }
    </style>
@endonce
@include('filament.shared.partials.announcement-rich-content-styles')
