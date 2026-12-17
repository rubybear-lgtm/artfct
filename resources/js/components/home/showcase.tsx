import { ArrowUpRight, Check, FileText, Search, UserPlus } from 'lucide-react';
import { useState } from 'react';
import { Scene, beat, progress } from './scene';

const finding = 'Teams finished setup faster when they started together.';

function rise(t: number, start: number) {
    const p = progress(t, start, beat);

    return { opacity: p, transform: `translateY(${22 * (1 - p) ** 3}px)` };
}

function Dashboard({ t }: { t: number }) {
    const mobile = progress(t, 3 * beat, beat);

    return (
        <>
            <strong>Signup funnel</strong>
            <div className="sc-filter">
                <span data-selected={!mobile}>All</span>
                <span data-selected={!!mobile}>Mobile</span>
            </div>
            <div className="sc-chart">
                {[100, 84, 68, 59, 46].map((h, i) => (
                    <i key={h} style={{ height: `${h - i * mobile * 5}%` }} />
                ))}
            </div>
        </>
    );
}

function Invite({ t }: { t: number }) {
    const [complete, setComplete] = useState(false);

    return (
        <>
            <strong>
                <UserPlus size={17} /> Prototype
            </strong>
            <div className="sc-cost">
                Team <b>Design</b>
            </div>
            <div className="sc-cost" style={rise(t, 5 * beat)}>
                Role <b>Editor</b>
            </div>
            <button
                type="button"
                onClick={() => setComplete(!complete)}
                aria-label={
                    complete
                        ? 'Reset invitation prototype'
                        : 'Invite teammate. Try prototype'
                }
                className="sc-action"
            >
                {complete ? (
                    <>
                        <Check size={16} /> Done
                    </>
                ) : (
                    'Send invite'
                )}
            </button>
        </>
    );
}

function Slide({ t }: { t: number }) {
    const advance = progress(t, 7 * beat, beat);

    return (
        <>
            <small>Launch deck · 0{advance > 0.5 ? 2 : 1}</small>
            <div className="sc-slide">
                <svg
                    viewBox="-50 -50 100 100"
                    aria-hidden="true"
                    style={{ transform: `rotate(${advance * 60}deg)` }}
                >
                    {Array.from({ length: 14 }, (_, i) => (
                        <ellipse
                            key={i}
                            cx="0"
                            cy="24"
                            rx="6"
                            ry="23"
                            transform={`rotate(${(i * 360) / 14})`}
                        />
                    ))}
                </svg>
                <em style={{ opacity: Math.abs(2 * advance - 1) }}>
                    {advance > 0.5
                        ? 'Invite the team first.'
                        : 'Working alone.'}
                </em>
            </div>
        </>
    );
}

function ProjectGallery({ t }: { t: number }) {
    const collect = progress(t, 10 * beat, beat * 1.5);
    const panels = [
        <Dashboard key="dashboard" t={t} />,
        <Invite key="invite" t={t} />,
        <Slide key="slides" t={t} />,
        <div key="report" className="sc-report" data-cited={t >= beat * 12}>
            <strong>User research</strong>
            <p>{finding}</p>
            <small>Research · v3</small>
        </div>,
    ];

    return (
        <>
            <div className="sc-gallery">
                {panels.map((panel, i) => {
                    const p = progress(t, (beat * (i + 1)) / 2, beat * 1.6);
                    const spread = 1 - (1 - p) ** 3;

                    return (
                        <div
                            key={panel.key}
                            className="sc-panel"
                            style={{
                                transform: `translate(calc(var(--dx) * ${1 - spread}),calc(var(--dy) * ${1 - spread})) rotate(${(i - 1.5) * 3 * spread * (1 - collect)}deg) scale(${1 + 0.08 * Math.sin(p * Math.PI) - 0.04 * collect})`,
                            }}
                        >
                            {panel}
                        </div>
                    );
                })}
            </div>
            <div className="sc-answer" style={rise(t, beat * 10)}>
                <strong>
                    <Search size={18} />
                    Why add invites during setup?
                </strong>
                <p style={rise(t, beat * 11)}>
                    Teams finished setup faster together.
                </p>
                <span style={rise(t, beat * 12)}>
                    <FileText size={16} /> Source · User research · v3
                </span>
            </div>
        </>
    );
}

export function ArtifactsDemo() {
    return (
        <div className="sticky-track">
            <section className="pad rule sc-exhibit" id="artifacts">
                <header>
                    <div className="eyebrow">Artifacts</div>
                    <h2>
                        One project. <em>Four ways to share it.</em>
                    </h2>
                    <p className="lede">
                        Turn research into a dashboard, a clickable prototype or
                        a presentation. Search across them and check the exact
                        report behind a decision.
                    </p>
                </header>
                <Scene
                    name="Project artifacts"
                    duration={8}
                    className="sc-checkout"
                >
                    {(t) => <ProjectGallery t={t} />}
                </Scene>
            </section>
        </div>
    );
}

function Library({ t }: { t: number }) {
    const query = 'research'.slice(
        0,
        Math.floor(progress(t, 3 * beat, 2 * beat) * 8),
    );
    const found = t >= 6 * beat;
    const preview = t >= 8 * beat;
    const added = t >= 11 * beat;

    return (
        <div className="sc-window" style={rise(t, beat)}>
            <strong>
                <img src="/favicon.svg" alt="" width={25} height={25} />
                Artfct library
            </strong>
            <small>Product team</small>
            <div className="sc-library-label">Search your library</div>
            <div className="sc-field">
                <span>{query}</span>
                <b className="sc-action">Search</b>
            </div>
            <small className={added ? 'sc-added' : ''}>
                {added
                    ? 'Added User research to this chat.'
                    : found
                      ? '1 result'
                      : 'Recently updated'}
            </small>
            <div className="sc-row">
                <strong>User research</strong>
                <div className="sc-actions">
                    <u>Open in Artfct</u>
                    <span>{preview ? 'Hide preview' : 'Preview text'}</span>
                    <span className={t >= 10 * beat ? 'sc-selected' : ''}>
                        Use in chat
                    </span>
                </div>
            </div>
            <div className="sc-excerpt">
                <p style={rise(t, 8 * beat)}>
                    {finding} Invite teammates during setup.
                </p>
                <div
                    className="sc-row"
                    style={{ opacity: 1 - progress(t, 6 * beat, beat) }}
                >
                    <strong>Launch page mockup</strong>
                </div>
            </div>
        </div>
    );
}

function Chat({ t }: { t: number }) {
    const switchAt = 13 * beat;
    const change = progress(t, switchAt, beat);

    return (
        <div
            className="sc-dialog"
            role="img"
            aria-label="A teammate previews user research, adds its reference to the chat, then asks their AI to read it and publish a slide deck."
        >
            <div
                style={{
                    opacity: 1 - change,
                    transform: `translateY(${-60 * change}px)`,
                }}
            >
                <div className="sc-prompt">Open my Artfct library.</div>
                <Library t={t} />
            </div>

            <div style={rise(t, switchAt)}>
                <div className="sc-reference">
                    <FileText size={17} />
                    User research · v3
                </div>
                <div className="sc-prompt">
                    Read the report. Make a slide deck and share it with the
                    Product team.
                </div>
                <div className="sc-window" style={rise(t, 16 * beat)}>
                    <strong>
                        <img src="/favicon.svg" alt="" width={25} height={25} />
                        Launch deck
                    </strong>
                    <small>Version 1</small>
                    <div className="sc-cover">
                        <Slide t={8 * beat} />
                    </div>
                    <div className="sc-actions">
                        <span className="sc-action">
                            Open in Artfct
                            <ArrowUpRight size={14} />
                        </span>
                        <span>Preview text</span>
                        <span>Use in chat</span>
                    </div>
                </div>
                <div className="sc-success" style={rise(t, 18 * beat)}>
                    <Check size={18} /> Shared with the Product team
                </div>
            </div>
        </div>
    );
}

export function PluginDemo() {
    return (
        <div className="sticky-track">
            <section className="pad rule sc-exhibit" id="plugin">
                <header>
                    <div className="eyebrow">The Artfct plugin</div>
                    <h2>
                        Your library, <em>right in chat.</em>
                    </h2>
                    <p className="lede">
                        Browse and preview artifacts in chats that support MCP
                        Apps. Where available, <b>Use in chat</b> adds a
                        reference. Ask your AI to read it and turn the research
                        into a deck.
                    </p>
                    <a className="btn btn-ghost" href="#connect">
                        Connect your agent <span aria-hidden="true">↓</span>
                    </a>
                </header>
                <Scene name="Plugin demo" duration={10} className="sc-plugin">
                    {(t) => <Chat t={t} />}
                </Scene>
            </section>
        </div>
    );
}
