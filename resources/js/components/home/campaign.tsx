import { Link } from '@inertiajs/react';
import {
    Check,
    FileText,
    Table2,
    Presentation,
    SquareMousePointer,
    ArrowUpRight,
} from 'lucide-react';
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

export function ToolOrbit() {
    return (
        <section className="strip rule pad" aria-label="Supported AI tools">
            <h2>
                Artfct works where <em>you already work.</em>
            </h2>
            <Scene name="tool rotation" duration={3.2} className="orbit">
                {(t) => {
                    const p = ease(progress(t, 0.45, 2.15));
                    const speed = Math.sin(Math.PI * p);

                    return (
                        <div className="orbit-track">
                            <div className="orbit-ring" />
                            <Mark />
                            <div className="names" data-rotating={speed > 0.02}>
                                {tools.map(([id, label, slug], i) => {
                                    const angle = (i / 6 + p) * 2 * Math.PI;

                                    return (
                                        <Link
                                            key={id}
                                            href={
                                                connect.show('connect-' + slug)
                                                    .url
                                            }
                                            style={{
                                                transform:
                                                    'translate(' +
                                                    -42 * Math.cos(angle) +
                                                    'cqw,' +
                                                    -36 * Math.sin(angle) +
                                                    'cqh)',
                                                filter:
                                                    speed > 0.05
                                                        ? 'blur(' +
                                                          speed * 1.9 +
                                                          'px)'
                                                        : undefined,
                                            }}
                                        >
                                            <AiToolIcon
                                                tool={id}
                                                size={24}
                                                className="orbit-icon"
                                            />
                                            <span
                                                style={{ opacity: 1 - speed }}
                                            >
                                                {label}
                                            </span>
                                        </Link>
                                    );
                                })}
                            </div>
                        </div>
                    );
                }}
            </Scene>
        </section>
    );
}

function Spec({ side, t }: { side: 'Product' | 'Engineering'; t: number }) {
    const product = side === 'Product';
    const edit = progress(t, 0.85, 0.32);
    const conflict = edit * (1 - ease(progress(t, 2.55, 0.55)));
    const corrected = progress(t, 3.48, beat);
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
                            ? 'Removed from scope'
                            : 'Product requirements'
                        : corrected === 1
                          ? 'Updated from the spec'
                          : edit === 1
                            ? 'Still planned for launch'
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
                    const shared = ease(progress(t, 2.45, beat));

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
                                        {t < 3.1
                                            ? 'Share with team'
                                            : t < 3.7
                                              ? 'Read latest spec'
                                              : 'Shared with team'}{' '}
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
                Share the revised spec in Artfct. Ask the next agent to read it
                and update the plan.
            </p>
            <p className="def">
                An artifact is a report, table, document or mockup your AI
                makes.
            </p>
        </section>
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
                const line = progress(t, 2.38, 0.64);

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
                            <span
                                style={{
                                    clipPath:
                                        'inset(0 ' +
                                        100 *
                                            (1 -
                                                ease(progress(t, 0.72, 0.78))) +
                                        '% 0 0)',
                                }}
                            >
                                Your agent makes it,
                            </span>{' '}
                            <span
                                style={{
                                    clipPath:
                                        'inset(0 ' +
                                        100 *
                                            (1 -
                                                ease(progress(t, 1.45, 0.85))) +
                                        '% 0 0)',
                                }}
                            >
                                Artfct{' '}
                                <em>
                                    keeps
                                    <svg
                                        viewBox="0 0 200 16"
                                        aria-hidden="true"
                                    >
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
                        </h2>
                    </>
                );
            }}
        </Scene>
    );
}
