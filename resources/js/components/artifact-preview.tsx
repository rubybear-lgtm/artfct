import { useEffect, useRef, useState } from 'react';

import { cn } from '@/lib/utils';

/** The fixed document width every preview scales down from. */
export const ARTIFACT_PREVIEW_DOCUMENT_WIDTH = 1024;

/** The fixed document height every preview scales down from (8:5). */
export const ARTIFACT_PREVIEW_DOCUMENT_HEIGHT = 640;

interface ArtifactPreviewProps {
    /** A session-authenticated preview URL from the page props. Never built here. */
    previewUrl: string;
    /** Describes the preview to assistive tech when it is meaningful content. */
    title: string;
    /** Hides the preview from assistive tech when it is pure decoration. */
    decorative?: boolean;
    className?: string;
}

/**
 * A lazy, non-interactive live preview of an artifact's actual HTML.
 *
 * The frame mounts once the preview comes near the viewport
 * (IntersectionObserver with a 400px margin) and stays mounted so scrolling
 * back and forth does not tear down and reload the iframe. It scales a fixed
 * 1024px-wide document down to the container width measured with a
 * ResizeObserver, clipped to an 8:5 window. Layout uses aspect-ratio so the
 * first paint does not jump from a 640px-tall guess (RUB-477). Sandboxed with
 * no permissions, no referrer, out of the tab order, and pointer-transparent,
 * so embedded content can never capture input or navigate the page.
 */
export function ArtifactPreview({
    previewUrl,
    title,
    decorative = false,
    className,
}: ArtifactPreviewProps) {
    const containerRef = useRef<HTMLDivElement | null>(null);
    const [nearViewport, setNearViewport] = useState(
        () => typeof IntersectionObserver === 'undefined',
    );
    const [scale, setScale] = useState(0);

    useEffect(() => {
        if (nearViewport) {
            return;
        }

        const node = containerRef.current;

        if (!node || typeof IntersectionObserver === 'undefined') {
            return;
        }

        const observer = new IntersectionObserver(
            (entries) => {
                for (const entry of entries) {
                    if (entry.target === node && entry.isIntersecting) {
                        setNearViewport(true);
                        observer.disconnect();
                        break;
                    }
                }
            },
            { rootMargin: '400px' },
        );

        observer.observe(node);

        return () => observer.disconnect();
    }, [nearViewport]);

    useEffect(() => {
        const node = containerRef.current;

        if (!node) {
            return;
        }

        const measure = () => {
            const nextScale =
                node.clientWidth / ARTIFACT_PREVIEW_DOCUMENT_WIDTH;

            setScale((previous) =>
                previous === nextScale ? previous : nextScale,
            );
        };

        measure();

        if (typeof ResizeObserver === 'undefined') {
            return;
        }

        const observer = new ResizeObserver(measure);

        observer.observe(node);

        return () => observer.disconnect();
    }, []);

    return (
        <div
            ref={containerRef}
            className={cn(
                'aspect-[8/5] w-full overflow-hidden bg-muted',
                className,
            )}
        >
            {nearViewport && scale > 0 ? (
                <div
                    aria-hidden={decorative ? true : undefined}
                    className="pointer-events-none origin-top-left"
                    style={{
                        width: ARTIFACT_PREVIEW_DOCUMENT_WIDTH,
                        height: ARTIFACT_PREVIEW_DOCUMENT_HEIGHT,
                        transform: `scale(${scale})`,
                    }}
                >
                    <iframe
                        src={previewUrl}
                        title={title}
                        loading="lazy"
                        sandbox=""
                        referrerPolicy="no-referrer"
                        tabIndex={-1}
                        aria-hidden={decorative ? true : undefined}
                        className="pointer-events-none h-full w-full border-0"
                    />
                </div>
            ) : (
                <div
                    aria-hidden="true"
                    className="h-full w-full animate-pulse bg-muted motion-reduce:animate-none"
                />
            )}
        </div>
    );
}
