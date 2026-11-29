<link rel="stylesheet" href="https://fonts.bunny.net/css?family=manrope:400,600|newsreader:400&amp;display=swap">
<style>
    :root {
        color-scheme: light dark;
        --ground: light-dark(#f7f5f2, #1b1a18);
        --surface: light-dark(#fbfaf8, #222120);
        --ink: light-dark(#262624, #ece9e3);
        --ink-muted: light-dark(#55544e, #b4b1a9);
        --ink-quiet: light-dark(#69675f, #9a978f);
        --hairline: light-dark(#dedad2, #3d3a35);
        --accent: light-dark(#701a24, #d9808b);
        --accent-fill: light-dark(#701a24, #8a2a36);
        --accent-hover: light-dark(#58141c, #701a24);
        --accent-foreground: #fbfaf8;
        --serif: 'Newsreader', 'Iowan Old Style', Georgia, serif;
        background: var(--ground);
    }

    body {
        box-sizing: border-box;
        max-width: 790px;
        margin: 0 auto;
        padding: clamp(16px, 4vw, 28px);
        background: var(--ground);
        color: var(--ink);
        font: 400 14px/1.55 'Manrope', system-ui, sans-serif;
    }

    .brand { display: flex; align-items: center; gap: 10px; margin-block-end: 10px; }
    .brand svg { width: 24px; height: 24px; flex: none; }
    h1, h2 { margin: 0; font-family: var(--serif); font-weight: 400; overflow-wrap: anywhere; }
    h1 { font-size: clamp(24px, 6vw, 34px); line-height: 1.1; letter-spacing: -.02em; }
    h2 { font-size: 21px; line-height: 1.2; }
    p { margin: 0; overflow-wrap: anywhere; }
    .meta { color: var(--ink-quiet); font-size: 13px; }
    .meta:empty, .notes:empty { display: none; }
    .notes { margin-block-start: 8px; color: var(--ink-muted); }

    input, button {
        box-sizing: border-box;
        border: 1px solid var(--hairline);
        border-radius: 6px;
        font: inherit;
        min-height: 40px;
        padding: 7px 12px;
    }

    input {
        color: var(--ink);
        background: var(--surface);
        border-color: color-mix(in srgb, var(--ink-quiet) 80%, transparent);
    }

    button { background: var(--surface); color: var(--ink); font-weight: 600; }
    button:enabled { cursor: pointer; }
    button:enabled:hover { border-color: var(--ink-quiet); }
    button:disabled { opacity: .65; }
    button.primary { background: var(--accent-fill); border-color: transparent; color: var(--accent-foreground); }
    button.primary:enabled:hover { background: var(--accent-hover); border-color: transparent; }
    :is(input, button):focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }

    .actions { display: flex; flex-wrap: wrap; gap: 8px; margin-block-start: 16px; }
    .preview {
        margin-block-start: 16px;
        padding: 12px 0 0;
        border-block-start: 1px solid var(--hairline);
        color: var(--ink);
        max-height: 240px;
        overflow: auto;
        overflow-wrap: anywhere;
        white-space: pre-wrap;
    }

    .search { margin-block-start: 18px; }
    label { display: block; margin-block-end: 6px; font-weight: 600; }
    .search-field { display: flex; gap: 8px; }
    .search-field input { flex: 1; min-width: 0; }
    #status:not(:empty) { margin-block-start: 12px; }
    #results { list-style: none; margin: 12px 0 0; padding: 0; }
    #results li { border-block-start: 1px solid var(--hairline); padding: 12px 0; }
    #results p { color: var(--ink-muted); margin-block-start: 4px; }
    button.artifact-link {
        display: block;
        padding: 0;
        border-color: transparent;
        background: transparent;
        color: var(--accent);
        text-decoration: underline;
        text-underline-offset: .2em;
    }
    button.artifact-link:enabled:hover { border-color: transparent; text-decoration-thickness: 2px; }
</style>
