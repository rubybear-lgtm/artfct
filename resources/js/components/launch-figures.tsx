import React, { useCallback, useState, useSyncExternalStore } from 'react';

const MOTION_QUERY = '(prefers-reduced-motion: reduce)';

function motionSnapshot(): boolean {
    if (typeof window === 'undefined') {
        return false;
    }

    return window.matchMedia(MOTION_QUERY).matches;
}

function serverMotionSnapshot(): boolean {
    return false;
}

function useFigureMotion() {
    const subscribe = useCallback((notify: () => void) => {
        if (typeof window === 'undefined') {
            return () => {};
        }

        const media = window.matchMedia(MOTION_QUERY);
        media.addEventListener('change', notify);

        return () => media.removeEventListener('change', notify);
    }, []);

    const reduced = useSyncExternalStore(
        subscribe,
        motionSnapshot,
        serverMotionSnapshot,
    );

    const [isPaused, setIsPaused] = useState(false);

    const togglePause = useCallback(() => {
        setIsPaused((prev) => !prev);
    }, []);

    return {
        reduced,
        isPaused: reduced || isPaused,
        togglePause,
        pausedByControl: isPaused,
    };
}

const HANDOFF_AGENTS = [
    {
        id: 'antigravity',
        name: 'Antigravity',
        sub: '12 live checks · changelog',
        artifact: 'Release Changelog',
        version: 'v23',
        animClass: 'launch-row-glow-1',
    },
    {
        id: 'codex',
        name: 'Codex',
        sub: 'Light & dark UI captures',
        artifact: 'MCP UI Screenshots',
        version: 'v4',
        animClass: 'launch-row-glow-2',
    },
    {
        id: 'claude',
        name: 'Claude',
        sub: '3 clickable consent layouts',
        artifact: 'Consent directions',
        version: 'v3',
        animClass: 'launch-row-glow-3',
    },
    {
        id: 'grokbot',
        name: 'Our GrokBot',
        sub: 'Release record & spec',
        artifact: 'Plugin release record',
        version: 'v1',
        animClass: 'launch-row-glow-4',
    },
] as const;

export function PluginHandoffFigure() {
    const { reduced, isPaused, togglePause, pausedByControl } =
        useFigureMotion();
    const [selectedAgent, setSelectedAgent] = useState<string | null>(null);

    return (
        <figure
            aria-labelledby="fig-handoff-cap"
            className="my-9 rounded-xl border border-border bg-paper p-5 text-[15px] leading-relaxed text-foreground shadow-sm sm:p-6"
        >
            <p className="mb-4 text-xs font-semibold tracking-wider text-muted-foreground uppercase">
                Real workflow · four agents shipping one release through Artfct
            </p>

            <div className="grid grid-cols-1 items-stretch gap-2.5 lg:grid-cols-[1fr_26px_1.25fr_26px_0.92fr]">
                <div
                    className="flex flex-col gap-2"
                    role="group"
                    aria-label="Publishing agents"
                >
                    {HANDOFF_AGENTS.map((agent) => {
                        const active = selectedAgent === agent.id;

                        return (
                            <button
                                key={agent.id}
                                type="button"
                                onClick={() =>
                                    setSelectedAgent((prev) =>
                                        prev === agent.id ? null : agent.id,
                                    )
                                }
                                className={`cursor-pointer rounded-lg border p-2.5 text-left transition-colors ${
                                    active
                                        ? 'border-primary bg-primary/10'
                                        : 'border-border bg-muted/40 hover:border-primary/60'
                                }`}
                            >
                                <div className="flex items-center gap-2 text-xs font-bold text-foreground">
                                    <span className="h-2 w-2 shrink-0 rounded-xs bg-primary/80" />
                                    {agent.name}
                                </div>
                                <div className="mt-0.5 text-[11px] text-muted-foreground">
                                    {agent.sub}
                                </div>
                            </button>
                        );
                    })}
                </div>

                {/* Lane In */}
                <div
                    className="relative flex h-6 items-center justify-center lg:h-auto"
                    aria-hidden="true"
                >
                    <span className="absolute top-1/2 right-0 left-0 border-t border-border" />
                    {!reduced && (
                        <span
                            className="figure-travel-in-dot absolute top-[calc(50%-4px)] left-0 h-2 w-2 rounded-xs bg-primary"
                            style={{
                                animationPlayState: isPaused
                                    ? 'paused'
                                    : 'running',
                            }}
                        />
                    )}
                </div>

                {/* Artfct team library */}
                <div className="flex flex-col justify-start rounded-lg border border-border bg-paper p-3 shadow-2xs">
                    <div className="mb-2.5 flex items-baseline justify-between gap-2 text-xs text-muted-foreground">
                        <b className="font-serif text-base font-medium text-foreground">
                            Artfct team library
                        </b>
                        <span>artfct.dev</span>
                    </div>
                    <div className="space-y-1.5">
                        {HANDOFF_AGENTS.map((agent) => {
                            const isSelected = selectedAgent === agent.id;

                            return (
                                <div
                                    key={agent.id}
                                    className={`flex items-center justify-between gap-2 rounded border-l-2 px-2 py-1.5 text-xs transition-colors ${
                                        selectedAgent
                                            ? isSelected
                                                ? 'border-l-primary bg-primary/10'
                                                : 'border-l-transparent bg-muted/40'
                                            : `border-l-transparent bg-muted/40 ${agent.animClass}`
                                    }`}
                                    style={{
                                        animationPlayState: isPaused
                                            ? 'paused'
                                            : 'running',
                                    }}
                                >
                                    <span className="truncate font-semibold text-foreground">
                                        {agent.artifact}
                                    </span>
                                    <span className="flex shrink-0 items-center gap-1">
                                        <span className="rounded bg-muted px-1.5 py-0.5 text-[10.5px] font-semibold text-muted-foreground">
                                            {agent.version}
                                        </span>
                                        <span className="rounded bg-[var(--success)]/12 px-1.5 py-0.5 text-[10.5px] font-semibold text-[var(--success)]">
                                            Shared
                                        </span>
                                    </span>
                                </div>
                            );
                        })}
                    </div>
                </div>

                {/* Lane Out */}
                <div
                    className="relative flex h-6 items-center justify-center lg:h-auto"
                    aria-hidden="true"
                >
                    <span className="absolute top-1/2 right-0 left-0 border-t border-border" />
                    {!reduced && (
                        <span
                            className="figure-travel-out-dot absolute top-[calc(50%-4px)] right-0 h-2 w-2 rounded-xs bg-primary"
                            style={{
                                animationPlayState: isPaused
                                    ? 'paused'
                                    : 'running',
                            }}
                        />
                    )}
                </div>

                {/* Reader */}
                <div className="flex flex-col justify-between gap-2.5 rounded-lg border border-border bg-muted/40 p-3">
                    <div>
                        <div className="text-xs font-bold text-foreground">
                            Fresh session
                        </div>
                        <div className="mt-0.5 text-[11px] text-muted-foreground">
                            Days later, blank slate
                        </div>
                    </div>
                    <div
                        className="figure-search rounded border border-border bg-paper px-2 py-1.5 text-[11.5px] text-foreground"
                        style={{
                            animationPlayState: isPaused ? 'paused' : 'running',
                        }}
                    >
                        plugin v1.5.0 release
                        <span className="figure-caret ml-0.5 inline-block h-2.5 w-0.5 bg-primary align-middle" />
                    </div>
                    <div className="rounded border border-border bg-paper p-2 text-[11.5px] leading-snug text-muted-foreground">
                        Writes launch post straight from primary versioned
                        records.
                        <span
                            className="figure-source-chip mt-1.5 inline-flex items-center rounded bg-muted px-1.5 py-0.5 text-[10.5px] font-semibold text-foreground"
                            style={{
                                animationPlayState: isPaused
                                    ? 'paused'
                                    : 'running',
                            }}
                        >
                            Cited: 4 team artifacts
                        </span>
                    </div>
                </div>
            </div>

            <figcaption
                id="fig-handoff-cap"
                className="mt-5 flex flex-wrap items-center justify-between gap-3 border-t border-border pt-3 text-xs text-muted-foreground"
            >
                <span>
                    Each agent publishes versioned work to one workspace. Click
                    an agent to trace its artifact.
                </span>
                {!reduced && (
                    <button
                        type="button"
                        onClick={togglePause}
                        className="cursor-pointer rounded border border-border bg-muted/30 px-3 py-1 font-semibold text-foreground transition hover:border-muted-foreground"
                    >
                        {pausedByControl ? 'Play' : 'Pause'}
                    </button>
                )}
            </figcaption>
        </figure>
    );
}

const MCP_ROWS = [
    {
        id: 'consent',
        title: 'Consent screen directions',
        meta: 'v3 · Mockup · Latest',
        ver: 'v3 · Latest',
        desc: 'Three horizontal OAuth layouts (Summary and access, Three columns, Handshake) with interactive mockups.',
        brief: 'Reconciled 3 versions and 2 comments. Team chose the Summary and access layout for v1.5.0.',
        cite: 'Source: Consent screen directions (v3)',
    },
    {
        id: 'screenshots',
        title: 'MCP UI Screenshots',
        meta: 'v4 · Report · Light & dark',
        ver: 'v4 · Latest',
        desc: 'Before-and-after Chromium captures across light and dark layouts for the hosted library and card widgets.',
        brief: 'Latest capture set confirms contrast and hairline alignment in both light and dark views.',
        cite: 'Source: MCP UI Screenshots (v4)',
    },
    {
        id: 'wireframes',
        title: 'Early sign-in wireframes',
        meta: 'v1 · Superseded',
        ver: 'v1 · Superseded',
        desc: 'Initial vertical sign-in sketch from earlier sprint, replaced by Consent screen directions v3.',
        brief: 'Flagged as superseded by Consent screen directions v3; do not quote these copy drafts.',
        cite: 'Superseded by v3 (decided Dec 2026)',
    },
] as const;

export function PluginMcpLibrarianFigure() {
    const { reduced, isPaused, togglePause, pausedByControl } =
        useFigureMotion();
    const [activeId, setActiveId] = useState<string>('consent');
    const active = MCP_ROWS.find((row) => row.id === activeId) ?? MCP_ROWS[0];

    return (
        <figure
            aria-labelledby="fig-mcp-cap"
            className="my-9 rounded-xl border border-border bg-paper p-5 text-[15px] leading-relaxed text-foreground shadow-sm sm:p-6"
        >
            <p className="mb-4 text-xs font-semibold tracking-wider text-muted-foreground uppercase">
                Interactive preview · server-provided MCP Apps views &amp; the
                Artfct Librarian
            </p>

            <div className="grid grid-cols-1 gap-3.5 sm:grid-cols-[1.08fr_1fr]">
                {/* Library panel */}
                <div className="flex flex-col gap-2.5 rounded-lg border border-border bg-muted/40 p-3.5">
                    <div className="flex items-center justify-between gap-2 border-b border-border pb-2">
                        <span className="font-mono text-[11px] font-semibold text-primary">
                            ui://artfct/library
                        </span>
                        <span className="rounded bg-muted px-1.5 py-0.5 text-[10.5px] font-semibold text-muted-foreground">
                            Team workspace
                        </span>
                    </div>
                    <div className="flex items-center gap-2 rounded-lg border border-primary bg-paper px-2.5 py-1.5 text-xs shadow-[0_0_0_3px_var(--accent-tint)]">
                        <svg
                            viewBox="0 0 16 16"
                            className="h-3.5 w-3.5 shrink-0 stroke-muted-foreground"
                            fill="none"
                            strokeWidth="1.8"
                            aria-hidden="true"
                        >
                            <circle cx="7" cy="7" r="4.5" />
                            <path d="m10.5 10.5 3 3" />
                        </svg>
                        <span>
                            onboarding consent layout
                            <span
                                className="figure-caret ml-0.5 inline-block h-3 w-0.5 bg-primary align-middle"
                                style={{
                                    animationPlayState: isPaused
                                        ? 'paused'
                                        : 'running',
                                }}
                            />
                        </span>
                    </div>
                    <div
                        className="flex flex-col gap-1.5"
                        role="listbox"
                        aria-label="Sample library artifacts"
                    >
                        {MCP_ROWS.map((row) => {
                            const selected = row.id === active.id;

                            return (
                                <button
                                    key={row.id}
                                    type="button"
                                    onClick={() => setActiveId(row.id)}
                                    className={`flex w-full cursor-pointer items-start gap-2.5 rounded-md border-l-2 p-2 text-left transition-colors ${
                                        selected
                                            ? 'border-l-primary bg-primary/10'
                                            : 'border-l-transparent bg-paper hover:bg-muted/60'
                                    }`}
                                >
                                    <span className="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded bg-muted text-foreground">
                                        <svg
                                            viewBox="0 0 16 16"
                                            className="h-3.5 w-3.5 stroke-current"
                                            fill="none"
                                            strokeWidth="1.6"
                                            aria-hidden="true"
                                        >
                                            <path d="M4 2.5h5.5l2.5 2.5v8.5H4z" />
                                        </svg>
                                    </span>
                                    <span className="min-w-0">
                                        <span className="block text-xs font-semibold text-foreground">
                                            {row.title}
                                        </span>
                                        <span className="block text-[11px] text-muted-foreground">
                                            {row.meta}
                                        </span>
                                    </span>
                                </button>
                            );
                        })}
                    </div>
                </div>

                {/* Card + Librarian */}
                <div className="flex flex-col gap-2.5 rounded-lg border border-border bg-muted/40 p-3.5">
                    <div className="flex items-center justify-between gap-2 border-b border-border pb-2">
                        <span className="font-mono text-[11px] font-semibold text-primary">
                            ui://artfct/artifact-card
                        </span>
                        <span className="rounded bg-[var(--success)]/12 px-1.5 py-0.5 text-[10.5px] font-semibold text-[var(--success)]">
                            Shared
                        </span>
                    </div>
                    <div className="rounded-lg border border-border bg-paper p-3">
                        <div className="font-serif text-base font-medium text-foreground">
                            {active.title}
                        </div>
                        <div className="mt-1 text-xs leading-relaxed text-muted-foreground">
                            {active.desc}
                        </div>
                        <div className="mt-2.5 flex items-center justify-between gap-2 text-[11.5px]">
                            <span className="rounded bg-primary/10 px-1.5 py-0.5 font-semibold text-primary">
                                {active.ver}
                            </span>
                            <span className="font-semibold text-primary">
                                Open full page ↗
                            </span>
                        </div>
                    </div>
                    <div className="mt-auto rounded-lg border border-l-2 border-border border-l-primary bg-paper p-3">
                        <div className="text-[10.5px] font-bold tracking-wider text-primary uppercase">
                            Artfct Librarian · Read-only brief
                        </div>
                        <div className="mt-1 text-xs leading-relaxed text-muted-foreground">
                            {active.brief}
                        </div>
                        <span
                            className="figure-source-chip mt-2 inline-flex items-center rounded bg-muted px-1.5 py-0.5 text-[10.5px] font-semibold text-foreground"
                            style={{
                                animationPlayState: isPaused
                                    ? 'paused'
                                    : 'running',
                            }}
                        >
                            {active.cite}
                        </span>
                    </div>
                </div>
            </div>

            <figcaption
                id="fig-mcp-cap"
                className="mt-5 flex flex-wrap items-center justify-between gap-3 border-t border-border pt-3 text-xs text-muted-foreground"
            >
                <span>
                    Illustrative mockup of server-provided MCP Apps views on a
                    supporting host. Select a row to preview.
                </span>
                {!reduced && (
                    <button
                        type="button"
                        onClick={togglePause}
                        className="cursor-pointer rounded border border-border bg-muted/30 px-3 py-1 font-semibold text-foreground transition hover:border-muted-foreground"
                    >
                        {pausedByControl ? 'Play' : 'Pause'}
                    </button>
                )}
            </figcaption>
        </figure>
    );
}

const PYRAMID_TIERS = [
    {
        id: 'arch',
        width: 'w-full',
        title: '1. Codebase & Architecture',
        sub: 'Strict boundaries, clean APIs, pit of success',
        note: 'Layer 1 (Largest): Clean APIs, strict module boundaries, and clear directory structure guide agents into the right solution before a line of prose is read.',
    },
    {
        id: 'static',
        width: 'w-full sm:w-[84%]',
        title: '2. Static & Automated Checks',
        sub: 'Types, compilers, lint rules, automated tests',
        note: 'Layer 2: Types, compilers, custom lint rules, and unit suites catch recurring mistakes deterministically instead of in human code review.',
    },
    {
        id: 'verify',
        width: 'w-full sm:w-[68%]',
        title: '3. Verification · ~70% of tokens',
        sub: 'Browser runs, screenshots, statecharts, proofs',
        note: 'Layer 3 (~70% of daily token spend): Agents drive the real app and produce behavioral artifacts—recordings, screenshots, decision trails, and proofs—that humans actually review.',
    },
    {
        id: 'prose',
        width: 'w-full sm:w-[48%]',
        title: '4. Prose',
        sub: 'AGENTS.md & repo rules',
        note: 'Layer 4 (Smallest): Keep AGENTS.md and repo rules tight—push every repeated correction down into a deterministic check above.',
    },
] as const;

export function PstackPyramidFigure() {
    const { reduced, isPaused, togglePause, pausedByControl } =
        useFigureMotion();
    const [activeTier, setActiveTier] = useState<string>('verify');
    const current =
        PYRAMID_TIERS.find((t) => t.id === activeTier) ?? PYRAMID_TIERS[2];

    return (
        <figure
            aria-labelledby="fig-pyramid-cap"
            className="my-9 rounded-xl border border-border bg-paper p-5 text-[15px] leading-relaxed text-foreground shadow-sm sm:p-6"
        >
            <p className="mb-4 text-xs font-semibold tracking-wider text-muted-foreground uppercase">
                The Trust Pyramid · where verification artifacts become code
                review
            </p>

            <div className="grid grid-cols-1 items-center gap-4 sm:grid-cols-[1.35fr_0.95fr]">
                <div
                    className="flex flex-col items-center gap-2"
                    role="group"
                    aria-label="Inverted Trust Pyramid layers"
                >
                    {PYRAMID_TIERS.map((tier) => {
                        const focused = tier.id === current.id;

                        return (
                            <button
                                key={tier.id}
                                type="button"
                                onClick={() => setActiveTier(tier.id)}
                                className={`${tier.width} cursor-pointer rounded-lg border px-3 py-2 text-center transition-colors ${
                                    focused
                                        ? 'border-primary bg-primary/10 shadow-[0_0_0_3px_var(--accent-tint)]'
                                        : 'border-border bg-muted/40 hover:border-muted-foreground'
                                }`}
                            >
                                <div className="text-xs font-bold text-foreground">
                                    {tier.title}
                                </div>
                                <div className="mt-0.5 text-[11px] text-muted-foreground">
                                    {tier.sub}
                                </div>
                            </button>
                        );
                    })}
                </div>

                <div className="flex flex-col gap-2.5 rounded-lg border border-border bg-muted/40 p-3.5">
                    <div className="font-serif text-3xl leading-none text-primary">
                        ~70%
                    </div>
                    <div className="text-xs leading-relaxed text-muted-foreground">
                        of daily token spend goes to verification in Lauren
                        Tan&rsquo;s workflow—so human review shrinks to
                        inspecting behavioral artifacts:
                    </div>
                    <div className="flex flex-wrap gap-1.5">
                        {[
                            { label: 'UI recordings', cls: 'launch-chip-1' },
                            { label: 'Screenshots', cls: 'launch-chip-2' },
                            { label: 'Decision trails', cls: 'launch-chip-3' },
                            { label: 'Statecharts', cls: 'launch-chip-4' },
                        ].map((chip) => (
                            <span
                                key={chip.label}
                                className={`rounded border border-border bg-paper px-2 py-0.5 text-[11px] font-semibold text-foreground ${chip.cls}`}
                                style={{
                                    animationPlayState: isPaused
                                        ? 'paused'
                                        : 'running',
                                }}
                            >
                                {chip.label}
                            </span>
                        ))}
                    </div>
                </div>
            </div>

            <div className="mt-3.5 rounded-md border-l-2 border-l-primary bg-muted/40 px-3 py-2 text-xs leading-relaxed text-muted-foreground">
                {current.note}
            </div>

            <figcaption
                id="fig-pyramid-cap"
                className="mt-5 flex flex-wrap items-center justify-between gap-3 border-t border-border pt-3 text-xs text-muted-foreground"
            >
                <span>
                    Adapted from Lauren Tan&rsquo;s inverted Trust Pyramid.
                    Click any tier to inspect its role.
                </span>
                {!reduced && (
                    <button
                        type="button"
                        onClick={togglePause}
                        className="cursor-pointer rounded border border-border bg-muted/30 px-3 py-1 font-semibold text-foreground transition hover:border-muted-foreground"
                    >
                        {pausedByControl ? 'Play' : 'Pause'}
                    </button>
                )}
            </figcaption>
        </figure>
    );
}

export function PstackPipelineFigure() {
    const { reduced, isPaused, togglePause, pausedByControl } =
        useFigureMotion();

    return (
        <figure
            aria-labelledby="fig-pipe-cap"
            className="my-9 rounded-xl border border-border bg-paper p-5 text-[15px] leading-relaxed text-foreground shadow-sm sm:p-6"
        >
            <p className="mb-4 text-xs font-semibold tracking-wider text-muted-foreground uppercase">
                The pipeline · from local scratch files to one team-shared proof
                link
            </p>

            <div className="grid grid-cols-1 items-stretch gap-2.5 lg:grid-cols-[0.95fr_30px_1.2fr_30px_0.95fr]">
                {/* Local run */}
                <div className="flex flex-col justify-between gap-2.5 rounded-lg border border-border bg-muted/40 p-3">
                    <div>
                        <div className="text-xs font-bold text-foreground">
                            Local pstack run
                        </div>
                        <div className="mt-2 flex flex-col gap-1.5 font-mono text-[11px]">
                            <span className="rounded border border-border bg-paper px-2 py-1">
                                decisions.tsv
                            </span>
                            <span className="rounded border border-border bg-paper px-2 py-1">
                                verify-* feature maps
                            </span>
                            <span className="rounded border border-border bg-paper px-2 py-1">
                                browser captures
                            </span>
                        </div>
                    </div>
                    <span
                        className="figure-share-btn inline-flex items-center justify-center rounded bg-primary px-2.5 py-1.5 font-mono text-[11px] font-semibold text-primary-foreground"
                        style={{
                            animationPlayState: isPaused ? 'paused' : 'running',
                        }}
                    >
                        /artfct-pstack:publish-evidence
                    </span>
                </div>

                {/* Lane In */}
                <div
                    className="relative flex h-6 items-center justify-center lg:h-auto"
                    aria-hidden="true"
                >
                    <span className="absolute top-1/2 right-0 left-0 border-t border-border" />
                    {!reduced && (
                        <span
                            className="figure-travel-in-dot absolute top-[calc(50%-4px)] left-0 h-2 w-2 rounded-xs bg-primary"
                            style={{
                                animationPlayState: isPaused
                                    ? 'paused'
                                    : 'running',
                            }}
                        />
                    )}
                </div>

                {/* Team library */}
                <div className="flex flex-col justify-between gap-2.5 rounded-lg border border-border bg-paper p-3 shadow-2xs">
                    <div>
                        <div className="mb-2 flex items-baseline justify-between gap-2">
                            <b className="font-serif text-base font-medium text-foreground">
                                Artfct team library
                            </b>
                            <span className="rounded bg-[var(--success)]/12 px-1.5 py-0.5 text-[10.5px] font-semibold text-[var(--success)]">
                                Shared
                            </span>
                        </div>
                        <div
                            className="figure-row-matched rounded border-l-2 border-l-primary bg-muted/40 p-2.5"
                            style={{
                                animationPlayState: isPaused
                                    ? 'paused'
                                    : 'running',
                            }}
                        >
                            <div className="text-xs font-bold text-foreground">
                                [pstack] version-restore evidence
                            </div>
                            <div className="mt-1.5 flex flex-wrap gap-1">
                                <span className="rounded bg-primary/10 px-1.5 py-0.5 text-[10.5px] font-semibold text-primary">
                                    v1 → v2 same link
                                </span>
                                <span className="rounded bg-muted px-1.5 py-0.5 text-[10.5px] font-semibold text-muted-foreground">
                                    Team only
                                </span>
                            </div>
                        </div>
                    </div>
                    <div className="flex flex-wrap gap-1.5 text-[10.5px] font-semibold text-muted-foreground">
                        <span className="rounded bg-muted px-1.5 py-0.5">
                            Secrets scrubbed
                        </span>
                        <span className="rounded bg-muted px-1.5 py-0.5">
                            AGENTS.md skipped
                        </span>
                    </div>
                </div>

                {/* Lane Out */}
                <div
                    className="relative flex h-6 items-center justify-center lg:h-auto"
                    aria-hidden="true"
                >
                    <span className="absolute top-1/2 right-0 left-0 border-t border-border" />
                    {!reduced && (
                        <span
                            className="figure-travel-out-dot absolute top-[calc(50%-4px)] right-0 h-2 w-2 rounded-xs bg-primary"
                            style={{
                                animationPlayState: isPaused
                                    ? 'paused'
                                    : 'running',
                            }}
                        />
                    )}
                </div>

                {/* Team */}
                <div className="flex flex-col justify-between gap-2.5 rounded-lg border border-border bg-muted/40 p-3">
                    <div className="text-xs font-bold text-foreground">
                        Whole team
                    </div>
                    <div className="rounded border border-border bg-paper p-2.5 text-[11.5px] leading-snug text-muted-foreground">
                        Teammates inspect proof in a browser. Any connected
                        agent searches and cites it before editing.
                        <span
                            className="figure-source-chip mt-2 inline-flex items-center rounded bg-muted px-1.5 py-0.5 text-[10.5px] font-semibold text-foreground"
                            style={{
                                animationPlayState: isPaused
                                    ? 'paused'
                                    : 'running',
                            }}
                        >
                            Claude · Codex · Cursor · Antigravity · OMP
                        </span>
                    </div>
                </div>
            </div>

            <div className="mt-4 grid grid-cols-2 gap-3 border-t border-border pt-3 text-xs sm:grid-cols-4">
                <div>
                    <b className="block text-[11px] font-bold tracking-wider text-primary uppercase">
                        Verify
                    </b>
                    <span className="text-muted-foreground">
                        Agent exercises the real flow and logs decisions.
                    </span>
                </div>
                <div>
                    <b className="block text-[11px] font-bold tracking-wider text-primary uppercase">
                        Scrub
                    </b>
                    <span className="text-muted-foreground">
                        Denylisted files and tokens are filtered locally.
                    </span>
                </div>
                <div>
                    <b className="block text-[11px] font-bold tracking-wider text-primary uppercase">
                        Publish
                    </b>
                    <span className="text-muted-foreground">
                        One versioned bundle updates in place at one link.
                    </span>
                </div>
                <div>
                    <b className="block text-[11px] font-bold tracking-wider text-primary uppercase">
                        Reuse
                    </b>
                    <span className="text-muted-foreground">
                        Reviewers and future agents search and cite the proof.
                    </span>
                </div>
            </div>

            <figcaption
                id="fig-pipe-cap"
                className="mt-5 flex flex-wrap items-center justify-between gap-3 border-t border-border pt-3 text-xs text-muted-foreground"
            >
                <span>
                    Illustration of the artfct-pstack evidence flow. Without
                    Artfct connected, pstack runs stay local.
                </span>
                {!reduced && (
                    <button
                        type="button"
                        onClick={togglePause}
                        className="cursor-pointer rounded border border-border bg-muted/30 px-3 py-1 font-semibold text-foreground transition hover:border-muted-foreground"
                    >
                        {pausedByControl ? 'Play' : 'Pause'}
                    </button>
                )}
            </figcaption>
        </figure>
    );
}
