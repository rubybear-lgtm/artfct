<x-mcp::app title="Artfct Library">
    <x-slot:head>
        @include('mcp.theme')
        <style>
            :root {
                --well: light-dark(#efece6, #2a2825);
                --well-hover: light-dark(#ebe8e1, #32302c);
                --accent-tint: light-dark(#f1e4e5, #341d21);
                --confirm: light-dark(#2f6b4f, #72b695);
                --confirm-tint: light-dark(#e6f0eb, #1d3127);
                --hero-shadow: light-dark(0 18px 42px -18px rgba(38, 38, 36, 0.16), 0 18px 42px -18px rgba(0, 0, 0, 0.55));
                --primary-shadow: light-dark(0 6px 16px -6px rgba(112, 26, 36, 0.45), 0 6px 16px -6px rgba(0, 0, 0, 0.5));
            }

            body {
                max-width: 1120px;
                padding: clamp(16px, 3vw, 28px) clamp(20px, 3vw, 32px) 48px;
                container-type: inline-size;
                container-name: portal;
            }

            .portal {
                display: flex;
                flex-direction: column;
                gap: 40px;
            }

            .portal-header {
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 12px;
                padding-block-end: 16px;
                border-block-end: 1px solid var(--hairline);
            }

            .portal-brand {
                display: flex;
                align-items: center;
                gap: 10px;
                min-width: 0;
            }

            .portal-brand svg {
                width: 24px;
                height: 24px;
                flex: none;
            }

            .portal-title {
                margin: 0;
                font-family: var(--serif);
                font-size: 20px;
                font-weight: 400;
                letter-spacing: -0.02em;
                line-height: 1.1;
            }

            .workspace-tag {
                display: inline-block;
                padding: 3px 8px;
                border-radius: 4px;
                background: var(--well);
                color: var(--ink-quiet);
                font-size: 12px;
                font-weight: 600;
                white-space: nowrap;
                overflow: hidden;
                text-overflow: ellipsis;
                max-width: 240px;
            }

            .workspace-tag:empty {
                display: none;
            }

            /* Hero — the single lifted surface */
            .hero {
                background: var(--surface);
                border: 1px solid var(--hairline);
                border-radius: 10px;
                box-shadow: var(--hero-shadow);
                padding: clamp(24px, 4vw, 40px) clamp(18px, 4vw, 36px);
                display: flex;
                flex-direction: column;
                align-items: center;
                text-align: center;
                gap: 16px;
            }

            .eyebrow {
                font-size: 11px;
                font-weight: 600;
                letter-spacing: 0.08em;
                text-transform: uppercase;
                color: var(--accent);
            }

            .hero h1 {
                max-width: 600px;
                font-family: var(--serif);
                font-size: clamp(26px, 4.2cqi, 40px);
                font-weight: 400;
                line-height: 1.08;
                letter-spacing: -0.02em;
            }

            .hero h1 em {
                font-style: italic;
                color: var(--accent);
            }

            .hero-sub {
                max-width: 540px;
                color: var(--ink-muted);
                font-size: 14px;
            }

            .composer-wrap {
                width: 100%;
                max-width: 640px;
                display: flex;
                flex-direction: column;
                gap: 10px;
            }

            .composer {
                display: flex;
                align-items: center;
                gap: 8px;
                padding: 6px;
                background: var(--ground);
                border: 1px solid var(--hairline);
                border-radius: 8px;
                transition: border-color 0.15s ease, box-shadow 0.15s ease;
            }

            .composer:focus-within {
                border-color: var(--accent);
                box-shadow: 0 0 0 3px var(--accent-tint);
            }

            .composer-type {
                min-height: 36px;
                padding: 6px 10px;
                border: 1px solid var(--hairline);
                border-radius: 6px;
                background: var(--surface);
                color: var(--ink);
                font-size: 13px;
                font-weight: 600;
                white-space: nowrap;
            }

            .composer input {
                flex: 1;
                min-width: 0;
                min-height: 36px;
                border: 0;
                border-radius: 0;
                background: transparent;
                padding: 6px 8px;
                font-size: 14px;
            }

            .composer input:focus-visible {
                outline: none;
            }

            .composer button.primary {
                min-height: 36px;
                padding: 6px 16px;
                border-radius: 6px;
                white-space: nowrap;
                transition: background 0.15s ease, transform 0.15s ease, box-shadow 0.15s ease;
            }

            .composer button.primary:enabled:hover {
                transform: translateY(-1px);
                box-shadow: var(--primary-shadow);
            }

            .quick-chips {
                display: flex;
                flex-wrap: wrap;
                justify-content: center;
                gap: 6px;
            }

            .chip {
                min-height: 28px;
                padding: 4px 10px;
                border: 1px solid var(--hairline);
                border-radius: 5px;
                background: var(--well);
                color: var(--ink-muted);
                font-size: 12px;
                font-weight: 600;
                transition: background 0.15s ease, color 0.15s ease, border-color 0.15s ease;
            }

            .chip:enabled:hover {
                background: var(--accent-tint);
                border-color: var(--accent);
                color: var(--accent);
            }

            .chip.active {
                background: var(--accent-tint);
                border-color: var(--accent);
                color: var(--accent);
            }

            /* Sections */
            .section {
                padding-block-start: 28px;
                border-block-start: 1px solid var(--hairline);
            }

            .section-head {
                display: flex;
                flex-wrap: wrap;
                align-items: baseline;
                justify-content: space-between;
                gap: 10px 16px;
                margin-block-end: 18px;
            }

            .section-head h2 {
                font-family: var(--serif);
                font-size: clamp(22px, 2.8cqi, 28px);
                font-weight: 400;
                letter-spacing: -0.02em;
                line-height: 1.15;
            }

            .section-head h2 span {
                color: var(--ink-quiet);
            }

            .filter-bar {
                display: flex;
                flex-wrap: wrap;
                align-items: center;
                gap: 6px;
            }

            /* Categorized templates */
            .template-categories {
                display: flex;
                flex-direction: column;
                gap: 28px;
            }

            .template-category[hidden] {
                display: none;
            }

            .category-head {
                display: flex;
                flex-wrap: wrap;
                align-items: baseline;
                justify-content: space-between;
                gap: 8px;
                margin-block-end: 12px;
            }

            .category-head h3 {
                margin: 0;
                font-family: var(--serif);
                font-size: 19px;
                font-weight: 500;
                letter-spacing: -0.01em;
            }

            .category-sub {
                font-size: 13px;
                color: var(--ink-quiet);
            }

            /* Featured 2-up showcase (Team collaboration) */
            .collab-grid {
                display: grid;
                grid-template-columns: 1.05fr 1.35fr;
                gap: 14px;
            }

            .collab-stack {
                display: flex;
                flex-direction: column;
                gap: 14px;
            }

            .tpl-card {
                background: var(--surface);
                border: 1px solid var(--hairline);
                border-radius: 10px;
                padding: 18px;
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 16px;
                transition: border-color 0.15s ease;
            }

            .tpl-card:hover {
                border-color: var(--ink-quiet);
            }

            .tpl-card.featured {
                padding: 22px;
                align-items: stretch;
                background: var(--surface);
            }

            .tpl-copy {
                display: flex;
                flex-direction: column;
                justify-content: center;
                gap: 6px;
                min-width: 0;
            }

            .tpl-copy h4 {
                margin: 0;
                font-size: 15px;
                font-weight: 600;
                line-height: 1.25;
            }

            .tpl-card.featured .tpl-copy h4 {
                font-family: var(--serif);
                font-size: 24px;
                font-weight: 400;
                letter-spacing: -0.02em;
            }

            .tpl-copy p {
                color: var(--ink-muted);
                font-size: 13px;
                max-width: 260px;
            }

            .tpl-cta {
                margin-block-start: 10px;
                align-self: flex-start;
                min-height: 34px;
                padding: 6px 12px;
                border-radius: 6px;
                font-size: 13px;
                font-weight: 600;
            }

            .tpl-cta.primary:enabled:hover {
                transform: translateY(-1px);
                box-shadow: var(--primary-shadow);
            }

            .tpl-unavailable {
                margin-block-start: 8px;
                font-size: 12px;
                color: var(--ink-quiet);
            }

            /* Editorial inline drawings inside template cards */
            .tpl-drawing {
                width: 170px;
                flex: none;
                border: 1px solid var(--hairline);
                border-radius: 8px;
                background: var(--ground);
                padding: 10px;
                display: flex;
                flex-direction: column;
                gap: 6px;
            }

            .kanban-cols {
                display: grid;
                grid-template-columns: repeat(3, 1fr);
                gap: 5px;
            }

            .kanban-col {
                background: var(--surface);
                border: 1px solid var(--hairline);
                border-radius: 4px;
                padding: 5px 4px;
                display: flex;
                flex-direction: column;
                gap: 4px;
            }

            .kanban-col-label {
                font-size: 9px;
                font-weight: 600;
                text-transform: uppercase;
                letter-spacing: 0.05em;
                color: var(--ink-quiet);
            }

            .kanban-item {
                height: 10px;
                border-radius: 3px;
                background: var(--well);
                border-inline-start: 2px solid var(--hairline);
            }

            .kanban-item.accent {
                background: var(--accent-tint);
                border-inline-start-color: var(--accent);
            }

            .feed-row {
                display: flex;
                align-items: center;
                gap: 6px;
                padding: 5px 7px;
                border: 1px solid var(--hairline);
                border-radius: 5px;
                background: var(--surface);
                font-size: 11px;
                color: var(--ink-muted);
            }

            .feed-tag {
                padding: 1px 5px;
                border-radius: 4px;
                background: var(--accent-tint);
                color: var(--accent);
                font-size: 9.5px;
                font-weight: 600;
                text-transform: uppercase;
                letter-spacing: 0.04em;
                flex: none;
            }

            .feed-tag.neutral {
                background: var(--well);
                color: var(--ink-quiet);
            }

            .wiki-stage {
                flex: 1;
                min-width: 220px;
                position: relative;
                display: flex;
                align-items: center;
                justify-content: flex-end;
            }

            .wiki-sheet {
                width: 100%;
                max-width: 290px;
                background: var(--ground);
                border: 1px solid var(--hairline);
                border-radius: 8px;
                padding: 14px 16px;
                display: flex;
                flex-direction: column;
                gap: 8px;
            }

            .wiki-sheet-head {
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 8px;
                padding-block-end: 6px;
                border-block-end: 1px solid var(--hairline);
            }

            .wiki-sheet-title {
                font-family: var(--serif);
                font-size: 15px;
                color: var(--ink);
            }

            .wiki-pill {
                padding: 2px 6px;
                border-radius: 4px;
                background: var(--accent-tint);
                color: var(--accent);
                font-size: 10px;
                font-weight: 600;
            }

            .wiki-list {
                margin: 0;
                padding: 0;
                list-style: none;
                display: flex;
                flex-direction: column;
                gap: 5px;
                font-size: 11.5px;
                color: var(--ink-muted);
            }

            .wiki-list li {
                padding: 4px 7px;
                border-radius: 4px;
                background: var(--surface);
                border: 1px solid var(--hairline);
            }

            .wiki-list li.highlight {
                background: var(--accent-tint);
                border-color: var(--hairline);
                border-inline-start: 2px solid var(--accent);
                color: var(--ink);
                font-weight: 600;
            }

            /* 3-up visual template cards */
            .cat-grid {
                display: grid;
                grid-template-columns: repeat(3, minmax(0, 1fr));
                gap: 14px;
            }

            .visual-card {
                background: var(--surface);
                border: 1px solid var(--hairline);
                border-radius: 10px;
                overflow: hidden;
                display: flex;
                flex-direction: column;
                transition: border-color 0.15s ease;
            }

            .visual-card:hover {
                border-color: var(--ink-quiet);
            }

            .visual-art {
                height: 110px;
                padding: 12px 14px;
                background: var(--ground);
                border-block-end: 1px solid var(--hairline);
                display: flex;
                align-items: center;
                justify-content: center;
            }

            .mini-sheet {
                width: 100%;
                height: 100%;
                background: var(--surface);
                border: 1px solid var(--hairline);
                border-radius: 6px;
                padding: 9px 11px;
                display: flex;
                flex-direction: column;
                justify-content: space-between;
            }

            .mini-sheet.tinted {
                background: var(--accent-tint);
                border-color: var(--hairline);
            }

            .mini-top {
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 6px;
            }

            .mini-tag {
                padding: 2px 6px;
                border-radius: 4px;
                background: var(--well);
                color: var(--ink-quiet);
                font-size: 9.5px;
                font-weight: 600;
                text-transform: uppercase;
                letter-spacing: 0.05em;
            }

            .mini-tag.accent {
                background: var(--accent-tint);
                color: var(--accent);
            }

            .mini-tag.confirm {
                background: var(--confirm-tint);
                color: var(--confirm);
            }

            .mini-title {
                font-family: var(--serif);
                font-size: 13.5px;
                color: var(--ink);
                line-height: 1.2;
            }

            .mini-rule {
                height: 4px;
                border-radius: 2px;
                background: var(--hairline);
            }

            .mini-rule.w-80 { width: 80%; }
            .mini-rule.w-60 { width: 60%; }
            .mini-rule.w-40 { width: 40%; }
            .mini-rule.accent { background: var(--accent); }

            .mini-swatches {
                display: flex;
                gap: 6px;
            }

            .mini-swatch {
                flex: 1;
                height: 20px;
                border-radius: 4px;
                border: 1px solid var(--hairline);
            }

            .mini-bars {
                display: flex;
                align-items: flex-end;
                gap: 5px;
                height: 40px;
            }

            .mini-bar {
                flex: 1;
                border-radius: 3px 3px 0 0;
                background: var(--well-hover);
                border: 1px solid var(--hairline);
            }

            .mini-bar.accent {
                background: var(--accent-fill);
                border-color: transparent;
            }

            .visual-body {
                padding: 14px;
                display: flex;
                flex-direction: column;
                gap: 6px;
                flex: 1;
            }

            .visual-body h4 {
                margin: 0;
                font-size: 14px;
                font-weight: 600;
            }

            .visual-body p {
                font-size: 13px;
                color: var(--ink-muted);
                flex: 1;
            }

            .visual-foot {
                margin-block-start: 8px;
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 8px;
            }

            .visual-kind {
                font-size: 12px;
                color: var(--ink-quiet);
            }

            .small-btn {
                min-height: 32px;
                padding: 4px 10px;
                border-radius: 6px;
                font-size: 12.5px;
                font-weight: 600;
            }

            /* Start from blank — hairline-divided frame */
            .blank-frame {
                display: grid;
                grid-template-columns: repeat(5, minmax(0, 1fr));
                background: var(--surface);
                border: 1px solid var(--hairline);
                border-radius: 10px;
                overflow: hidden;
            }

            .blank-item {
                border: 0;
                border-inline-end: 1px solid var(--hairline);
                border-radius: 0;
                background: transparent;
                color: var(--ink);
                padding: 16px;
                min-height: 110px;
                text-align: left;
                display: flex;
                flex-direction: column;
                justify-content: space-between;
                gap: 10px;
                transition: background 0.15s ease;
            }

            .blank-item:last-child {
                border-inline-end: 0;
            }

            .blank-item:enabled:hover {
                background: var(--accent-tint);
                border-color: var(--hairline);
            }

            .blank-well {
                width: 30px;
                height: 30px;
                border-radius: 5px;
                background: var(--well);
                color: var(--accent);
                display: inline-flex;
                align-items: center;
                justify-content: center;
                font-family: var(--serif);
                font-size: 16px;
            }

            .blank-item strong {
                display: block;
                font-size: 13.5px;
                font-weight: 600;
            }

            .blank-item span {
                display: block;
                font-size: 12px;
                font-weight: 400;
                color: var(--ink-muted);
                margin-block-start: 2px;
            }

            /* Recent artifacts (bottom) */
            .recent-tools {
                display: flex;
                flex-wrap: wrap;
                align-items: center;
                gap: 8px;
            }

            .recent-search {
                min-height: 34px;
                padding: 5px 10px;
                border-radius: 8px;
                width: 210px;
                font-size: 13px;
            }

            .view-toggle {
                display: inline-flex;
                border: 1px solid var(--hairline);
                border-radius: 6px;
                overflow: hidden;
                background: var(--surface);
            }

            .view-toggle button {
                min-height: 32px;
                padding: 4px 10px;
                border: 0;
                border-radius: 0;
                background: transparent;
                color: var(--ink-muted);
                font-size: 12px;
            }

            .view-toggle button.active {
                background: var(--accent-tint);
                color: var(--accent);
            }

            .status-line {
                display: flex;
                flex-wrap: wrap;
                align-items: center;
                justify-content: space-between;
                gap: 8px;
                margin-block-end: 10px;
            }

            .action-banner {
                padding: 8px 12px;
                border-radius: 6px;
                background: var(--confirm-tint);
                color: var(--confirm);
                font-size: 13px;
                font-weight: 600;
                margin-block-end: 12px;
            }

            .action-banner.error {
                background: var(--accent-tint);
                color: var(--accent);
            }

            .action-banner:empty {
                display: none;
            }

            .recent-list {
                list-style: none;
                margin: 0;
                padding: 0;
                border-block-start: 1px solid var(--hairline);
            }

            .recent-list.grid-view {
                border-block-start: 0;
                display: grid;
                grid-template-columns: repeat(3, minmax(0, 1fr));
                gap: 12px;
            }

            .artifact-row {
                padding: 14px 12px;
                border-block-end: 1px solid var(--hairline);
                display: flex;
                flex-direction: column;
                gap: 10px;
                transition: background 0.15s ease;
            }

            .artifact-row:hover {
                background: var(--surface);
            }

            .artifact-row.just-added {
                background: var(--confirm-tint);
                border-inline-start: 2px solid var(--confirm);
            }

            .recent-list.grid-view .artifact-row {
                background: var(--surface);
                border: 1px solid var(--hairline);
                border-radius: 8px;
                padding: 14px;
            }

            .recent-list.grid-view .artifact-row.just-added {
                background: var(--confirm-tint);
                border-color: var(--confirm);
            }

            .row-main {
                display: flex;
                align-items: flex-start;
                gap: 12px;
                min-width: 0;
            }

            .row-well {
                width: 30px;
                height: 30px;
                border-radius: 5px;
                background: var(--well);
                color: var(--ink-muted);
                font-family: var(--serif);
                font-size: 14px;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                flex: none;
                margin-block-start: 2px;
            }

            .row-text {
                flex: 1;
                min-width: 0;
            }

            .row-title-line {
                display: flex;
                flex-wrap: wrap;
                align-items: center;
                gap: 8px;
            }

            .row-title {
                margin: 0;
                font-family: 'Manrope', system-ui, sans-serif;
                font-size: 14px;
                font-weight: 600;
                line-height: 1.3;
                color: var(--ink);
            }

            .row-tag {
                padding: 2px 6px;
                border-radius: 4px;
                background: var(--well);
                color: var(--ink-quiet);
                font-size: 11px;
                font-weight: 600;
            }

            .row-tag.added {
                background: var(--confirm-tint);
                color: var(--confirm);
            }

            .row-desc {
                margin-block-start: 4px;
                font-size: 13px;
                color: var(--ink-muted);
            }

            .row-meta {
                margin-block-start: 4px;
                font-size: 12px;
                color: var(--ink-quiet);
            }

            .row-actions {
                display: flex;
                flex-wrap: wrap;
                gap: 8px;
                padding-inline-start: 42px;
            }

            .recent-list.grid-view .row-actions {
                padding-inline-start: 0;
                margin-block-start: auto;
            }

            .row-actions button {
                min-height: 32px;
                padding: 4px 10px;
                font-size: 12.5px;
                border-radius: 6px;
            }

            .row-preview {
                margin-inline-start: 42px;
                padding: 10px 12px;
                border: 1px solid var(--hairline);
                border-radius: 6px;
                background: var(--ground);
                color: var(--ink);
                font-size: 13px;
                max-height: 220px;
                overflow: auto;
                white-space: pre-wrap;
                overflow-wrap: anywhere;
            }

            .recent-list.grid-view .row-preview {
                margin-inline-start: 0;
            }

            /* Responsive container queries for aux_pane and inline surfaces */
            @container portal (max-width: 860px) {
                .collab-grid {
                    grid-template-columns: 1fr;
                }
                .cat-grid {
                    grid-template-columns: repeat(2, minmax(0, 1fr));
                }
                .blank-frame {
                    grid-template-columns: repeat(3, minmax(0, 1fr));
                }
                .blank-item {
                    border-block-end: 1px solid var(--hairline);
                }
                .recent-list.grid-view {
                    grid-template-columns: repeat(2, minmax(0, 1fr));
                }
            }

            @container portal (max-width: 540px) {
                .portal {
                    gap: 28px;
                }
                .composer {
                    flex-wrap: wrap;
                }
                .composer button.primary {
                    width: 100%;
                }
                .tpl-drawing,
                .wiki-stage {
                    display: none;
                }
                .cat-grid,
                .recent-list.grid-view {
                    grid-template-columns: 1fr;
                }
                .blank-frame {
                    grid-template-columns: repeat(2, minmax(0, 1fr));
                }
                .recent-search {
                    width: 100%;
                }
                .row-actions,
                .row-preview {
                    margin-inline-start: 0;
                    padding-inline-start: 0;
                }
            }

            @media (prefers-reduced-motion: reduce) {
                *, *::before, *::after {
                    transition: none !important;
                }
            }
        </style>
        <script type="module">
            @include('mcp.artifact-actions')

            createMcpApp((app) => {
                app.autoResize();

                const workspaceEl = document.getElementById('workspace');
                const heroTitle = document.getElementById('hero-title');
                const heroSub = document.getElementById('hero-sub');
                const composerForm = document.getElementById('composer-form');
                const composerType = document.getElementById('composer-type');
                const queryInput = document.getElementById('query');
                const submitButton = document.getElementById('submit');
                const recentSearch = document.getElementById('recent-search');
                const statusEl = document.getElementById('status');
                const actionStatus = document.getElementById('action-status');
                const resultsEl = document.getElementById('results');
                const collectionsBar = document.getElementById('collections-bar');
                const collabCategory = document.getElementById('collab-category');
                const collabFilterBtn = document.querySelector('[data-tpl-cat="collab"]');
                const collabStack = document.getElementById('collab-stack');
                const collabFeatured = document.getElementById('collab-featured');
                const recentSection = document.getElementById('recent-section');

                const ARTIFACT_TYPES = [
                    { label: 'Web page', prompt: 'Build a self-contained HTML page for ' },
                    { label: 'Team doc', prompt: 'Write a concise one-page team brief for ' },
                    { label: 'Presentation', prompt: 'Create a fullscreen HTML slide deck about ' },
                    { label: 'Mockup', prompt: 'Design an interactive UI mockup for ' },
                    { label: 'Dashboard', prompt: 'Build a metrics dashboard showing ' },
                    { label: 'Decision post', prompt: 'Draft a team decision post about ' },
                ];

                let connected = false;
                let activeDeepLink;
                let requestNumber = 0;
                let activeCollection = '';
                let activeTemplateCategory = 'all';
                let viewMode = 'rows';
                let typeIndex = 0;
                let lastPulledId = null;

                function canSendMessage() {
                    return app.getHostCapabilities()?.message != null;
                }

                function setBanner(message, isError = false) {
                    actionStatus.textContent = message || '';
                    actionStatus.classList.toggle('error', Boolean(isError));
                }

                function updateHeroCapabilities() {
                    if (canSendMessage()) {
                        heroTitle.innerHTML = 'Start something <em>shared</em> with your team.';
                        heroSub.textContent = 'Describe an artifact to create in chat, start from a template, or browse what your team already published.';
                        composerType.hidden = false;
                        queryInput.placeholder = 'Describe what to build, or search your library…';
                        submitButton.textContent = 'Start in chat';
                    } else {
                        heroTitle.innerHTML = 'Your team’s <em>shared</em> library.';
                        heroSub.textContent = 'Pull an official template into this workspace or search what your team and AI tools already published.';
                        composerType.hidden = true;
                        queryInput.placeholder = 'Search decisions, specs, mockups, and dashboards…';
                        submitButton.textContent = 'Search';
                    }
                }

                async function openArtifactLink(url) {
                    if (typeof url !== 'string' || !/^https:\/\//.test(url)) return;
                    try {
                        const result = await app.openLink(url);
                        if (result?.isError) setBanner('The artifact could not be opened here. Use the link in the conversation.', true);
                    } catch {
                        setBanner('The artifact could not be opened here. Use the link in the conversation.', true);
                    }
                }

                async function sendStarterPrompt(text, label) {
                    if (!canSendMessage()) {
                        setBanner(`Open Artfct Library from a chat side pane to start "${label}" directly in conversation.`);
                        return;
                    }
                    try {
                        const result = await app.sendMessage({
                            role: 'user',
                            content: [{ type: 'text', text }],
                        });
                        if (result?.isError) throw new Error('Message failed');
                        setBanner(`Sent "${label}" to this conversation.`);
                    } catch {
                        setBanner('Could not send to this conversation. You can ask directly in the chat.', true);
                    }
                }

                function makeTemplateDrawing(key) {
                    if (key === 'kanban') {
                        const box = document.createElement('div');
                        box.className = 'tpl-drawing';
                        box.setAttribute('aria-hidden', 'true');
                        box.innerHTML = '<div class="kanban-cols">'
                            + '<div class="kanban-col"><span class="kanban-col-label">Todo</span><div class="kanban-item"></div><div class="kanban-item"></div></div>'
                            + '<div class="kanban-col"><span class="kanban-col-label">Doing</span><div class="kanban-item accent"></div></div>'
                            + '<div class="kanban-col"><span class="kanban-col-label">Done</span><div class="kanban-item"></div><div class="kanban-item"></div></div>'
                            + '</div>';
                        return box;
                    }
                    if (key === 'announcements') {
                        const box = document.createElement('div');
                        box.className = 'tpl-drawing';
                        box.setAttribute('aria-hidden', 'true');
                        box.innerHTML = '<div class="feed-row"><span class="feed-tag">New</span><span>Launch dates updated</span></div>'
                            + '<div class="feed-row"><span class="feed-tag neutral">Note</span><span>Q4 goals published</span></div>';
                        return box;
                    }
                    const stage = document.createElement('div');
                    stage.className = 'wiki-stage';
                    stage.setAttribute('aria-hidden', 'true');
                    stage.innerHTML = '<div class="wiki-sheet">'
                        + '<div class="wiki-sheet-head"><span class="wiki-sheet-title">Team index</span><span class="wiki-pill">Shared</span></div>'
                        + '<ul class="wiki-list">'
                        + '<li class="highlight">Architecture and decisions</li>'
                        + '<li>Runbooks and release steps</li>'
                        + '<li>Recent activity log</li>'
                        + '</ul></div>';
                    return stage;
                }

                async function handlePullTemplate(template, button) {
                    if (button.disabled) return;
                    const original = button.textContent;
                    button.disabled = true;
                    button.textContent = 'Adding…';
                    setBanner('');
                    try {
                        const requestId = (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function')
                            ? crypto.randomUUID()
                            : `tpl-${Date.now()}-${Math.random().toString(16).slice(2, 10)}`;
                        const response = await app.callServerTool({
                            name: 'pull_template',
                            arguments: { template: template.key, request_id: requestId },
                        });
                        if (response.isError) {
                            const msg = response.structuredContent?.message || 'Could not add this template to the workspace.';
                            setBanner(msg, true);
                            return;
                        }
                        const pulled = response.structuredContent;
                        lastPulledId = pulled?.id || null;
                        setBanner(`Added "${pulled?.title || template.title}" to your library.`);
                        activeCollection = '';
                        recentSearch.value = '';
                        updateCollectionButtons();
                        await loadArtifacts('');
                        recentSection.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    } catch {
                        setBanner('Could not add this template right now. Try again in a moment.', true);
                    } finally {
                        button.disabled = false;
                        button.textContent = original;
                    }
                }

                function buildOfficialTemplateCard(template, featured) {
                    const card = document.createElement('article');
                    card.className = featured ? 'tpl-card featured' : 'tpl-card';

                    const copy = document.createElement('div');
                    copy.className = 'tpl-copy';

                    const title = document.createElement('h4');
                    title.textContent = template.title || template.key;
                    copy.append(title);

                    if (template.description) {
                        const desc = document.createElement('p');
                        desc.textContent = template.description;
                        copy.append(desc);
                    }

                    if (template.available === false) {
                        const reason = document.createElement('p');
                        reason.className = 'tpl-unavailable';
                        reason.textContent = template.unavailable_reason || 'Not enabled for this workspace yet.';
                        copy.append(reason);
                    } else {
                        const btn = document.createElement('button');
                        btn.type = 'button';
                        btn.className = featured ? 'tpl-cta primary' : 'tpl-cta';
                        btn.textContent = 'Use template';
                        btn.addEventListener('click', () => handlePullTemplate(template, btn));
                        copy.append(btn);
                    }

                    card.append(copy, makeTemplateDrawing(template.key));
                    return card;
                }

                async function loadOfficialTemplates() {
                    try {
                        const response = await app.callServerTool({
                            name: 'list_templates',
                            arguments: {},
                        });
                        const templates = response.structuredContent?.templates;
                        if (response.isError || !Array.isArray(templates) || templates.length === 0) {
                            collabCategory.hidden = true;
                            if (collabFilterBtn) collabFilterBtn.hidden = true;
                            return;
                        }

                        if (collabFilterBtn) collabFilterBtn.hidden = false;
                        collabStack.replaceChildren();
                        collabFeatured.replaceChildren();

                        const featuredTemplate = templates.find((t) => t.key === 'team-wiki') || templates[templates.length - 1];
                        const stackTemplates = templates.filter((t) => t !== featuredTemplate);

                        for (const tpl of stackTemplates) {
                            collabStack.append(buildOfficialTemplateCard(tpl, false));
                        }
                        if (featuredTemplate) {
                            collabFeatured.append(buildOfficialTemplateCard(featuredTemplate, true));
                        }

                        collabCategory.dataset.loaded = 'true';
                        applyTemplateCategoryFilter();
                    } catch {
                        collabCategory.hidden = true;
                        if (collabFilterBtn) collabFilterBtn.hidden = true;
                    }
                }

                function updateCollectionButtons() {
                    collectionsBar.querySelectorAll('button[data-collection]').forEach((btn) => {
                        btn.classList.toggle('active', btn.dataset.collection === activeCollection);
                    });
                }

                async function loadCollections() {
                    try {
                        const response = await app.callServerTool({
                            name: 'list_collections',
                            arguments: { limit: 10 },
                        });
                        const collections = response.structuredContent?.collections;
                        if (response.isError || !Array.isArray(collections) || collections.length === 0) {
                            return;
                        }
                        collectionsBar.replaceChildren();
                        const allBtn = document.createElement('button');
                        allBtn.type = 'button';
                        allBtn.className = 'chip active';
                        allBtn.dataset.collection = '';
                        allBtn.textContent = 'All';
                        allBtn.addEventListener('click', () => {
                            activeCollection = '';
                            updateCollectionButtons();
                            loadArtifacts(recentSearch.value.trim());
                        });
                        collectionsBar.append(allBtn);

                        for (const col of collections) {
                            if (typeof col?.name !== 'string' || !col.name) continue;
                            const btn = document.createElement('button');
                            btn.type = 'button';
                            btn.className = 'chip';
                            btn.dataset.collection = col.name;
                            btn.textContent = col.name;
                            btn.addEventListener('click', () => {
                                activeCollection = col.name;
                                updateCollectionButtons();
                                loadArtifacts(recentSearch.value.trim());
                            });
                            collectionsBar.append(btn);
                        }
                    } catch {
                        // Collections are optional; keep default view.
                    }
                }

                function applyTemplateCategoryFilter() {
                    document.querySelectorAll('.template-category').forEach((section) => {
                        if (section === collabCategory && section.dataset.loaded !== 'true') {
                            section.hidden = true;
                            return;
                        }
                        const cat = section.dataset.cat;
                        section.hidden = activeTemplateCategory !== 'all' && activeTemplateCategory !== cat;
                    });
                }

                function glyphForType(type) {
                    switch (type) {
                        case 'slide_deck': return 'S';
                        case 'dashboard': return 'D';
                        case 'mockup': return 'M';
                        case 'post': return 'P';
                        case 'design_system': return 'B';
                        case 'table': return 'T';
                        default: return 'A';
                    }
                }

                function formatTypeLabel(type) {
                    if (typeof type !== 'string' || !type) return '';
                    return type.replace(/_/g, ' ');
                }

                async function loadArtifacts(term) {
                    const request = ++requestNumber;
                    submitButton.disabled = true;
                    statusEl.textContent = term ? 'Searching…' : 'Loading recent artifacts…';
                    resultsEl.replaceChildren();
                    try {
                        const toolCall = term
                            ? {
                                name: 'search_artifacts',
                                arguments: activeCollection
                                    ? { query: term, collection: activeCollection, limit: 15 }
                                    : { query: term, limit: 15 },
                            }
                            : {
                                name: 'list_artifacts',
                                arguments: activeCollection
                                    ? { collection: activeCollection, sort: 'updated', limit: 12 }
                                    : { sort: 'updated', limit: 12 },
                            };
                        const response = await app.callServerTool(toolCall);
                        if (request !== requestNumber) return;
                        if (response.isError) throw new Error('Library unavailable');
                        const matches = term ? response.structuredContent?.results : response.structuredContent?.artifacts;
                        if (!Array.isArray(matches)) throw new Error('Library unavailable');

                        for (const artifact of matches) {
                            const item = document.createElement('li');
                            item.className = 'artifact-row';
                            if (lastPulledId && artifact.id === lastPulledId) {
                                item.classList.add('just-added');
                            }

                            const main = document.createElement('div');
                            main.className = 'row-main';

                            const well = document.createElement('span');
                            well.className = 'row-well';
                            well.setAttribute('aria-hidden', 'true');
                            well.textContent = glyphForType(artifact.artifact_type);

                            const textWrap = document.createElement('div');
                            textWrap.className = 'row-text';

                            const titleLine = document.createElement('div');
                            titleLine.className = 'row-title-line';

                            const title = document.createElement('h4');
                            title.className = 'row-title';
                            title.textContent = artifact.title || 'Untitled artifact';
                            titleLine.append(title);

                            const typeLabel = formatTypeLabel(artifact.artifact_type);
                            if (typeLabel) {
                                const tag = document.createElement('span');
                                tag.className = 'row-tag';
                                tag.textContent = typeLabel;
                                titleLine.append(tag);
                            }

                            if (lastPulledId && artifact.id === lastPulledId) {
                                const added = document.createElement('span');
                                added.className = 'row-tag added';
                                added.textContent = 'Added';
                                titleLine.append(added);
                            }

                            textWrap.append(titleLine);

                            const summary = artifact.description || artifact.snippet;
                            if (summary) {
                                const desc = document.createElement('p');
                                desc.className = 'row-desc';
                                desc.textContent = summary;
                                textWrap.append(desc);
                            }

                            const metaParts = [];
                            if (Number.isInteger(artifact.version)) metaParts.push(`Version ${artifact.version}`);
                            if (typeof artifact.sharing === 'string') metaParts.push(artifact.sharing);
                            if (metaParts.length) {
                                const meta = document.createElement('p');
                                meta.className = 'row-meta';
                                meta.textContent = metaParts.join(' · ');
                                textWrap.append(meta);
                            }

                            main.append(well, textWrap);
                            item.append(main);

                            const actions = document.createElement('div');
                            actions.className = 'row-actions';

                            const preview = document.createElement('div');
                            preview.className = 'row-preview';
                            preview.hidden = true;
                            preview.tabIndex = 0;
                            preview.setAttribute('role', 'status');

                            if (typeof artifact.view_url === 'string' && /^https:\/\//.test(artifact.view_url)) {
                                const open = document.createElement('button');
                                open.type = 'button';
                                open.className = 'primary';
                                open.textContent = 'Open in Artfct';
                                open.setAttribute('aria-label', `Open ${title.textContent} in Artfct`);
                                open.addEventListener('click', () => openArtifactLink(artifact.view_url));
                                actions.append(open);
                            }

                            if (typeof artifact.id === 'string') {
                                const previewButton = document.createElement('button');
                                previewButton.type = 'button';
                                previewButton.textContent = 'Preview text';
                                previewButton.setAttribute('aria-label', `Preview text for ${title.textContent}`);
                                previewButton.setAttribute('aria-expanded', 'false');
                                previewButton.addEventListener('click', async () => {
                                    if (!preview.hidden) {
                                        preview.hidden = true;
                                        previewButton.textContent = 'Preview text';
                                        previewButton.setAttribute('aria-expanded', 'false');
                                        return;
                                    }
                                    preview.hidden = false;
                                    previewButton.textContent = 'Hide preview';
                                    previewButton.setAttribute('aria-expanded', 'true');
                                    preview.textContent = 'Loading preview…';
                                    previewButton.disabled = true;
                                    try {
                                        preview.textContent = await readArtifactPreview(app, artifact);
                                    } catch {
                                        preview.textContent = 'Text preview unavailable. Open the artifact in Artfct.';
                                    } finally {
                                        previewButton.disabled = false;
                                    }
                                });
                                actions.append(previewButton);

                                if (canAttachArtifact(app)) {
                                    const attach = document.createElement('button');
                                    attach.type = 'button';
                                    attach.textContent = 'Use in chat';
                                    attach.setAttribute('aria-label', `Use ${title.textContent} in chat`);
                                    attach.addEventListener('click', async () => {
                                        attach.disabled = true;
                                        try {
                                            await attachArtifact(app, artifact);
                                            setBanner(`Added ${title.textContent} to this chat.`);
                                        } catch {
                                            setBanner('Could not add the artifact. You can use its Artfct link.', true);
                                        } finally {
                                            attach.disabled = false;
                                        }
                                    });
                                    actions.append(attach);
                                }
                            }

                            item.append(actions, preview);
                            resultsEl.append(item);
                        }

                        if (term) {
                            statusEl.textContent = matches.length === 0
                                ? 'No matching artifacts.'
                                : `${matches.length} ${matches.length === 1 ? 'result' : 'results'}`;
                        } else {
                            statusEl.textContent = matches.length
                                ? `${matches.length} recently updated`
                                : 'No artifacts in this workspace yet.';
                        }
                    } catch {
                        if (request === requestNumber) {
                            statusEl.textContent = 'The library is unavailable. Try again or ask to search in the conversation.';
                        }
                    } finally {
                        if (request === requestNumber) submitButton.disabled = false;
                    }
                }

                function openDeepLink(hostContext) {
                    const deepLink = hostContext?.['openai/deepLink'];
                    const path = deepLink?.url;
                    if (!connected || typeof path !== 'string' || deepLink === activeDeepLink) return false;
                    if (path !== '/' && !path.startsWith('/?')) return false;
                    activeDeepLink = deepLink;
                    const q = new URLSearchParams(path.slice(2)).get('q')?.slice(0, 500) || '';
                    queryInput.value = q;
                    recentSearch.value = q;
                    loadArtifacts(q.trim());
                    return true;
                }

                app.onHostContextChanged((ctx) => {
                    updateHeroCapabilities();
                    openDeepLink(ctx);
                });

                app.onToolResult(({ structuredContent, isError }) => {
                    updateHeroCapabilities();
                    const name = structuredContent?.organization_name;
                    if (isError || !name) {
                        if (!connected) statusEl.textContent = 'The library could not be opened. Search to try again, or ask to search in the conversation.';
                        return;
                    }
                    workspaceEl.textContent = name;
                    connected = true;
                    loadOfficialTemplates();
                    loadCollections();
                    if (!openDeepLink(app.getHostContext()) && !resultsEl.children.length && !submitButton.disabled) {
                        loadArtifacts(recentSearch.value.trim());
                    }
                });

                composerType.addEventListener('click', () => {
                    typeIndex = (typeIndex + 1) % ARTIFACT_TYPES.length;
                    composerType.textContent = `${ARTIFACT_TYPES[typeIndex].label} ▾`;
                });

                function submitComposer() {
                    const term = queryInput.value.trim();
                    if (canSendMessage()) {
                        if (!term) {
                            queryInput.focus();
                            return;
                        }
                        const selected = ARTIFACT_TYPES[typeIndex];
                        sendStarterPrompt(`${selected.prompt}${term}. Publish it to our Artfct library.`, selected.label);
                        queryInput.value = '';
                        return;
                    }
                    recentSearch.value = term;
                    if (!submitButton.disabled) {
                        loadArtifacts(term);
                        recentSection.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    }
                }

                submitButton.addEventListener('click', submitComposer);
                queryInput.addEventListener('keydown', (event) => {
                    if (event.key === 'Enter' && !event.isComposing) {
                        event.preventDefault();
                        submitComposer();
                    }
                });

                document.querySelectorAll('[data-hero-chip]').forEach((chip) => {
                    chip.addEventListener('click', () => {
                        const term = chip.dataset.heroChip || '';
                        queryInput.value = term;
                        if (!canSendMessage()) {
                            recentSearch.value = term;
                            loadArtifacts(term);
                            recentSection.scrollIntoView({ behavior: 'smooth', block: 'start' });
                        } else {
                            queryInput.focus();
                        }
                    });
                });

                document.querySelectorAll('[data-tpl-cat]').forEach((btn) => {
                    btn.addEventListener('click', () => {
                        activeTemplateCategory = btn.dataset.tplCat || 'all';
                        document.querySelectorAll('[data-tpl-cat]').forEach((b) => {
                            b.classList.toggle('active', b === btn);
                        });
                        applyTemplateCategoryFilter();
                    });
                });

                document.querySelectorAll('[data-starter-prompt]').forEach((btn) => {
                    btn.addEventListener('click', () => {
                        const prompt = btn.dataset.starterPrompt || '';
                        const label = btn.dataset.starterLabel || 'Template';
                        sendStarterPrompt(prompt, label);
                    });
                });

                document.querySelectorAll('[data-blank-label]').forEach((btn) => {
                    btn.addEventListener('click', () => {
                        const label = btn.dataset.blankLabel || 'Web page';
                        const idx = ARTIFACT_TYPES.findIndex((t) => t.label === label);
                        if (idx !== -1) {
                            typeIndex = idx;
                            composerType.textContent = `${ARTIFACT_TYPES[idx].label} ▾`;
                        }
                        if (canSendMessage()) {
                            queryInput.value = ARTIFACT_TYPES[typeIndex].prompt;
                            queryInput.focus();
                            queryInput.scrollIntoView({ behavior: 'smooth', block: 'center' });
                        } else {
                            setBanner(`Open Artfct Library from a chat side pane to start a blank ${label.toLowerCase()}.`);
                        }
                    });
                });

                recentSearch.addEventListener('keydown', (event) => {
                    if (event.key === 'Enter' && !event.isComposing) {
                        event.preventDefault();
                        if (!submitButton.disabled) loadArtifacts(recentSearch.value.trim());
                    }
                });

                recentSearch.addEventListener('search', () => {
                    if (!recentSearch.value.trim() && !submitButton.disabled) {
                        loadArtifacts('');
                    }
                });

                document.querySelectorAll('[data-view-mode]').forEach((btn) => {
                    btn.addEventListener('click', () => {
                        viewMode = btn.dataset.viewMode || 'rows';
                        resultsEl.classList.toggle('grid-view', viewMode === 'grid');
                        document.querySelectorAll('[data-view-mode]').forEach((b) => {
                            b.classList.toggle('active', b === btn);
                        });
                    });
                });

                updateHeroCapabilities();
            });
        </script>
    </x-slot:head>

    <div class="portal">
        <header class="portal-header">
            <div class="portal-brand">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1024 1024" aria-hidden="true"><defs><clipPath id="artfct-r"><rect width="1024" height="1024" rx="192"/></clipPath></defs><g clip-path="url(#artfct-r)"><rect width="1024" height="1024" fill="#701A24"/><path d="M37.50,1012.02 L37.50,1000.05 L39.12,999.78 C40.02,999.64 43.23,999.17 46.25,998.75 C89.29,992.76 114.53,977.87 135.20,946.25 C145.83,930.00 153.84,911.84 169.74,868.00 C172.28,860.99 181.62,835.34 190.49,811.00 C199.36,786.66 208.37,761.91 210.52,756.00 C213.99,746.45 225.26,715.63 232.10,697.00 C233.46,693.29 235.55,687.55 236.74,684.25 C237.93,680.95 241.08,672.29 243.75,665.00 C246.41,657.71 249.90,648.15 251.50,643.75 C253.10,639.35 259.62,621.58 265.99,604.25 C272.37,586.92 280.17,565.66 283.34,557.00 C286.51,548.34 290.30,537.99 291.76,534.00 C294.96,525.25 301.85,506.50 307.74,490.50 C310.12,484.04 315.45,469.52 319.58,458.25 C333.28,420.84 336.41,412.30 338.65,406.25 C339.87,402.95 344.41,390.57 348.73,378.75 C353.06,366.93 357.69,354.30 359.03,350.69 C360.36,347.09 364.52,335.73 368.27,325.44 C382.59,286.24 384.90,279.92 398.64,242.50 C402.63,231.64 409.64,212.51 414.22,200.00 C418.80,187.49 422.90,176.35 423.33,175.25 C423.76,174.15 425.30,169.99 426.74,166.00 C429.72,157.78 439.27,131.72 444.24,118.25 C446.06,113.30 449.33,104.41 451.49,98.50 C453.65,92.59 457.81,81.22 460.74,73.25 C463.68,65.28 467.33,55.26 468.85,51.00 C470.38,46.74 471.86,42.97 472.13,42.62 C472.51,42.14 479.54,42.00 504.23,42.00 L535.85,42.00 L537.99,47.63 C539.17,50.72 543.23,61.12 547.02,70.75 C559.72,103.06 588.09,175.10 594.37,191.00 C606.12,220.76 620.12,256.26 623.35,264.50 C625.13,269.04 629.28,279.61 632.59,288.00 C635.89,296.39 642.75,313.82 647.84,326.75 C660.09,357.91 670.20,383.54 683.03,416.00 C688.84,430.71 695.06,446.46 696.84,451.00 C698.63,455.54 704.10,469.38 709.00,481.75 C713.90,494.12 721.32,512.91 725.48,523.50 C729.65,534.09 735.49,548.94 738.48,556.50 C741.46,564.06 747.32,578.91 751.50,589.50 C755.68,600.09 762.43,617.19 766.52,627.50 C770.60,637.81 777.13,654.35 781.02,664.25 C784.91,674.15 795.36,700.48 804.22,722.75 C813.09,745.02 824.46,773.60 829.48,786.25 C882.23,919.10 885.63,926.82 902.37,951.80 C922.55,981.93 947.89,997.30 980.62,999.27 L986.50,999.62 L986.50,1011.81 L986.50,1024.00 L820.31,1024.00 L654.13,1024.00 L653.81,1022.44 C653.19,1019.34 653.46,1000.66 654.12,1000.12 C654.47,999.84 657.56,999.46 661.00,999.27 C704.11,996.93 723.71,990.73 730.00,977.42 C736.99,962.63 728.53,927.50 701.10,857.50 C698.35,850.49 692.34,835.19 687.75,823.50 C683.16,811.81 678.10,798.88 676.50,794.75 C674.91,790.62 672.37,784.10 670.85,780.25 C669.33,776.40 663.55,761.55 658.00,747.25 C644.98,713.66 644.07,711.37 643.59,710.62 C643.27,710.12 608.66,710.02 472.22,710.12 L301.25,710.25 L299.17,716.25 C282.87,763.20 263.46,819.75 255.76,842.75 C250.43,858.65 243.16,883.61 239.73,897.71 C232.45,927.71 231.19,951.97 236.21,965.79 C243.77,986.62 269.42,996.73 321.12,999.29 L327.50,999.60 L327.50,1011.80 L327.50,1024.00 L182.50,1024.00 L37.50,1024.00 L37.50,1012.02 Z M621.75,654.00 C621.92,653.72 620.34,649.05 618.22,643.62 C611.91,627.40 603.79,606.59 598.26,592.50 C595.40,585.21 589.99,571.38 586.23,561.75 C582.48,552.12 578.39,541.66 577.14,538.50 C566.46,511.30 557.73,489.00 554.25,480.00 C551.96,474.09 548.63,465.54 546.85,461.00 C545.07,456.46 540.76,445.44 537.28,436.50 C533.79,427.56 530.05,418.07 528.97,415.40 C527.88,412.74 525.67,407.11 524.05,402.90 C522.43,398.69 516.22,382.76 510.25,367.50 C499.94,341.11 490.13,315.94 480.03,290.00 C464.55,250.19 463.19,246.81 462.61,246.62 C462.34,246.53 461.54,248.09 460.84,250.10 C460.15,252.11 456.95,261.18 453.74,270.25 C450.53,279.32 446.70,290.24 445.24,294.50 C443.78,298.76 440.07,309.45 437.01,318.25 C433.94,327.05 430.22,337.74 428.75,342.00 C427.28,346.26 422.33,360.44 417.75,373.50 C413.17,386.56 407.66,402.31 405.51,408.50 C403.36,414.69 397.62,431.11 392.76,445.00 C387.89,458.89 382.61,474.07 381.01,478.75 C379.42,483.43 377.54,488.82 376.84,490.75 C376.13,492.68 372.75,502.35 369.33,512.25 C365.90,522.15 360.47,537.79 357.25,547.00 C354.04,556.21 350.10,567.58 348.51,572.25 C346.92,576.92 343.47,586.94 340.84,594.50 C326.16,636.79 320.50,653.39 320.50,654.11 C320.50,654.72 621.38,654.60 621.75,654.00 Z" fill="#F7F5F2" fill-rule="evenodd" stroke="#F7F5F2" stroke-width="56" stroke-linejoin="round"/></g></svg>
                <p class="portal-title">Artfct library</p>
                <span id="workspace" class="workspace-tag"></span>
            </div>
        </header>

        <section class="hero" aria-labelledby="hero-title">
            <span class="eyebrow">Shared library</span>
            <h1 id="hero-title">Your team’s <em>shared</em> library.</h1>
            <p id="hero-sub" class="hero-sub">Pull an official template into this workspace or search what your team and AI tools already published.</p>

            <div class="composer-wrap">
                <div id="composer-form" class="composer" role="search">
                    <button id="composer-type" class="composer-type" type="button" hidden>Web page ▾</button>
                    <input id="query" type="search" maxlength="500" placeholder="Search decisions, specs, mockups, and dashboards…">
                    <button id="submit" class="primary" type="button">Search</button>
                </div>
                <div class="quick-chips">
                    <button type="button" class="chip" data-hero-chip="decision">Decisions</button>
                    <button type="button" class="chip" data-hero-chip="mockup">Mockups</button>
                    <button type="button" class="chip" data-hero-chip="dashboard">Dashboards</button>
                    <button type="button" class="chip" data-hero-chip="Brand and voice">Brand and voice</button>
                </div>
            </div>
        </section>

        <p id="action-status" class="action-banner" role="status"></p>

        <section class="section" aria-labelledby="templates-heading">
            <div class="section-head">
                <h2 id="templates-heading">Start from a template <span>— ready for your team.</span></h2>
                <div class="filter-bar" role="group" aria-label="Template categories">
                    <button type="button" class="chip active" data-tpl-cat="all">All categories</button>
                    <button type="button" class="chip" data-tpl-cat="collab">Team collaboration</button>
                    <button type="button" class="chip" data-tpl-cat="docs">Docs and decisions</button>
                    <button type="button" class="chip" data-tpl-cat="visuals">Visuals and specs</button>
                </div>
            </div>

            <div class="template-categories">
                <div id="collab-category" class="template-category" data-cat="collab" hidden>
                    <div class="category-head">
                        <h3>Team collaboration</h3>
                        <span class="category-sub">Official boards pulled directly into your library</span>
                    </div>
                    <div class="collab-grid">
                        <div id="collab-stack" class="collab-stack"></div>
                        <div id="collab-featured"></div>
                    </div>
                </div>

                <div class="template-category" data-cat="docs">
                    <div class="category-head">
                        <h3>Docs and decisions</h3>
                        <span class="category-sub">Durable context posts, briefs, and release records</span>
                    </div>
                    <div class="cat-grid">
                        <article class="visual-card">
                            <div class="visual-art" aria-hidden="true">
                                <div class="mini-sheet tinted">
                                    <div class="mini-top">
                                        <span class="mini-tag accent">Decision</span>
                                        <span class="mini-tag">Current</span>
                                    </div>
                                    <div class="mini-title">Record what we agreed</div>
                                    <div class="mini-rule w-80"></div>
                                </div>
                            </div>
                            <div class="visual-body">
                                <h4>Decision post</h4>
                                <p>Capture what the team decided, trade-offs, and links to superseded notes.</p>
                                <div class="visual-foot">
                                    <span class="visual-kind">Context post</span>
                                    <button type="button" class="small-btn" data-starter-label="Decision post" data-starter-prompt="Help me write and publish a team decision post to Artfct. Ask me for the decision, context, and trade-offs.">Use template</button>
                                </div>
                            </div>
                        </article>

                        <article class="visual-card">
                            <div class="visual-art" aria-hidden="true">
                                <div class="mini-sheet">
                                    <div class="mini-top">
                                        <span class="mini-tag">One-pager</span>
                                    </div>
                                    <div class="mini-title">Proposal brief</div>
                                    <div class="mini-rule w-80"></div>
                                    <div class="mini-rule w-60"></div>
                                </div>
                            </div>
                            <div class="visual-body">
                                <h4>One-pager brief</h4>
                                <p>Editorial memo layout with clear hierarchy for proposals and team updates.</p>
                                <div class="visual-foot">
                                    <span class="visual-kind">Team doc</span>
                                    <button type="button" class="small-btn" data-starter-label="One-pager brief" data-starter-prompt="Help me draft and publish a one-page brief to Artfct. Ask me for the topic, audience, and key recommendation.">Use template</button>
                                </div>
                            </div>
                        </article>

                        <article class="visual-card">
                            <div class="visual-art" aria-hidden="true">
                                <div class="mini-sheet">
                                    <div class="mini-top">
                                        <span class="mini-tag confirm">Shared</span>
                                        <span class="mini-tag">Ledger</span>
                                    </div>
                                    <div class="mini-rule w-80 accent"></div>
                                    <div class="mini-rule w-60"></div>
                                    <div class="mini-rule w-40"></div>
                                </div>
                            </div>
                            <div class="visual-body">
                                <h4>Release ledger</h4>
                                <p>Track shipped changes, user impact, and verification notes in one place.</p>
                                <div class="visual-foot">
                                    <span class="visual-kind">Operations</span>
                                    <button type="button" class="small-btn" data-starter-label="Release ledger" data-starter-prompt="Create and publish a release ledger artifact to Artfct tracking recent changes, impact, and verification status.">Use template</button>
                                </div>
                            </div>
                        </article>
                    </div>
                </div>

                <div class="template-category" data-cat="visuals">
                    <div class="category-head">
                        <h3>Visuals and specs</h3>
                        <span class="category-sub">Decks, interactive handoffs, and metrics views</span>
                    </div>
                    <div class="cat-grid">
                        <article class="visual-card">
                            <div class="visual-art" aria-hidden="true">
                                <div class="mini-sheet">
                                    <div class="mini-top">
                                        <span class="mini-tag accent">Slides</span>
                                        <span class="mini-tag">1 / 10</span>
                                    </div>
                                    <div class="mini-title">Sprint review deck</div>
                                    <div class="mini-rule w-40 accent"></div>
                                </div>
                            </div>
                            <div class="visual-body">
                                <h4>Sprint review deck</h4>
                                <p>Navigable fullscreen HTML presentation ready to share with the team.</p>
                                <div class="visual-foot">
                                    <span class="visual-kind">Presentation</span>
                                    <button type="button" class="small-btn" data-starter-label="Sprint review deck" data-starter-prompt="Build and publish a fullscreen HTML sprint review slide deck to Artfct. Ask me for the highlights and next goals.">Use template</button>
                                </div>
                            </div>
                        </article>

                        <article class="visual-card">
                            <div class="visual-art" aria-hidden="true">
                                <div class="mini-sheet">
                                    <div class="mini-top">
                                        <span class="mini-tag">Handoff</span>
                                    </div>
                                    <div class="mini-swatches">
                                        <div class="mini-swatch" style="background:#701a24;"></div>
                                        <div class="mini-swatch" style="background:#f7f5f2;"></div>
                                        <div class="mini-swatch" style="background:#dedad2;"></div>
                                        <div class="mini-swatch" style="background:#262624;"></div>
                                    </div>
                                    <div class="mini-rule w-80"></div>
                                </div>
                            </div>
                            <div class="visual-body">
                                <h4>Design handoff</h4>
                                <p>Interactive UI mockup with tokens, states, and implementation notes.</p>
                                <div class="visual-foot">
                                    <span class="visual-kind">Mockup</span>
                                    <button type="button" class="small-btn" data-starter-label="Design handoff" data-starter-prompt="Create an interactive design handoff mockup with states and notes, and publish it to Artfct.">Use template</button>
                                </div>
                            </div>
                        </article>

                        <article class="visual-card">
                            <div class="visual-art" aria-hidden="true">
                                <div class="mini-sheet">
                                    <div class="mini-top">
                                        <span class="mini-tag">Metrics</span>
                                    </div>
                                    <div class="mini-bars">
                                        <div class="mini-bar" style="height:36%;"></div>
                                        <div class="mini-bar" style="height:56%;"></div>
                                        <div class="mini-bar" style="height:48%;"></div>
                                        <div class="mini-bar accent" style="height:82%;"></div>
                                        <div class="mini-bar accent" style="height:96%;"></div>
                                    </div>
                                </div>
                            </div>
                            <div class="visual-body">
                                <h4>Metrics dashboard</h4>
                                <p>Summary cards, comparison charts, and filterable breakdowns.</p>
                                <div class="visual-foot">
                                    <span class="visual-kind">Dashboard</span>
                                    <button type="button" class="small-btn" data-starter-label="Metrics dashboard" data-starter-prompt="Build and publish a clean metrics dashboard to Artfct. Ask me for the data or metrics to chart.">Use template</button>
                                </div>
                            </div>
                        </article>
                    </div>
                </div>
            </div>
        </section>

        <section class="section" aria-labelledby="blank-heading">
            <div class="section-head">
                <h2 id="blank-heading">Start from blank <span>— choose a format.</span></h2>
            </div>
            <div class="blank-frame">
                <button type="button" class="blank-item" data-blank-label="Mockup">
                    <span class="blank-well" aria-hidden="true">M</span>
                    <div>
                        <strong>Mockup</strong>
                        <span>Interactive UI prototype</span>
                    </div>
                </button>
                <button type="button" class="blank-item" data-blank-label="Web page">
                    <span class="blank-well" aria-hidden="true">W</span>
                    <div>
                        <strong>Web page</strong>
                        <span>Self-contained HTML</span>
                    </div>
                </button>
                <button type="button" class="blank-item" data-blank-label="Team doc">
                    <span class="blank-well" aria-hidden="true">Aa</span>
                    <div>
                        <strong>Team doc</strong>
                        <span>Memo or one-pager</span>
                    </div>
                </button>
                <button type="button" class="blank-item" data-blank-label="Presentation">
                    <span class="blank-well" aria-hidden="true">S</span>
                    <div>
                        <strong>Presentation</strong>
                        <span>Fullscreen slide deck</span>
                    </div>
                </button>
                <button type="button" class="blank-item" data-blank-label="Dashboard">
                    <span class="blank-well" aria-hidden="true">D</span>
                    <div>
                        <strong>Dashboard</strong>
                        <span>Charts and metrics</span>
                    </div>
                </button>
            </div>
        </section>

        <section id="recent-section" class="section" aria-labelledby="recent-heading">
            <div class="section-head">
                <h2 id="recent-heading">Recent <span>— in this workspace.</span></h2>
                <div class="recent-tools">
                    <div id="collections-bar" class="filter-bar" role="group" aria-label="Filter by collection"></div>
                    <input id="recent-search" class="recent-search" type="search" maxlength="500" placeholder="Filter recent…">
                    <div class="view-toggle" role="group" aria-label="Layout">
                        <button type="button" class="active" data-view-mode="rows">Rows</button>
                        <button type="button" data-view-mode="grid">Grid</button>
                    </div>
                </div>
            </div>

            <div class="status-line">
                <p id="status" class="meta" role="status"></p>
            </div>
            <ul id="results" class="recent-list"></ul>
        </section>
    </div>
</x-mcp::app>
