import { useEffect, useRef, useState } from 'react';

import { Button } from '@/components/ui/button';
import { parseFrameMessage } from '@/lib/review-frame';
import type { Quote } from '@/lib/review-frame';

interface Props {
    src: string;
    title: string;
    /** Quoted passages to highlight. The server sends only text the page has. */
    anchors: { quote: string; prefix: string | null; suffix: string | null }[];
    canComment: boolean;
    onQuote: (quote: Quote) => void;
}

/**
 * The reviewed page on its isolated origin. It highlights quoted comments and
 * offers to comment on what the reader selects. A message from the frame only
 * ever fills that offer: attaching the quote, and posting, are clicks here.
 */
export function ReviewFrame({
    src,
    title,
    anchors,
    canComment,
    onQuote,
}: Props) {
    const frame = useRef<HTMLIFrameElement>(null);
    // Counts the frame's "ready" messages, so a reloaded page is sent the quotes again.
    const [ready, setReady] = useState(0);
    const [selection, setSelection] = useState<Quote | null>(null);
    const origin = new URL(src, window.location.href).origin;
    const quotes = JSON.stringify(anchors);

    useEffect(() => {
        const onMessage = (event: MessageEvent) => {
            const source = frame.current?.contentWindow;

            if (!source || event.source !== source || event.origin !== origin) {
                return;
            }

            const message = parseFrameMessage(event.data);

            if (message?.type === 'ready') {
                setReady((count) => count + 1);
                setSelection(null);
            } else if (message?.type === 'selection') {
                setSelection(message.selection);
            }
        };

        window.addEventListener('message', onMessage);

        return () => window.removeEventListener('message', onMessage);
    }, [origin]);

    useEffect(() => {
        if (ready > 0) {
            frame.current?.contentWindow?.postMessage(
                { type: 'artfct:review-quotes', quotes: JSON.parse(quotes) },
                origin,
            );
        }
    }, [ready, quotes, origin]);

    return (
        <div className="flex min-w-0 flex-col gap-2">
            {ready > 0 && canComment && (
                // A fixed height, so the page does not move under a drag.
                <div
                    className="flex h-11 items-center gap-3 text-sm"
                    data-testid="review-selection"
                >
                    {selection ? (
                        <>
                            <p className="min-w-0 flex-1 truncate italic">
                                “{selection.quote}”
                            </p>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                className="min-h-11 shrink-0"
                                onClick={() => {
                                    onQuote(selection);
                                    setSelection(null);
                                }}
                            >
                                Comment on selection
                            </Button>
                        </>
                    ) : (
                        <p className="text-muted-foreground">
                            Select text on the page to comment on it.
                        </p>
                    )}
                </div>
            )}
            <iframe
                ref={frame}
                src={src}
                title={title}
                sandbox="allow-scripts allow-same-origin allow-popups allow-forms"
                referrerPolicy="no-referrer"
                data-testid="review-frame"
                className="h-[70vh] min-h-96 w-full rounded-md border border-border bg-paper"
            />
        </div>
    );
}
