@once
    <style>
        .announcement-rich-content { white-space: normal; overflow-wrap: anywhere; }
        .announcement-rich-content > :first-child { margin-top: 0; }
        .announcement-rich-content > :last-child { margin-bottom: 0; }
        .announcement-rich-content :is(p, ul, ol, blockquote) { margin-block: .65rem; }
        .announcement-rich-content strong, .announcement-rich-content b { font-weight: 700; }
        .announcement-rich-content em, .announcement-rich-content i { font-style: italic; }
        .announcement-rich-content u { text-decoration: underline; }
        .announcement-rich-content s { text-decoration: line-through; }
        .announcement-rich-content :is(h2, h3) { margin-block: 1rem .5rem; font-weight: 700; line-height: 1.5; }
        .announcement-rich-content h2 { font-size: 1.125rem; }
        .announcement-rich-content h3 { font-size: 1rem; }
        .announcement-rich-content ul { list-style: disc; padding-inline-start: 1.5rem; }
        .announcement-rich-content ol { list-style: decimal; padding-inline-start: 1.5rem; }
        .announcement-rich-content li { margin-block: .25rem; }
        .announcement-rich-content li > p { margin-block: .25rem; }
        .announcement-rich-content blockquote { border-inline-start: 3px solid currentColor; padding-inline-start: 1rem; font-style: italic; }
        .announcement-rich-content a { color: inherit; text-decoration: underline; text-underline-offset: .2rem; font-weight: 600; }
        .announcement-rich-content a:focus-visible { outline: 2px solid currentColor; outline-offset: 3px; }
    </style>
@endonce
