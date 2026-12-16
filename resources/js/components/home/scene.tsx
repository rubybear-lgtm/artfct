import { Pause, Play, RotateCcw } from 'lucide-react';
import type { ReactNode } from 'react';
import { useEffect, useRef, useState, useSyncExternalStore } from 'react';

const reducedQuery = '(prefers-reduced-motion: reduce)';
function subscribeMotion(notify: () => void) {
    const media = window.matchMedia(reducedQuery);
    media.addEventListener('change', notify);

    return () => media.removeEventListener('change', notify);
}
export const beat = 60 / 130;
export function progress(t: number, start: number, duration: number) {
    return Math.min(1, Math.max(0, (t - start) / duration));
}

type Phase = 'idle' | 'playing' | 'paused' | 'finished';
type Props = {
    name: string;
    duration: number;
    className?: string;
    children: (elapsed: number) => ReactNode;
};

export function Scene({ name, duration, className = '', children }: Props) {
    const root = useRef<HTMLDivElement>(null);
    const enabled = useSyncExternalStore(
        subscribeMotion,
        () => !window.matchMedia(reducedQuery).matches,
        () => false,
    );
    const [phase, setPhase] = useState<Phase>('idle');
    const [time, setTime] = useState(duration);
    const [visible, setVisible] = useState(false);
    const clock = useRef<Animation | null>(null);

    useEffect(() => {
        const node = root.current!;
        let inView = false;
        const update = () => {
            const active = inView && !document.hidden;
            setVisible(active);

            if (active && enabled) {
                setPhase((current) =>
                    current === 'idle' ? 'playing' : current,
                );
            }
        };
        const observer = new IntersectionObserver(
            ([entry]) => {
                if (entry.intersectionRatio >= 0.5) {
                    inView = true;
                } else if (
                    !entry.isIntersecting ||
                    entry.intersectionRatio === 0
                ) {
                    inView = false;
                }

                update();
            },
            { threshold: [0, 0.01, 0.5] },
        );
        observer.observe(node);
        const nearby = new IntersectionObserver(
            ([entry]) => {
                if (entry.isIntersecting) {
                    node.dataset.near = 'true';
                    nearby.disconnect();
                }
            },
            { rootMargin: '600px 0px' },
        );
        nearby.observe(node);
        document.addEventListener('visibilitychange', update);
        const animation = node.animate([], duration * 1000);
        animation.pause();
        clock.current = animation;

        return () => {
            animation.cancel();
            observer.disconnect();
            nearby.disconnect();
            document.removeEventListener('visibilitychange', update);
        };
    }, [duration, enabled]);

    useEffect(() => {
        const animation = clock.current!;

        if (!enabled || !visible || phase !== 'playing') {
            return;
        }

        animation.play();
        let frame = 0;
        const tick = () => {
            const seconds = Number(animation.currentTime) / 1000;

            if (seconds >= duration || animation.playState === 'finished') {
                setTime(duration);
                setPhase('finished');

                return;
            }

            setTime(seconds);
            frame = requestAnimationFrame(tick);
        };
        frame = requestAnimationFrame(tick);

        return () => {
            cancelAnimationFrame(frame);
            animation.pause();
        };
    }, [phase, duration, enabled, visible]);

    const playing = phase === 'playing';
    const action = playing ? 'Pause' : phase === 'paused' ? 'Resume' : 'Replay';
    const Icon = playing ? Pause : phase === 'paused' ? Play : RotateCcw;
    function toggle() {
        if (phase === 'finished' || phase === 'idle') {
            clock.current!.currentTime = 0;
            setTime(0);
        }

        setPhase(playing ? 'paused' : 'playing');
    }

    return (
        <div
            ref={root}
            onFocus={(event) => {
                if (playing && !event.target.closest('.scene-control')) {
                    clock.current?.finish();
                }
            }}
            className={'motion-scene ' + className}
            data-state={
                !enabled ? 'finished' : playing && !visible ? 'paused' : phase
            }
        >
            {children(enabled ? time : duration)}
            {enabled && (
                <button
                    type="button"
                    className="scene-control"
                    aria-label={action + ' ' + name}
                    title={action + ' ' + name}
                    onClick={toggle}
                >
                    <Icon size={15} aria-hidden="true" strokeWidth={2.1} />
                </button>
            )}
        </div>
    );
}
