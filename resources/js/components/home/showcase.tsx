import {
    ArrowUpRight,
    Check,
    FileText,
    Search,
    ShoppingBag,
} from 'lucide-react';
import { useState } from 'react';
import { Scene, beat, progress } from './scene';

const finding = 'Shoppers first saw shipping fees at the last step.';

function rise(t: number, start: number) {
    const p = progress(t, start, beat);

    return { opacity: p, transform: `translateY(${22 * (1 - p) ** 3}px)` };
}

function Dashboard({ t }: { t: number }) {
    const mobile = progress(t, 3 * beat, beat);

    return (
        <>
            <strong>Checkout funnel</strong>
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

function Cart({ t }: { t: number }) {
    const [complete, setComplete] = useState(false);

    return (
        <>
            <strong>
                <ShoppingBag size={17} /> Your cart
            </strong>
            <div className="sc-cost">
                Subtotal <b>$42</b>
            </div>
            <div className="sc-cost" style={rise(t, 5 * beat)}>
                Shipping <b>$6</b>
            </div>
            <button
                type="button"
                onClick={() => setComplete(!complete)}
                aria-label={
                    complete
                        ? 'Done. Reset checkout prototype'
                        : 'Checkout · $48. Try prototype'
                }
                className="sc-action"
            >
                {complete ? (
                    <>
                        <Check size={16} /> Done
                    </>
                ) : (
                    'Checkout · $48'
                )}
            </button>
        </>
    );
}

function Slide({ t }: { t: number }) {
    const advance = progress(t, 7 * beat, beat);

    return (
        <>
            <small>Checkout review · 0{advance > 0.5 ? 2 : 1}</small>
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
                        ? 'Show the total first.'
                        : 'One last surprise.'}
                </em>
            </div>
        </>
    );
}

function Checkout({ t }: { t: number }) {
    const collect = progress(t, 10 * beat, beat * 1.5);
    const panels = [
        <Dashboard key="dashboard" t={t} />,
        <Cart key="cart" t={t} />,
        <Slide key="slides" t={t} />,
        <div key="report" className="sc-report" data-cited={t >= beat * 12}>
            <strong>Checkout research</strong>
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
                    Why did we move shipping costs into the cart?
                </strong>
                <p style={rise(t, beat * 11)}>
                    Shoppers were surprised by fees at the last step.
                </p>
                <span style={rise(t, beat * 12)}>
                    <FileText size={16} /> Source · Checkout research · v3
                </span>
            </div>
        </>
    );
}

export function ArtifactsDemo() {
    return (
        <section className="pad rule sc-exhibit" id="artifacts">
            <header>
                <div className="eyebrow">Artifacts</div>
                <h2>
                    One checkout. <em>Four artifacts.</em>
                </h2>
                <p className="lede">
                    Share a dashboard, a working prototype, a slide deck or a
                    report. Search your team’s artifacts and see the exact
                    version behind an answer.
                </p>
            </header>
            <Scene
                name="Checkout artifacts"
                duration={8}
                className="sc-checkout"
            >
                {(t) => <Checkout t={t} />}
            </Scene>
        </section>
    );
}

function Library({ t }: { t: number }) {
    const query = 'checkout'.slice(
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
                    ? 'Added Checkout research to this chat.'
                    : found
                      ? '1 result'
                      : 'Recently updated'}
            </small>
            <div className="sc-row">
                <strong>Checkout research</strong>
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
                    {finding} Show shipping costs in the cart.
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
            aria-label="A teammate previews checkout research, adds its reference to the chat, then asks their AI to read it and publish a slide deck."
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
                    Checkout research · v3
                </div>
                <div className="sc-prompt">
                    Read the report. Make a slide deck and share it with the
                    Product team.
                </div>
                <div className="sc-window" style={rise(t, 16 * beat)}>
                    <strong>
                        <img src="/favicon.svg" alt="" width={25} height={25} />
                        Checkout review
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
        <section className="pad rule sc-exhibit" id="plugin">
            <header>
                <div className="eyebrow">The Artfct plugin</div>
                <h2>
                    Your library, <em>right in chat.</em>
                </h2>
                <p className="lede">
                    Browse and preview artifacts in chats that support MCP Apps.
                    Where available, <b>Use in chat</b> adds a reference. Ask
                    your AI to read it and turn the research into a deck.
                </p>
                <a className="btn btn-ghost" href="#connect">
                    Connect your agent <span aria-hidden="true">↓</span>
                </a>
            </header>
            <Scene name="Plugin demo" duration={10} className="sc-plugin">
                {(t) => <Chat t={t} />}
            </Scene>
        </section>
    );
}
