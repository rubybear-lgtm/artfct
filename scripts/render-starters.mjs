#!/usr/bin/env node
/**
 * Renders every starter template the way the viewer frames it (cross-origin
 * frame, artifact CSP, real fonts and runtime, mock database) and fails on
 * layout, theme, font or console problems.
 *
 *   node scripts/render-starters.mjs [--engine=chromium|webkit|firefox] [--shots=<dir>]
 *
 * Known: WebKit reports a truncated frame-origin page error for the deck (also
 * on the deck as it was before this script existed), so it is ignored.
 *
 * Exemptions: print layouts keep Letter/A4 geometry; a deck in a landscape
 * frame is a fixed 1920x1080 stage scaled to fit.
 */
import { mkdirSync, readFileSync } from 'node:fs';
import { createServer } from 'node:http';
import * as playwright from 'playwright';

const args = Object.fromEntries(
    process.argv.slice(2).map((a) => a.replace(/^--/, '').split('=')),
);
const engine = args.engine ?? 'chromium';
const shots = args.shots;
const KEYS = [
    'dashboard',
    'doc-starter',
    'deck-starter',
    'post-starter',
    'announcements',
    'team-wiki',
    'kanban',
    'handoffs',
];
const WIDTHS = [360, 720, 1200];
const THEMES = ['light', 'dark'];
const STATES = ['blank', 'loading', 'error', 'readonly', 'nodb'];

const rust = readFileSync('backend-core/src/viewer_runtime.rs', 'utf8');
const runtimeBody = rust.match(
    /const RUNTIME_BODY: &str = r#"([\s\S]*?)"#;/,
)[1];
const fontsRust = readFileSync('backend-core/src/fonts.rs', 'utf8');
const fontCss = (name) => {
    const block = fontsRust.match(
        new RegExp(`const ${name}: &str = concat!\\(([\\s\\S]*?)\\n\\);`),
    )[1];

    return [...block.matchAll(/"((?:[^"\\]|\\.)*)",/g)]
        .map((m) => JSON.parse(`"${m[1]}"`))
        .join('');
};
const FONT_SHEETS = {
    'newsreader.css': 'NEWSREADER_CSS',
    'instrument-sans.css': 'INSTRUMENT_SANS_CSS',
    'manrope.css': 'MANROPE_CSS',
    'jetbrains-mono.css': 'JETBRAINS_MONO_CSS',
};
const TYPES = {
    html: 'text/html',
    css: 'text/css',
    js: 'text/javascript',
    json: 'application/json',
    woff2: 'font/woff2',
};

const LONG =
    'Consolidate the regional checkout latency workstream ownership before the quarterly review';
const LONG_RANKED_LABEL = 'W'.repeat(120) + ' — Longest workstream';

function rows(key, collection) {
    const manifest = JSON.parse(
        readFileSync(`resources/templates/${key}/template.json`, 'utf8'),
    );
    let seed = manifest.db?.seed ?? [];

    if (key === 'handoffs') {
        seed = [
            {
                collection: 'handoffs',
                doc_id: 'handoff-review-checkout-latency-1',
                body: {
                    state: 'open',
                    kind: 'review',
                    routing_key: 'platform',
                    assignee: 'cursor',
                    summary: LONG,
                    target_artifact_id: 'y0qwyqfntnayc',
                    target_version: 3,
                },
            },
        ];
    }

    return seed
        .filter((r) => r.collection === collection)
        .map((r) => ({
            id: r.doc_id,
            doc_id: r.doc_id,
            collection,
            data: r.body,
            body: r.body,
            version: 1,
            updated_at: '2027-01-01T00:00:00Z',
            updated_by: 'artfct',
        }));
}

let appOrigin = '';
let mode = 'ok';

const artifact = createServer((req, res) => {
    const url = new URL(req.url, 'http://x');
    const send = (status, type, body) => {
        res.writeHead(status, {
            'Content-Type': `${type}; charset=utf-8`,
            'Content-Security-Policy': `default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; frame-ancestors ${appOrigin}; base-uri 'none'; form-action 'none';`,
        });
        res.end(body);
    };
    const json = (status, data) =>
        send(status, 'application/json', JSON.stringify(data));
    const path = url.pathname;

    if (path === '/__artfct/runtime.js') {
        return send(
            200,
            'text/javascript',
            `var ARTFCT_APP_ORIGIN = ${JSON.stringify(appOrigin)};\n${runtimeBody}`,
        );
    }

    if (path.startsWith('/__artfct/fonts/')) {
        const file = path.split('/').pop();

        if (FONT_SHEETS[file]) {
            return send(200, 'text/css', fontCss(FONT_SHEETS[file]));
        }

        return send(
            200,
            'font/woff2',
            readFileSync(`backend-core/assets/fonts/${file}`),
        );
    }

    if (path.startsWith('/__artfct/db/')) {
        if (mode === 'loading') {
            return;
        }

        if (mode === 'nodb') {
            return json(404, { error: { code: 'not_found' } });
        }

        if (mode === 'error') {
            return json(500, { error: { code: 'internal' } });
        }

        if (path === '/__artfct/db/session') {
            return json(200, {
                token: 't',
                expires_at: '2999-01-01T00:00:00Z',
                role: mode === 'readonly' ? 'reader' : 'writer',
                sharing: 'team',
                is_owner: mode !== 'readonly',
            });
        }

        const key = /\/t\/([a-z-]+)\//.exec(req.headers.referer ?? '')?.[1];
        const [collection, id] = path.slice('/__artfct/db/'.length).split('/');
        const found = mode === 'blank' ? [] : rows(key, collection);

        if (id) {
            return found.find((r) => r.id === id)
                ? json(
                      200,
                      found.find((r) => r.id === id),
                  )
                : json(404, { error: { code: 'not_found' } });
        }

        return json(200, {
            documents: found,
            docs: found,
            cursor: null,
            next_cursor: null,
            total: found.length,
        });
    }

    const match = /^\/t\/([a-z-]+)\/([A-Za-z0-9._-]*)$/.exec(path);

    if (!match) {
        return send(404, 'text/plain', 'not found');
    }

    const file = match[2] || 'index.html';

    if (
        mode === 'long-labels' &&
        match[1] === 'dashboard' &&
        file === 'data.json'
    ) {
        const data = JSON.parse(
            readFileSync(
                'resources/templates/dashboard/files/data.json',
                'utf8',
            ),
        );
        data.trend.labels = data.trend.labels.map(
            (_, index) => LONG + ' — Week ' + index,
        );
        data.ranked.items[0].label = LONG_RANKED_LABEL;

        return json(200, data);
    }

    try {
        send(
            200,
            TYPES[file.split('.').pop()] ?? 'text/plain',
            readFileSync(`resources/templates/${match[1]}/files/${file}`),
        );
    } catch {
        send(404, 'text/plain', 'not found');
    }
});

const parent = createServer((req, res) => {
    res.writeHead(200, { 'Content-Type': 'text/html' });
    const src =
        new URL(req.url, 'http://x').searchParams.get('src') ?? 'about:blank';
    res.end(
        `<!doctype html><meta name="color-scheme" content="light dark"><style>body{margin:0}iframe{display:block;border:0;width:100vw;height:100vh}</style><iframe src="${src}" sandbox="allow-scripts allow-same-origin"></iframe>`,
    );
});

const listen = (server) =>
    new Promise((ok) =>
        server.listen(0, '127.0.0.1', () =>
            ok(`http://127.0.0.1:${server.address().port}`),
        ),
    );
const artifactOrigin = await listen(artifact);
appOrigin = await listen(parent);

/** Runs inside the framed template. */
function inspect() {
    const doc = document.documentElement;
    const problems = [];
    const overflow = doc.scrollWidth - doc.clientWidth;

    if (overflow > 0) {
        problems.push(`horizontal overflow ${overflow}px`);
    }

    for (const el of document.querySelectorAll('h1, .eyebrow, .lede, footer')) {
        const box = el.getBoundingClientRect();

        if (
            box.width &&
            box.left + parseFloat(getComputedStyle(el).paddingLeft) < 8
        ) {
            problems.push(
                `no side margin on ${el.tagName.toLowerCase()}.${el.className}`,
            );
        }
    }

    for (const text of document.querySelectorAll('svg text')) {
        const t = text.getBoundingClientRect();
        const s = text.closest('svg').getBoundingClientRect();

        if (t.width && (t.left < s.left - 1 || t.right > s.right + 1)) {
            problems.push(`clipped chart label "${text.textContent}"`);
        }
    }

    for (const mark of document.querySelectorAll('[data-tip]')) {
        if (!mark.getAttribute('aria-label')) {
            problems.push('chart mark without a name');
        }
    }

    const linked = [
        ...document.querySelectorAll('link[href^="/__artfct/fonts/"]'),
    ].map((l) => l.href.split('/').pop().replace('.css', '').replace('-', ' '));
    const loaded = [...document.fonts]
        .filter((f) => f.status === 'loaded')
        .map((f) => f.family.replaceAll('"', '').toLowerCase());

    for (const family of linked) {
        if (!loaded.includes(family)) {
            problems.push(`linked font not loaded: ${family}`);
        }
    }

    const bg = getComputedStyle(document.body)
        .backgroundColor.match(/\d+/g)
        .map(Number);
    const chart = document
        .querySelector('#trend-chart svg')
        ?.getBoundingClientRect();
    const deckText = document.querySelector(
        '.slide[data-deck-active] li, .slide[data-deck-active] p:not(.kicker, .notes)',
    );
    const scale =
        document.querySelector('.deck-stage')?.getBoundingClientRect().width /
        document.querySelector('.deck-stage')?.offsetWidth;

    return {
        problems,
        dark: (bg[0] + bg[1] + bg[2]) / 3 < 128,
        chart: chart
            ? {
                  top: Math.round(chart.top),
                  height: Math.round(chart.height),
                  visible: Math.round(
                      ((Math.min(chart.bottom, innerHeight) - chart.top) /
                          innerHeight) *
                          100,
                  ),
              }
            : null,
        bodyPx: deckText
            ? Math.round(
                  parseFloat(getComputedStyle(deckText).fontSize) * scale * 10,
              ) / 10
            : null,
    };
}

/** Printed pages use dark ink whatever theme the screen was on. */
async function printsDarkInk(page, frame) {
    await page.emulateMedia({ media: 'print' });
    const ink = await frame.evaluate(() =>
        getComputedStyle(document.body).color.match(/\d+/g).map(Number),
    );
    await page.emulateMedia({ media: 'screen' });

    return (ink[0] + ink[1] + ink[2]) / 3 < 128 ? [] : ['prints pale text'];
}

/** The export bridge measures the 1920 stage even while the deck is in reading mode. */
async function exportsTheStage(page, frame, width) {
    const size = await page.evaluate(async (origin) => {
        const target = document.querySelector('iframe').contentWindow;
        const ask = (cmd) =>
            new Promise((ok) => {
                const listener = (e) =>
                    e.data?.id === cmd &&
                    (removeEventListener('message', listener), ok(e.data));
                addEventListener('message', listener);
                target.postMessage(
                    { channel: 'artfct-export', v: 1, id: cmd, cmd },
                    origin,
                );
            });
        await ask('ready');
        const run = (await ask('describe')).result.slides[0].runs.find(
            (r) => r.text === 'Deck title',
        );

        return run.font_size_px;
    }, artifactOrigin);
    const reading = await frame.evaluate(() =>
        document.documentElement.classList.contains('deck-reading'),
    );
    const problems = size === 120 ? [] : [`export measured a ${size}px title`];

    if (reading !== width < 700 && width < 800) {
        problems.push(`reading mode is ${reading} after export`);
    }

    return problems;
}

/** A focused chart mark stays focused when the frame is resized. */
async function keepsChartFocus(page, frame, width) {
    await frame.focus('#trend-chart [data-tip]');
    await page.setViewportSize({ width: width + 80, height: 800 });
    await page.waitForTimeout(200);
    const kept = await frame.evaluate(() =>
        document.activeElement?.matches('#trend-chart [data-tip]'),
    );
    await page.setViewportSize({ width, height: 800 });
    await page.waitForTimeout(200);

    return kept ? [] : ['resize drops chart focus'];
}

const behaviour = {
    dashboard: keepsChartFocus,
    'doc-starter': printsDarkInk,
    'post-starter': printsDarkInk,
    'deck-starter': async (page, frame, width) => [
        ...(await exportsTheStage(page, frame, width)),
        ...(await printsDarkInk(page, frame)),
    ],
};

const browser = await playwright[engine].launch();
let failures = 0;

async function render(key, width, theme, state) {
    mode = state;
    const context = await browser.newContext({
        viewport: { width, height: 800 },
        colorScheme: null,
    });
    const page = await context.newPage();
    const errors = [];
    page.on('console', (m) => {
        // A missing or failing database logs its own HTTP status.
        if (
            m.type() === 'error' &&
            !(
                ['blank', 'error', 'nodb'].includes(state) &&
                m.text().includes('Failed to load resource')
            )
        ) {
            errors.push(m.text());
        }
    });
    page.on('pageerror', (e) => {
        if (
            !(
                engine === 'webkit' &&
                key === 'deck-starter' &&
                /^\/127\.0\.0\.1:\d+'\.$/.test(e.message)
            )
        ) {
            errors.push(e.message);
        }
    });
    await page.goto(
        `${appOrigin}/?src=${encodeURIComponent(`${artifactOrigin}/t/${key}/index.html`)}`,
    );
    const frame = page.frames()[1];
    await frame.waitForLoadState('load');
    await page.waitForTimeout(250);
    // Ask for the theme the system is not on as well as the one it is on.
    await page.evaluate(
        ([t, origin]) =>
            document
                .querySelector('iframe')
                .contentWindow.postMessage(
                    { type: 'artfct:theme', theme: t },
                    origin,
                ),
        [theme, artifactOrigin],
    );
    await frame.evaluate(() => document.fonts.ready);
    await page.waitForTimeout(150);
    const result = await frame.evaluate(inspect);
    const problems = [
        ...result.problems,
        ...errors.map((e) => `console: ${e}`),
    ];

    if (result.dark !== (theme === 'dark')) {
        problems.push(`theme toggle ignored (${theme})`);
    }

    if (state === 'ok' && result.chart && result.chart.visible < 30) {
        problems.push(`chart only ${result.chart.visible}% of first screen`);
    }

    if (
        state === 'ok' &&
        result.bodyPx !== null &&
        width < 600 &&
        result.bodyPx < 14
    ) {
        problems.push(`deck text ${result.bodyPx}px`);
    }

    const label = `${engine} ${key} ${width} ${theme} ${state}`;

    if (state === 'ok') {
        problems.push(...((await behaviour[key]?.(page, frame, width)) ?? []));
    }

    if (state === 'long-labels') {
        const labelProblems = await frame.evaluate(
            ([trendLabel, rankedLabel]) => {
                const issues = [];

                for (const [kind, label] of [
                    ['trend', trendLabel],
                    ['ranked', rankedLabel],
                ]) {
                    const host = document.getElementById(kind + '-chart');
                    const text = [...host.querySelectorAll('text')].find(
                        (el) => el.getAttribute('aria-label') === label,
                    );

                    if (!text || !text.textContent.endsWith('…')) {
                        issues.push(kind + ' long label was not fitted');
                    }

                    if (
                        !document
                            .getElementById(kind + '-table')
                            .textContent.includes(label)
                    ) {
                        issues.push(kind + ' table lost the full label');
                    }

                    const mark = [...host.querySelectorAll('[data-tip]')].find(
                        (el) => el.getAttribute('aria-label')?.includes(label),
                    );

                    if (!mark) {
                        issues.push(kind + ' chart lost the full mark label');
                    }
                }

                return issues;
            },
            [LONG + ' — Week 0', LONG_RANKED_LABEL],
        );
        problems.push(...labelProblems);
    }

    if (shots) {
        await page.screenshot({
            path: `${shots}/${engine}-${key}-${width}-${theme}-${state}.png`,
        });
    }

    const measured = [
        result.chart &&
            `chart top=${result.chart.top} h=${result.chart.height} visible=${result.chart.visible}%`,
        result.bodyPx !== null && `deck text=${result.bodyPx}px`,
    ]
        .filter(Boolean)
        .join(' ');
    console.log(
        `${problems.length ? 'FAIL' : 'ok  '} ${label} ${measured} ${[...new Set(problems)].join('; ')}`,
    );
    failures += problems.length ? 1 : 0;
    await context.close();
}

if (shots) {
    mkdirSync(shots, { recursive: true });
}

let count = 0;

for (const key of KEYS) {
    for (const width of WIDTHS) {
        for (const theme of THEMES) {
            await render(key, width, theme, 'ok');
            count++;
        }
    }
}

for (const key of [
    'dashboard',
    'kanban',
    'announcements',
    'team-wiki',
    'handoffs',
    'post-starter',
]) {
    for (const state of STATES) {
        await render(key, 360, 'light', state);
        count++;
    }
}

// Long user-supplied labels must fit even in a container below 300px,
// and truncation must preserve full text through marks and table twins.
for (const width of [260, 360]) {
    for (const theme of THEMES) {
        await render('dashboard', width, theme, 'long-labels');
        count++;
    }
}

await browser.close();
artifact.closeAllConnections();
artifact.close();
parent.close();
console.log(`${count} renders, ${failures} failing`);
process.exit(failures ? 1 : 0);
