<style>
    .pm-workspace { display: grid; gap: 1.25rem; align-items: start; }
    .pm-catalog, .pm-detail { min-width: 0; }
    .pm-detail { scroll-margin-top: 5rem; }
    .pm-panel { background: white; border: 1px solid #e5e7eb; border-radius: .8rem; overflow: hidden; }
    .pm-header { display: flex; justify-content: space-between; align-items: start; gap: .75rem; padding: 1.25rem; background: #f9fafb; }
    .pm-header h2 { font-size: 1.15rem; font-weight: 700; margin: .35rem 0; overflow-wrap: anywhere; }
    .pm-header p, .pm-eyebrow, .pm-note { font-size: .8rem; line-height: 1.6; color: #6b7280; }
    .pm-eyebrow { font-size: .7rem; letter-spacing: .025em; }
    .pm-section { border-top: 1px solid #e5e7eb; padding: 1.1rem 1.25rem; }
    .pm-section h3 { font-size: .9rem; font-weight: 650; margin-bottom: .65rem; }
    .pm-section-heading { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: .5rem; margin-bottom: .65rem; }
    .pm-section-heading h3 { margin-bottom: 0; }
    .pm-tag { font-size: .7rem; padding: .2rem .5rem; border-radius: .35rem; background: #f3f4f6; }
    .pm-metrics { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .9rem; margin: .5rem 0 .8rem; }
    .pm-metrics span, .pm-simulation-result span { display: block; color: #6b7280; font-size: .75rem; margin-bottom: .15rem; }
    .pm-metrics strong { font-size: 1rem; overflow-wrap: anywhere; }
    .pm-definition-list div { display: flex; justify-content: space-between; gap: 1rem; padding: .35rem 0; font-size: .8rem; }
    .pm-definition-list dt { color: #6b7280; }
    .pm-definition-list dd { text-align: right; font-weight: 500; }
    .pm-fields { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .75rem; margin: .8rem 0; }
    .pm-fields label { font-size: .75rem; font-weight: 500; }
    .pm-full { grid-column: 1 / -1; }
    .pm-detail input, .pm-detail select { width: 100%; margin-top: .25rem; border: 1px solid #d1d5db; border-radius: .4rem; background: white; padding: .45rem .6rem; font-size: .8rem; }
    .pm-section-heading select { margin-top: 0; }
    .pm-simulation-result { padding: .8rem; background: #f3f4f6; border-radius: .5rem; display: grid; gap: .65rem; margin-bottom: .65rem; }
    .pm-simulation-result strong { font-size: .95rem; }
    .pm-movement-list li { display: flex; justify-content: space-between; align-items: start; gap: .75rem; padding: .65rem 0; border-bottom: 1px solid #f3f4f6; font-size: .75rem; }
    .pm-movement-list li:last-child { border-bottom: 0; }
    .pm-movement-list strong, .pm-movement-list div > span { display: block; }
    .pm-movement-list div > span, .pm-movement-list p { color: #6b7280; margin-top: .2rem; }
    .pm-movement-list p { overflow-wrap: anywhere; }
    .pm-description { white-space: pre-line; }
    .pm-empty { padding: 3rem 1.5rem; text-align: center; }
    .pm-empty svg { width: 2.5rem; height: 2.5rem; color: #9ca3af; margin: 0 auto 1rem; }
    .pm-empty h2 { font-weight: 650; }
    .pm-empty p { font-size: .85rem; line-height: 1.6; color: #6b7280; margin-top: .5rem; }
    .pm-selected-row > td { background: #f0f9ff !important; }
    .pm-selected-row > td:first-child { box-shadow: inset 3px 0 #0284c7; }
    .pm-negative { color: #dc2626 !important; }
    .pm-sr-only { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0; }
    .dark .pm-panel { background: #18181b; border-color: #3f3f46; }
    .dark .pm-header, .dark .pm-tag, .dark .pm-simulation-result { background: #27272a; }
    .dark .pm-section { border-color: #3f3f46; }
    .dark .pm-header p, .dark .pm-eyebrow, .dark .pm-note, .dark .pm-metrics span, .dark .pm-definition-list dt, .dark .pm-simulation-result span, .dark .pm-empty p, .dark .pm-movement-list div > span, .dark .pm-movement-list p { color: #a1a1aa; }
    .dark .pm-detail input, .dark .pm-detail select { background: #18181b; border-color: #52525b; color: #f4f4f5; }
    .dark .pm-movement-list li { border-color: #3f3f46; }
    .dark .pm-selected-row > td { background: #082f49 !important; }
    .dark .pm-negative { color: #fca5a5 !important; }
    @media (min-width: 1280px) {
        .pm-workspace { grid-template-columns: minmax(0, 1.4fr) minmax(23rem, 1fr); }
        .pm-detail { position: sticky; top: 5rem; max-height: calc(100vh - 6rem); overflow-y: auto; scrollbar-gutter: stable; }
    }
</style>
