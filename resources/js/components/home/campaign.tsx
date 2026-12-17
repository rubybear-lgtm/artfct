import { Link } from '@inertiajs/react';
import {
    Check,
    FileText,
    Table2,
    Presentation,
    SquareMousePointer,
    ArrowUpRight,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import type { CSSProperties } from 'react';
import { AiToolIcon } from '@/components/ai-tool-icon';
import connect from '@/routes/connect';
import { Scene, beat, progress } from './scene';

const tools = [
    ['claude', 'Claude', 'claude'],
    ['chatgpt', 'ChatGPT', 'chatgpt'],
    ['githubcopilot', 'GitHub Copilot', 'copilot'],
    ['cursor', 'Cursor', 'cursor'],
    ['hermes', 'Hermes Agent', 'hermes'],
    ['openclaw', 'OpenClaw', 'openclaw'],
] as const;

function ease(p: number) {
    return p * p * (3 - 2 * p);
}
function Mark() {
    return (
        <img
            className="campaign-mark"
            alt="Artfct"
            width="48"
            height="48"
            src="/favicon.svg"
        />
    );
}

const lerp = (from: number, to: number, k: number) => from + (to - from) * k;
const TILE = 40;

/**
 * A wheel that opens as the visitor scrolls. Only the Artfct mark shows at
 * first. The tools slide out from behind it and settle on a half circle that
 * grows with the scroll, each joined to the mark by a hairline.
 */
export function ToolOrbit() {
    const section = useRef<HTMLElement>(null);
    const stage = useRef<HTMLDivElement>(null);
    const [p, setP] = useState(1);
    const [size, setSize] = useState({ w: 0, h: 0 });

    useEffect(() => {
        const node = stage.current!;
        const measure = () =>
            setSize({ w: node.clientWidth, h: node.clientHeight });
        const observer = new ResizeObserver(measure);

        observer.observe(node);
        measure();

        return () => observer.disconnect();
    }, []);

    useEffect(() => {
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            return;
        }

        let target = 0;
        let shown = -1;
        let frame = 0;
        const read = () => {
            const rect = section.current!.getBoundingClientRect();
            const vh = window.innerHeight;

            target = Math.min(
                1,
                Math.max(0, (vh * 0.5 - rect.top) / (rect.height - (vh - 68))),
            );
        };
        const step = () => {
            shown = shown < 0 ? target : lerp(shown, target, 0.14);

            if (Math.abs(target - shown) < 0.0008) {
                shown = target;
            }

            setP(shown);
            frame = shown === target ? 0 : requestAnimationFrame(step);
        };
        const onScroll = () => {
            read();
            frame ||= requestAnimationFrame(step);
        };

        onScroll();
        window.addEventListener('scroll', onScroll, { passive: true });
        window.addEventListener('resize', onScroll);

        return () => {
            cancelAnimationFrame(frame);
            window.removeEventListener('scroll', onScroll);
            window.removeEventListener('resize', onScroll);
        };
    }, []);

    const { w, h } = size;
    const portrait = w < 560;
    const grow = ease(progress(p, 0.06, 0.8));
    const wordW = portrait ? 178 : 250;
    const wordH = portrait ? 56 : 76;
    const hubX = w / 2;
    const wheelR = Math.max(
        0,
        Math.min(w / 2 - (portrait ? 30 : 70), 460, h - 300),
    );
    const settled = (h - (wheelR + 210)) / 2 + wheelR + 20;
    const hubY = lerp(
        Math.min(96, wordH / 2 + 56),
        settled,
        ease(progress(p, 0, 0.5)),
    );
    const reach = Math.min(wheelR, Math.max(0, hubY - 78));
    const radius = reach * grow;
    const [from, to] = [-166, -14];
    const at = (deg: number, r = radius) => ({
        x: hubX + r * Math.cos((deg * Math.PI) / 180),
        y: hubY + r * Math.sin((deg * Math.PI) / 180),
    });
    const start = at(from);
    const end = at(to);
    const arc =
        'M' +
        start.x +
        ',' +
        start.y +
        ' A' +
        radius +
        ',' +
        radius +
        ' 0 0 1 ' +
        end.x +
        ',' +
        end.y;
    const items = tools.map((_, i) => {
        const deg = lerp(from, to, i / (tools.length - 1));
        const slide = ease(progress(p, 0.12 + i * 0.08, 0.34));
        const target = at(deg);

        return {
            slide,
            dx: Math.cos((deg * Math.PI) / 180),
            dy: Math.sin((deg * Math.PI) / 180),
            x: lerp(hubX, target.x, slide),
            y: lerp(hubY, target.y, slide),
        };
    });
    const ready = w > 0 && h > 0;

    return (
        <section
            ref={section}
            className="strip wheel rule pad"
            aria-label="Supported AI tools"
        >
            <div className="wheel-pin">
                <div
                    ref={stage}
                    className="wheel-stage"
                    data-portrait={portrait}
                    style={{ visibility: ready ? undefined : 'hidden' }}
                >
                    <svg
                        className="orbit-links"
                        width={w}
                        height={h}
                        viewBox={'0 0 ' + w + ' ' + h}
                        aria-hidden="true"
                    >
                        {radius > 2 && (
                            <path
                                d={arc}
                                pathLength="1"
                                strokeDasharray="1"
                                strokeDashoffset={
                                    1 - ease(progress(p, 0.12, 0.7))
                                }
                            />
                        )}
                        {items.map(({ x, y, slide }, i) => {
                            const dx = x - hubX;
                            const dy = y - hubY;
                            const d = Math.hypot(dx, dy);

                            if (d < 1) {
                                return null;
                            }

                            const ux = dx / d;
                            const uy = dy / d;
                            const inset = Math.min(
                                (wordW / 2 + 12) /
                                    Math.max(Math.abs(ux), 0.001),
                                (wordH / 2 + 10) /
                                    Math.max(Math.abs(uy), 0.001),
                            );
                            const out = TILE / 2 + 5;

                            if (d < inset + out + 8) {
                                return null;
                            }

                            return (
                                <line
                                    key={tools[i][0]}
                                    className="spoke"
                                    x1={hubX + ux * inset}
                                    y1={hubY + uy * inset}
                                    x2={x - ux * out}
                                    y2={y - uy * out}
                                    style={{ opacity: slide }}
                                />
                            );
                        })}
                    </svg>
                    <div className="names">
                        {tools.map(([id, label, slug], i) => (
                            <Link
                                key={id}
                                href={connect.show('connect-' + slug).url}
                                tabIndex={items[i].slide === 1 ? 0 : -1}
                                aria-label={label}
                                style={
                                    {
                                        left: items[i].x,
                                        top: items[i].y,
                                        opacity: Math.min(
                                            1,
                                            items[i].slide * 2.4,
                                        ),
                                        scale: String(
                                            0.6 + 0.4 * items[i].slide,
                                        ),
                                        '--dx': items[i].dx,
                                        '--dy': items[i].dy,
                                        pointerEvents:
                                            items[i].slide === 1
                                                ? undefined
                                                : 'none',
                                    } as CSSProperties
                                }
                            >
                                <span className="tile">
                                    <AiToolIcon
                                        tool={id}
                                        size={22}
                                        className="orbit-icon"
                                    />
                                </span>
                                <span
                                    className="tile-label"
                                    style={{
                                        opacity: ease(
                                            progress(items[i].slide, 0.7, 0.3),
                                        ),
                                    }}
                                >
                                    {label}
                                </span>
                            </Link>
                        ))}
                    </div>
                    <div
                        className="wheel-copy"
                        style={{
                            left: hubX,
                            top: hubY - wordH / 2,
                            fontSize: portrait ? 46 : 66,
                        }}
                    >
                        <h2>
                            <span
                                className="wordmark"
                                role="img"
                                aria-label="Artfct"
                                style={{ height: wordH }}
                            >
                                <Mark />
                                <span aria-hidden="true">rtfct</span>
                            </span>
                            <span className="wheel-sub">
                                works where <em>you already work.</em>
                            </span>
                        </h2>
                        <p
                            className="orbit-caption"
                            style={{ opacity: ease(progress(p, 0.55, 0.25)) }}
                        >
                            Connect each tool once. They all read and write the
                            same shared library, with sources.
                        </p>
                    </div>
                </div>
            </div>
        </section>
    );
}

function Spec({ side, t }: { side: 'Product' | 'Engineering'; t: number }) {
    const product = side === 'Product';
    const edit = progress(t, 0.36, 0.32);
    const conflict = edit * (1 - ease(progress(t, 3.12, 0.48)));
    const corrected = progress(t, 3.52, beat);
    const remove = product ? edit : corrected;
    const direction = product ? -1 : 1;

    return (
        <div
            className="spec-window"
            style={{
                transform:
                    'translateX(' +
                    direction * conflict * 3 +
                    '%) rotate(' +
                    direction * conflict * 1.7 +
                    'deg)',
            }}
        >
            <div className="spec-chrome">
                <AiToolIcon tool={product ? 'chatgpt' : 'claude'} size={22} />
                {side}
                <span>{product ? 'ChatGPT' : 'Claude'}</span>
            </div>
            <div className="spec-body">
                <div className="spec-title">
                    {product ? 'Weekly digest' : 'Build plan'}
                    <small>{remove === 1 ? 'v2' : 'v1'}</small>
                </div>
                <div className="spec-row">
                    <Check size={16} />
                    Email summary
                </div>
                <div
                    className="spec-row"
                    data-conflict={conflict > 0.2}
                    data-removed={remove === 1}
                >
                    <Check size={16} />
                    <span>
                        PDF attachment
                        <i style={{ transform: 'scaleX(' + remove + ')' }} />
                    </span>
                </div>
                <div className="spec-note" data-current={remove === 1}>
                    {product
                        ? edit === 1
                            ? 'PDF removed from v2'
                            : 'Product requirements'
                        : corrected === 1
                          ? 'PDF removed from plan'
                          : edit === 1
                            ? 'Still building the PDF'
                            : 'Engineering tasks'}
                </div>
            </div>
        </div>
    );
}

export function Problem() {
    return (
        <section className="problem rule pad">
            <h2>
                Your team works together.
                <br />
                <em>Why don’t your AI tools?</em>
            </h2>
            <Scene name="spec update" duration={5} className="spec-demo">
                {(t) => {
                    const shared = ease(progress(t, 2.18, beat));

                    return (
                        <div
                            className="spec-stage"
                            role="img"
                            aria-label="Product cuts the PDF attachment. Engineering still plans to build it until the team shares the revised specification in Artfct and asks Claude to update the plan."
                        >
                            <Spec side="Product" t={t} />
                            <Spec side="Engineering" t={t} />
                            <div
                                className="spec-bridge"
                                style={{
                                    opacity: shared,
                                    transform:
                                        'translateY(' +
                                        (1 - shared) * 16 +
                                        'px)',
                                }}
                            >
                                <Mark />
                                <div>
                                    <b>Weekly digest</b>
                                    <span>
                                        {t < 3.04
                                            ? 'Share revised spec'
                                            : t < 4.02
                                              ? 'Claude reads the spec'
                                              : 'Both plans match'}{' '}
                                        · v2
                                    </span>
                                </div>
                                <ArrowUpRight size={17} />
                            </div>
                        </div>
                    );
                }}
            </Scene>
            <p>
                Product dropped the PDF. Engineering still had the old spec.
                Sharing v2 in Artfct lets Claude update the build plan.
            </p>
            <p className="def">
                An artifact is a report, table, document or mockup your AI
                makes.
            </p>
        </section>
    );
}

export function Tagline({ t }: { t: number }) {
    const line = progress(t, 2.38, 0.64);

    return (
        <>
            <span
                style={{
                    clipPath:
                        'inset(0 ' +
                        100 * (1 - ease(progress(t, 0.72, 0.78))) +
                        '% 0 0)',
                }}
            >
                Your agent makes it,
            </span>{' '}
            <span
                style={{
                    clipPath:
                        'inset(0 ' +
                        100 * (1 - ease(progress(t, 1.45, 0.85))) +
                        '% 0 0)',
                }}
            >
                Artfct{' '}
                <em>
                    keeps
                    <svg viewBox="0 0 200 16" aria-hidden="true">
                        <path
                            d="M2 13 Q96 -3 198 12"
                            fill="none"
                            pathLength="1"
                            stroke="currentColor"
                            strokeWidth="3"
                            strokeLinecap="round"
                            strokeDasharray="1"
                            strokeDashoffset={1 - line}
                        />
                    </svg>
                </em>{' '}
                it.
            </span>
        </>
    );
}

export function ClosingTitle() {
    return (
        <Scene
            name="closing animation"
            duration={3.6}
            className="campaign-close"
        >
            {(t) => {
                const fold = ease(progress(t, 0.18, beat * 1.6));

                return (
                    <>
                        <div className="fold-mark" aria-hidden="true">
                            {[
                                FileText,
                                Table2,
                                Presentation,
                                SquareMousePointer,
                            ].map((Icon, i) => {
                                const delta = (i - 1.5) * (1 - fold);

                                return (
                                    <span
                                        key={i}
                                        style={{
                                            transform:
                                                'translate(' +
                                                delta * 65 +
                                                'px,' +
                                                Math.abs(delta) * -10 +
                                                'px) rotate(' +
                                                delta * 9 +
                                                'deg)',
                                            opacity: 1 - fold,
                                        }}
                                    >
                                        <Icon size={24} />
                                    </span>
                                );
                            })}
                            <div
                                style={{
                                    transform:
                                        'scale(' + (0.7 + 0.3 * fold) + ')',
                                    opacity: fold,
                                }}
                            >
                                <Mark />
                            </div>
                        </div>
                        <h2>
                            <Tagline t={t} />
                        </h2>
                    </>
                );
            }}
        </Scene>
    );
}
