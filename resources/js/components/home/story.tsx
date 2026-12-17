import {
    ArrowUp,
    ChevronDown,
    Ellipsis,
    FileText,
    Folder,
    Globe,
    Library,
    MessageSquare,
    PanelLeft,
    Plus,
    Search,
    Sparkles,
    SquarePen,
    Users,
} from 'lucide-react';
import { useEffect, useState, useSyncExternalStore } from 'react';
import type { CSSProperties, ReactNode } from 'react';

import { AiToolIcon } from '@/components/ai-tool-icon';
import { backgroundSrc, HERO_DARK, STORY_DARK } from '@/lib/backgrounds';
import { useTheme } from '@/lib/theme';

import { CONTENT } from '../../../remotion/timeline';

import { Tagline } from './campaign';
import { Scene, progress, beat } from './scene';

const caption = [
    'Marketing asks Claude to turn pricing research into a report.',
    'Choose Share with team. The report gets one link in Artfct.',
    'Search for “pricing” to find the report Marketing shared.',
    'Cursor recommends the annual plan and cites the original report.',
];

const STEPS = [
    {
        key: 'ask',
        label: 'Ask',
        image: '/images/landing/ask.jpg',
        dark: backgroundSrc(STORY_DARK.ask),
    },
    {
        key: 'share',
        label: 'Share',
        image: '/images/landing/share.jpg',
        dark: backgroundSrc(STORY_DARK.share),
    },
    {
        key: 'find',
        label: 'Find',
        image: '/images/landing/find.jpg',
        dark: backgroundSrc(STORY_DARK.find),
    },
    {
        key: 'use',
        label: 'Use',
        image: '/images/landing/use.jpg',
        dark: backgroundSrc(STORY_DARK.use),
    },
] as const;

const PROMPT = CONTENT.prompt;
const ARTIFACT = CONTENT.artifact;
const ASSISTANT =
    "I've put together a short report on what we learned about pricing, with the main findings and what to try next.".split(
        ' ',
    );
const SEARCH = 'pricing';
const READER_PROMPT = 'Draft the launch pricing page';
const REPLY =
    'Lead with the annual plan, as the pricing teardown recommends.'.split(' ');
const TOOLS = [
    { id: 'claude', name: 'Claude' },
    { id: 'chatgpt', name: 'ChatGPT' },
    { id: 'cursor', name: 'Cursor' },
    { id: 'copilot', name: 'Copilot' },
] as const;
const TEAMS = ['Marketing', 'Product', 'Design'] as const;

/* Colours come from the page's theme tokens, so the windows follow light and
   dark without any per-colour switch. */
const C = {
    bone: 'var(--bone)',
    paper: 'var(--paper)',
    hair: 'var(--line)',
    ink: 'var(--ink)',
    muted: 'var(--ink-2)',
    quiet: 'var(--ink-3)',
    ox: 'var(--ox)',
    tint: 'var(--ox-tint)',
    well: 'var(--well)',
    green: 'var(--ok)',
    greenTint: 'var(--ok-tint)',
};

const clamp = (v: number, a: number, b: number) => Math.max(a, Math.min(b, v));
const lin = (t: number, a: number, b: number) => clamp((t - a) / (b - a), 0, 1);
const ramp = (t: number, a: number, b: number) =>
    1 - Math.pow(1 - lin(t, a, b), 3);

function Doc({ size = 26 }: { size?: number }) {
    return (
        <svg
            width={size}
            height={size}
            viewBox="0 0 24 24"
            fill="none"
            stroke={C.ox}
            strokeWidth="1.8"
            strokeLinecap="round"
            strokeLinejoin="round"
            aria-hidden="true"
        >
            <path d="M7 3h7l5 5v13H7z" />
            <path d="M14 3v5h5" />
            <path d="M10 13h6M10 17h6" />
        </svg>
    );
}

function Check({ color = C.green }: { color?: string }) {
    return (
        <svg
            viewBox="0 0 24 24"
            width="1em"
            height="1em"
            fill="none"
            stroke={color}
            strokeWidth="3"
            strokeLinecap="round"
            strokeLinejoin="round"
            aria-hidden="true"
        >
            <path d="m5 12.5 4.5 4.5L19 7" />
        </svg>
    );
}

function Caret() {
    return <i className="fs-caret" />;
}

function Chrome({
    title,
    left,
    right,
}: {
    title?: string;
    left?: ReactNode;
    right?: ReactNode;
}) {
    return (
        <div className="fs-chrome">
            <span className="fs-dots">
                <i />
                <i />
                <i />
            </span>
            {left}
            <span className="fs-title">{title}</span>
            <span className="fs-right">{right}</span>
        </div>
    );
}

function Composer({
    placeholder,
    chips,
    typed = '',
    typing = false,
}: {
    placeholder: string;
    chips: ReactNode;
    typed?: string;
    typing?: boolean;
}) {
    const hasText = typed.length > 0 || typing;

    return (
        <div className="fs-composer">
            <span
                className={
                    hasText ? 'fs-composer-text typed' : 'fs-composer-text'
                }
            >
                {hasText ? typed : placeholder}
                {typing && <Caret />}
            </span>
            <span className="fs-composer-row">
                <span className="fs-plus">+</span>
                {chips}
                <span className={hasText ? 'fs-send ready' : 'fs-send'}>↑</span>
            </span>
        </div>
    );
}

function Who({ tool, name }: { tool: 'claude' | 'cursor'; name: string }) {
    return (
        <div className="fs-who">
            <AiToolIcon tool={tool} size={20} /> {name}
        </div>
    );
}

function ArtifactCard({
    sub,
    badge,
    hot = false,
    style,
}: {
    sub: string;
    badge?: ReactNode;
    hot?: boolean;
    style?: CSSProperties;
}) {
    return (
        <div className={hot ? 'fs-artifact hot' : 'fs-artifact'} style={style}>
            <span className="fs-art-ico">
                <Doc />
            </span>
            <span className="fs-art-text">
                <b>{ARTIFACT}</b>
                <small>{sub}</small>
            </span>
            {badge}
        </div>
    );
}

/* ── the three windows ───────────────────────────────────────────────── */

function ClaudeWindow({ step, p }: { step: 'ask' | 'share'; p: number }) {
    const ask = step === 'ask';
    const typedChars = Math.floor(lin(p, 0.04, 0.28) * PROMPT.length);
    const typing = ask && p > 0.04 && p < 0.3;
    const sent = !ask || p >= 0.3;
    const composerTyped = !sent ? PROMPT.slice(0, typedChars) : '';
    const thinking = ask && p >= 0.32 && p < 0.38;
    const words = ask
        ? Math.floor(lin(p, 0.38, 0.7) * ASSISTANT.length)
        : ASSISTANT.length;
    const artifact = ask ? ramp(p, 0.74, 0.9) : 1;

    const hot = !ask && p > 0.08 && p < 0.7;
    const pop = ask ? 0 : ramp(p, 0.16, 0.3) * (1 - ramp(p, 0.84, 0.94));
    const row = (i: number) => ramp(p, 0.3 + i * 0.06, 0.38 + i * 0.06);
    const press = lin(p, 0.58, 0.68);
    const shared = !ask && p >= 0.66;
    const badge = ask ? 0 : ramp(p, 0.88, 0.98);

    return (
        <>
            <Chrome
                title="Pricing report"
                right={
                    <span className={hot ? 'fs-sharebtn hot' : 'fs-sharebtn'}>
                        Share
                    </span>
                }
            />
            <div className="fs-body">
                {sent && <div className="fs-msg-user">{PROMPT}</div>}
                {thinking && (
                    <div className="fs-thinking">
                        <i />
                        <i />
                        <i />
                    </div>
                )}
                {words > 0 && (
                    <div className="fs-turn">
                        <Who tool="claude" name="Claude" />
                        <p className="fs-msg-ai">
                            {ASSISTANT.slice(0, words).join(' ')}
                        </p>
                    </div>
                )}
                {artifact > 0.01 && (
                    <ArtifactCard
                        sub={`Report · ${CONTENT.madeIn}`}
                        style={{
                            opacity: artifact,
                            translate: `0 ${(1 - artifact) * 22}px`,
                        }}
                        badge={
                            badge > 0.01 ? (
                                <span
                                    className="fs-badge"
                                    style={{ opacity: badge }}
                                >
                                    <Check /> Shared with your team
                                </span>
                            ) : undefined
                        }
                    />
                )}
            </div>
            <Composer
                placeholder="Reply to Claude…"
                typed={composerTyped}
                typing={typing}
                chips={
                    <span className="fs-chipbtn">
                        <AiToolIcon tool="claude" size={22} /> Claude
                    </span>
                }
            />

            {pop > 0.01 && (
                <div
                    className="fs-pop"
                    style={{
                        opacity: pop,
                        translate: `0 ${(1 - pop) * -14}px`,
                    }}
                >
                    <div className="fs-pop-title">Share with your team</div>
                    <div className="fs-pop-sub">
                        Your team and their AI tools will be able to find it.
                    </div>
                    {TEAMS.map((team, i) => (
                        <div
                            key={team}
                            className="fs-pop-row"
                            style={{
                                opacity: row(i),
                                translate: `${(1 - row(i)) * -10}px 0`,
                            }}
                        >
                            <span className="fs-av">{team[0]}</span>
                            <span>{team}</span>
                            <span className="fs-pop-can">Can view</span>
                        </div>
                    ))}
                    <span
                        className="fs-pop-btn"
                        style={{
                            background: shared ? C.greenTint : 'var(--ox-fill)',
                            color: shared ? C.green : '#fff',
                            scale: String(1 - 0.06 * Math.sin(Math.PI * press)),
                        }}
                    >
                        {shared ? (
                            <>
                                <Check /> Shared
                            </>
                        ) : (
                            'Share'
                        )}
                    </span>
                </div>
            )}
        </>
    );
}

function LibraryWindow({ p }: { p: number }) {
    const typed = Math.floor(lin(p, 0.04, 0.22) * SEARCH.length);
    const typing = p > 0.04 && p < 0.24;
    const rowIn = (i: number) => ramp(p, 0.22 + i * 0.05, 0.3 + i * 0.05);
    const reading = lin(p, 0.34, 0.62);
    const ready = p >= 0.62;
    const lit = (i: number) => ramp(p, 0.66 + i * 0.07, 0.72 + i * 0.07);

    return (
        <>
            <Chrome title="Team knowledge base" />
            <div className="fs-lib">
                <aside className="fs-side">
                    <div className="fs-side-h">Knowledge base</div>
                    <div className="fs-side-i on">All files</div>
                    {TOOLS.slice(0, 3).map((t) => (
                        <div key={t.id} className="fs-side-i">
                            <AiToolIcon tool={t.id} size={20} /> Made in{' '}
                            {t.name}
                        </div>
                    ))}
                </aside>
                <div className="fs-lib-main">
                    <div className="fs-search">
                        <span className="fs-mag">⌕</span>
                        <span>
                            {typed === 0 && !typing ? (
                                <span className="fs-ph">
                                    Search your team’s AI work
                                </span>
                            ) : (
                                SEARCH.slice(0, typed)
                            )}
                            {typing && <Caret />}
                        </span>
                    </div>

                    <div
                        className="fs-lrow ours"
                        style={{
                            opacity: rowIn(0),
                            scale: 1 + 0.04 * Math.sin(reading * Math.PI),
                            translate: `0 ${(1 - rowIn(0)) * 18}px`,
                        }}
                    >
                        <span className="fs-art-ico">
                            <Doc />
                        </span>
                        <span className="fs-art-text">
                            <b>{ARTIFACT}</b>
                            <small>
                                <AiToolIcon tool="claude" size={18} /> Claude ·{' '}
                                {CONTENT.editor}
                            </small>
                        </span>
                        <span
                            className="fs-status"
                            style={{
                                background: ready ? 'var(--white)' : C.well,
                                color: ready ? C.ox : C.quiet,
                            }}
                        >
                            {ready ? '✓ Ready' : 'Reading…'}
                        </span>
                        {!ready && (
                            <span className="fs-read">
                                <i style={{ width: `${reading * 100}%` }} />
                            </span>
                        )}
                    </div>
                    {CONTENT.neighbour.map((n, i) => (
                        <div
                            key={n.title}
                            className="fs-lrow"
                            style={{
                                opacity: rowIn(i + 1),
                                translate: `0 ${(1 - rowIn(i + 1)) * 18}px`,
                            }}
                        >
                            <span className="fs-art-ico">
                                <Doc />
                            </span>
                            <span className="fs-art-text">
                                <b>{n.title}</b>
                                <small>{n.meta}</small>
                            </span>
                        </div>
                    ))}

                    <div
                        className="fs-tools-h"
                        style={{ opacity: ramp(p, 0.62, 0.68) }}
                    >
                        {CONTENT.libraryToolLabel}
                    </div>
                    <div className="fs-tools">
                        {TOOLS.map((t, i) => (
                            <span
                                key={t.id}
                                className="fs-tool"
                                style={{
                                    borderColor: lit(i) > 0.5 ? C.ox : C.hair,
                                    background:
                                        lit(i) > 0.5 ? C.tint : 'var(--white)',
                                }}
                            >
                                <AiToolIcon tool={t.id} size={30} />
                                {t.name}
                                <span
                                    className="fs-tool-ok"
                                    style={{ opacity: lit(i) }}
                                >
                                    <Check color={C.ox} />
                                </span>
                            </span>
                        ))}
                    </div>
                </div>
            </div>
        </>
    );
}

function CursorWindow({ p }: { p: number }) {
    const typedChars = Math.floor(lin(p, 0.04, 0.2) * READER_PROMPT.length);
    const typing = p > 0.04 && p < 0.22;
    const sent = p >= 0.22;
    const composerTyped = !sent ? READER_PROMPT.slice(0, typedChars) : '';
    const s1 = ramp(p, 0.24, 0.3);
    const s1done = p >= 0.4;
    const s2 = ramp(p, 0.42, 0.48);
    const s2done = p >= 0.54;
    const chip = ramp(p, 0.5, 0.58);
    const words = Math.floor(lin(p, 0.6, 0.86) * REPLY.length);
    const source = ramp(p, 0.88, 0.95);

    return (
        <>
            <Chrome
                left={
                    <span className="fs-pillbtn">
                        <AiToolIcon tool="cursor" size={22} /> Cursor
                    </span>
                }
                title="Product"
                right={<span className="fs-new">New chat</span>}
            />
            <div className="fs-body">
                {sent && <div className="fs-msg-user">{READER_PROMPT}</div>}
                <div className="fs-steps-list">
                    <div
                        className="fs-step-row"
                        style={{
                            opacity: s1,
                            translate: `0 ${(1 - s1) * 12}px`,
                        }}
                    >
                        <span className="fs-step-ico">
                            {s1done ? (
                                <Check />
                            ) : (
                                <i
                                    className="fs-spin"
                                    style={{ rotate: p * 1800 + 'deg' }}
                                />
                            )}
                        </span>
                        {s1done
                            ? 'Searched your team’s knowledge base'
                            : 'Searching your team’s knowledge base…'}
                    </div>
                    <div
                        className="fs-step-row"
                        style={{
                            opacity: s2,
                            translate: `0 ${(1 - s2) * 12}px`,
                        }}
                    >
                        <span className="fs-step-ico">
                            {s2done ? (
                                <Check />
                            ) : (
                                <i
                                    className="fs-spin"
                                    style={{ rotate: p * 1800 + 'deg' }}
                                />
                            )}
                        </span>
                        {s2done ? 'Read' : 'Reading'}
                        <span className="fs-inline-chip">
                            <Doc size={18} /> {ARTIFACT}
                        </span>
                    </div>
                </div>
                {chip > 0.01 && (
                    <ArtifactCard
                        hot
                        sub={`Claude · ${CONTENT.editor}`}
                        style={{
                            opacity: chip,
                            translate: `0 ${(1 - chip) * 26}px`,
                        }}
                    />
                )}
                {words > 0 && (
                    <div className="fs-turn">
                        <Who tool="cursor" name="Cursor" />
                        <p className="fs-msg-ai plain">
                            {REPLY.slice(0, words).join(' ')}
                        </p>
                    </div>
                )}
                {source > 0.01 && (
                    <span
                        className="fs-source"
                        style={{
                            opacity: source,
                            translate: `0 ${(1 - source) * 8}px`,
                        }}
                    >
                        Source: {ARTIFACT}
                    </span>
                )}
            </div>
            <Composer
                placeholder="Plan, search, build anything"
                typed={composerTyped}
                typing={typing}
                chips={
                    <>
                        <span className="fs-chipbtn">Agent</span>
                        <span className="fs-chipbtn">Auto</span>
                    </>
                }
            />
        </>
    );
}

const HERO_ART_DARK = {
    burst: backgroundSrc(HERO_DARK.burst),
    clay: backgroundSrc(HERO_DARK.clay),
    ox: backgroundSrc(HERO_DARK.ox),
    sage: backgroundSrc(HERO_DARK.sage),
};

const HERO_ART = {
    burst: '/images/landing/hero-burst.jpg',
    clay: '/images/landing/hero-clay.jpg',
    ox: '/images/landing/hero-ox.jpg',
    sage: '/images/landing/hero-sage.jpg',
};

export const STORY_ALT =
    'Marketing creates a pricing report in an AI tool such as Claude, ChatGPT, Grok, Hermes Agent or Cursor, and shares it with the team in Artfct. Product uses a different AI tool to draft a pricing page. It recommends the annual plan and cites the shared report.';

function useResolvedDark(): boolean {
    const [theme] = useTheme();
    const systemDark = useSyncExternalStore(
        (onStoreChange) => {
            const media = window.matchMedia('(prefers-color-scheme: dark)');
            media.addEventListener('change', onStoreChange);

            return () => media.removeEventListener('change', onStoreChange);
        },
        () => window.matchMedia('(prefers-color-scheme: dark)').matches,
        () => false,
    );

    return theme === 'dark' || (theme === 'system' && systemDark);
}

const view = (i: number, p: number) => {
    if (i === 0) {
        return <ClaudeWindow step="ask" p={p} />;
    }

    if (i === 1) {
        return <ClaudeWindow step="share" p={p} />;
    }

    if (i === 2) {
        return <LibraryWindow p={p} />;
    }

    return <CursorWindow p={p} />;
};

const agents = [
    { name: 'Claude', tool: 'claude' },
    { name: 'ChatGPT', tool: 'chatgpt' },
    { name: 'Grok', tool: 'grok' },
    { name: 'Hermes Agent', tool: 'hermes' },
    { name: 'Cursor', tool: 'cursor' },
] as const;

type Agent = (typeof agents)[number];

const handoffFor = (source: Agent, receiver: Agent) =>
    [
        { ...source, caption: 'Marketing creates a pricing report.' },
        {
            name: 'Artfct',
            tool: 'artfct',
            caption: 'They share it with the team.',
        },
        { ...receiver, caption: 'Product uses it in a different AI tool.' },
    ] as const;

function AppSidebar({
    tool,
    name,
    answer,
    receiving,
}: {
    name: string;
    tool: ReturnType<typeof handoffFor>[number]['tool'];
    answer: number;
    receiving: boolean;
}) {
    if (tool === 'cursor' && receiving) {
        return (
            <div className="demo-sidebar demo-preview">
                <div className="demo-title">
                    <Globe />
                    Preview
                </div>
                <div className="demo-page">
                    <small>Pricing</small>
                    <strong>Pick a plan</strong>
                    <div
                        className="demo-plan"
                        style={{
                            opacity: answer,
                            transform: `translateY(${(1 - answer) * 10}px)`,
                        }}
                    >
                        <b>Annual</b>
                        <span>Billed yearly</span>
                        <i />
                        <i />
                    </div>
                    <div className="demo-plan">
                        <b>Monthly</b>
                        <span>Billed monthly</span>
                    </div>
                </div>
            </div>
        );
    }

    return (
        <div className="demo-sidebar">
            <div className="demo-title">
                <PanelLeft />
                {name}
            </div>
            {tool !== 'artfct' ? (
                <>
                    <span>
                        <SquarePen />
                        New chat
                    </span>
                    <span>
                        <Search />
                        Search
                    </span>
                    <span>
                        <Folder />
                        Projects
                    </span>
                    <small>Recents</small>
                    <span className="demo-selected">
                        <MessageSquare />
                        {receiving ? 'Launch pricing page' : 'Pricing research'}
                    </span>
                    <span>{receiving ? 'Q1 planning' : 'Launch brief'}</span>
                </>
            ) : (
                <>
                    <span>
                        <Library />
                        Library
                    </span>
                    <span className="demo-selected">
                        <Users />
                        Team library
                    </span>
                    <small>Collections</small>
                    <span>
                        <Folder />
                        Marketing
                    </span>
                    <span>
                        <Folder />
                        Product
                    </span>
                </>
            )}
        </div>
    );
}

function HeroComposer({ tool, name }: { tool: string; name: string }) {
    const agent = tool === 'cursor';

    return (
        <div className="demo-composer">
            <span>
                {agent
                    ? 'Ask the agent…'
                    : tool === 'claude'
                      ? 'Reply to Claude…'
                      : `Message ${name}…`}
            </span>
            <Plus />
            <b>
                {agent ? 'Agent' : tool === 'claude' ? 'Sonnet' : 'Auto'}
                <ChevronDown />
            </b>
            <ArrowUp />
        </div>
    );
}

const heroDuration = 11.2;

function PricingJourney({ t: elapsed, cycle }: { t: number; cycle: number }) {
    // The pool is walked in order, with the receiver always one step behind
    // the source, so the two tools are never the same.
    const source = agents[cycle % agents.length];
    const receiver = agents[(cycle + agents.length - 1) % agents.length];
    const handoff = handoffFor(source, receiver);
    let t = elapsed;
    const closing =
        progress(t, 8, 0.36) * (1 - progress(t, heroDuration - 0.36, 0.36));
    const publishAt = 2.45;
    const useAt = 4.65;

    // Reset the apps while the closing window is opaque.
    if (t >= 10.8 && t < heroDuration) {
        t = 0;
    }

    const cursor = t >= useAt;
    const library = t >= publishAt && !cursor;
    const step = cursor ? 2 : library ? 1 : 0;
    const incoming = cursor ? useAt : library ? publishAt : 0;
    const outgoing = library ? useAt : publishAt;
    const enter = step === 0 ? 1 : ramp(t, incoming, incoming + 0.42);
    const exit = cursor ? 0 : progress(t, outgoing - 0.32, 0.32) ** 2;
    const slide = 1 - enter - exit;
    const appear = ramp(t, 0.16, 0.73);
    const lift = Math.sin(Math.PI * progress(t, publishAt - 0.36, 0.78));
    const transfer = Math.sin(Math.PI * progress(t, useAt - 0.36, 0.78));
    const shared = t >= 1.86;
    const answer = progress(t, 5.48, 0.6);
    const cite = progress(t, 6, 0.62);
    const slot = ramp(t, 2.12, 2.88) - ramp(t, 4.48, 5.14) * 0.55;
    const send = ramp(t, 1.02, 1.3);

    return (
        <div className="story-win">
            <div className="pricing-guide">
                <div className="pricing-header">
                    {handoff.map(({ name, tool }, i) => (
                        <div key={tool} data-active={step === i}>
                            {tool === 'artfct' ? (
                                <span className="pricing-logo" />
                            ) : (
                                <AiToolIcon tool={tool} size={30} />
                            )}
                            {name}
                        </div>
                    ))}
                </div>
                <div
                    className="pricing-caption"
                    style={{ opacity: 0.45 + 0.55 * enter }}
                >
                    {handoff[step].caption}
                </div>
            </div>
            <div className="pricing-desk" data-tool={handoff[step].tool}>
                <div
                    className="fs-win pricing-window"
                    style={{
                        opacity: enter * (1 - exit),
                        transform: `perspective(950px) translateX(${slide * 42}%) rotateY(${slide * -5}deg) scale(${1 - Math.abs(slide) * 0.08})`,
                    }}
                >
                    <AppSidebar
                        tool={handoff[step].tool}
                        name={handoff[step].name}
                        answer={answer}
                        receiving={cursor}
                    />
                    <div className="pricing-context">
                        <div className="demo-title">
                            {cursor ? (
                                receiver.tool === 'cursor' ? (
                                    <>
                                        <Sparkles />
                                        Agent
                                    </>
                                ) : (
                                    <>
                                        <AiToolIcon
                                            tool={receiver.tool}
                                            size={18}
                                        />
                                        {receiver.name}
                                    </>
                                )
                            ) : library ? (
                                <>
                                    <Library />
                                    Team library
                                </>
                            ) : (
                                <>
                                    Pricing research <ChevronDown />
                                </>
                            )}
                            <Ellipsis />
                        </div>
                        {!library && (
                            <HeroComposer
                                tool={handoff[step].tool}
                                name={handoff[step].name}
                            />
                        )}
                        <div className="pricing-prompt">
                            {cursor ? (
                                READER_PROMPT
                            ) : library ? (
                                <>
                                    <Search size={16} />
                                    Search artifacts
                                </>
                            ) : (
                                PROMPT
                            )}
                        </div>
                        {library ? (
                            <div className="pricing-rows">
                                {CONTENT.neighbour.map(({ title, meta }, i) => {
                                    const a = ramp(
                                        t,
                                        2.76 + i * beat * 0.55,
                                        2.76 + i * beat * 0.55 + 0.44,
                                    );

                                    return (
                                        <div
                                            key={title}
                                            style={{
                                                opacity: a,
                                                translate:
                                                    '0 ' + (1 - a) * 36 + 'px',
                                            }}
                                        >
                                            <Doc size={20} />
                                            {title}
                                            <small>{meta}</small>
                                        </div>
                                    );
                                })}
                            </div>
                        ) : cursor ? (
                            <div className="pricing-reply">
                                <div
                                    className="pricing-byline"
                                    style={{ opacity: ramp(t, 4.94, 5.18) }}
                                >
                                    <Check />
                                    {t < 5.48
                                        ? 'Searching team library…'
                                        : 'Found Marketing’s report'}
                                </div>
                                <div
                                    className="pricing-answer"
                                    style={{
                                        clipPath:
                                            'inset(0 0 ' +
                                            (1 - answer) * 100 +
                                            '% 0)',
                                    }}
                                >
                                    {CONTENT.answer}
                                </div>
                                <div
                                    className="pricing-cite"
                                    style={{ opacity: ramp(t, 6, 6.32) }}
                                >
                                    <FileText size={14} /> Source: {ARTIFACT}
                                </div>
                            </div>
                        ) : (
                            <div
                                className="pricing-action"
                                data-shared={shared}
                                style={{
                                    opacity: send,
                                    translate: '0 ' + (1 - send) * 18 + 'px',
                                    scale:
                                        1 -
                                        0.08 *
                                            Math.sin(
                                                progress(t, 1.66, 0.3) *
                                                    Math.PI,
                                            ),
                                }}
                            >
                                {shared
                                    ? '✓ Shared with team'
                                    : 'Share with team →'}
                            </div>
                        )}
                    </div>
                </div>
                <div
                    className="pricing-float"
                    data-state={cursor ? 'match' : shared ? 'shared' : 'draft'}
                    style={{
                        opacity: appear,
                        translate:
                            -8 * lift +
                            6 * transfer +
                            '% ' +
                            ((1 - appear) * 54 -
                                28 * slot -
                                26 * lift -
                                35 * transfer) +
                            '%',
                        scale:
                            0.8 +
                            0.2 * appear +
                            0.1 * (lift + transfer) +
                            0.03 * Math.sin(cite * Math.PI),
                        rotate: lift * -4 + transfer * 3 + 'deg',
                    }}
                >
                    <Doc size={34} />
                    <div>
                        <b>{ARTIFACT}</b>
                        <small>{source.name} · Marketing</small>
                    </div>
                    {shared && <span>{cursor ? 'v1' : '✓ Shared'}</span>}
                </div>
                <svg
                    className="pricing-path"
                    viewBox="0 0 100 100"
                    preserveAspectRatio="none"
                    aria-hidden="true"
                >
                    <path
                        style={{ opacity: cite > 0 ? 1 : 0 }}
                        d="M 9 80 H 8 Q 4 80 4 76 V 46 Q 4 42 8 42 H 10"
                        stroke="currentColor"
                        strokeWidth=".36"
                        fill="none"
                        pathLength="1"
                        strokeDasharray="1"
                        strokeDashoffset={1 - cite}
                    />
                </svg>
            </div>
            {closing > 0 && (
                <div
                    className="hero-signoff campaign-close"
                    aria-hidden="true"
                    style={{ opacity: closing }}
                >
                    <span
                        className="pricing-logo"
                        style={{ transform: `scale(${0.75 + closing * 0.25})` }}
                    />
                    <div className="hero-tagline">
                        <Tagline t={(elapsed - 8) * 1.7} />
                    </div>
                </div>
            )}
        </div>
    );
}
const RECEIVER_KEY = 'artfct-hero-receiver';
let visitOffset: number | null = null;

/** Each page load starts on the next receiving tool, remembered on this device. */
function readVisitOffset(): number {
    if (visitOffset === null) {
        try {
            const stored = window.localStorage.getItem(RECEIVER_KEY);

            visitOffset = stored === null ? 0 : (Number(stored) || 0) + 1;
            window.localStorage.setItem(RECEIVER_KEY, String(visitOffset));
        } catch {
            visitOffset = 0;
        }
    }

    return visitOffset;
}

const noSubscription = () => () => {};

function useVisitOffset(): number {
    return useSyncExternalStore(noSubscription, readVisitOffset, () => 0);
}

export function StoryStage() {
    const art = useResolvedDark() ? HERO_ART_DARK : HERO_ART;

    const offset = useVisitOffset();

    return (
        <div className="story-stage" data-testid="landing-flow">
            <Scene
                className="pricing-scene"
                name="Pricing demo"
                duration={heroDuration}
                loop
            >
                {(t, cycle) => (
                    <div
                        className="story-art"
                        role="img"
                        aria-label={STORY_ALT}
                    >
                        {Object.entries(art).map(([key, src]) => (
                            <img
                                key={key}
                                className={'a-' + key}
                                fetchPriority={key === 'burst' ? 'high' : 'low'}
                                src={src}
                                alt=""
                                decoding="async"
                            />
                        ))}
                        <PricingJourney t={t} cycle={cycle + offset} />
                    </div>
                )}
            </Scene>
        </div>
    );
}

export function StorySteps() {
    const [active, setActive] = useState('');
    useEffect(() => {
        const observer = new IntersectionObserver(
            (entries) => {
                for (const entry of entries) {
                    if (entry.isIntersecting) {
                        setActive(entry.target.id);
                    }
                }
            },
            { rootMargin: '0px', threshold: 0.5 },
        );

        for (const { key } of STEPS) {
            const el = document.getElementById('step-' + key);

            if (el) {
                observer.observe(el);
            }
        }

        return () => observer.disconnect();
    }, []);

    return (
        <div className="story-steps" id="how">
            <nav className="story-index" aria-label="The four steps">
                {STEPS.map(({ label, key }) => {
                    const current = active === 'step-' + key;

                    return (
                        <a
                            key={key}
                            href={'#step-' + key}
                            aria-current={current ? 'step' : undefined}
                            className={current ? 'on' : ''}
                        >
                            {label}
                            <i style={{ width: current ? '100%' : '0' }} />
                        </a>
                    );
                })}
            </nav>
            {STEPS.map(({ key, label, image, dark }, i) => (
                <section
                    key={key}
                    className="fs-sec"
                    id={'step-' + key}
                    data-testid={'landing-step-' + key}
                >
                    <div className={i % 2 ? 'fs-in left' : 'fs-in'}>
                        <div className="fs-text">
                            <div className="step-owner">
                                {
                                    [
                                        'Claude · Marketing',
                                        'Artfct · Marketing',
                                        'Artfct · Product',
                                        'Cursor · Product',
                                    ][i]
                                }
                            </div>
                            <h2>{label}</h2>
                            <p>{caption[i]}</p>
                        </div>
                        <Scene
                            name={label}
                            duration={7 * beat}
                            className="pricing-step"
                        >
                            {(t) => {
                                const enter = ramp(t, 0, beat);

                                return (
                                    <div
                                        className="fs-frame"
                                        style={
                                            {
                                                '--frame-light':
                                                    'url(' + image + ')',
                                                '--frame-dark':
                                                    'url(' + dark + ')',
                                            } as CSSProperties
                                        }
                                        aria-hidden="true"
                                    >
                                        <div
                                            className="fs-win"
                                            style={{
                                                transform:
                                                    'perspective(1100px) rotateY(' +
                                                    (1 - enter) *
                                                        (i % 2 ? 6 : -6) +
                                                    'deg) translateY(' +
                                                    (1 - enter) * 9 +
                                                    '%)',
                                            }}
                                        >
                                            <div className="fs-view">
                                                {view(
                                                    i,
                                                    progress(t, 0, beat * 5.5),
                                                )}
                                            </div>
                                        </div>
                                    </div>
                                );
                            }}
                        </Scene>
                    </div>
                </section>
            ))}
        </div>
    );
}
