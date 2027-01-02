/*
 * The review page's messages with its page frame (RUB-718). The frame shows
 * untrusted content that shares a window with the highlight script, so it can
 * send anything at all. Nothing here is trusted beyond "some text of this
 * shape": it is shown to the person, who decides whether to attach it.
 */

export interface Quote {
    quote: string;
    prefix: string;
    suffix: string;
}

export type FrameMessage =
    | { type: 'ready' }
    | { type: 'selection'; selection: Quote | null };

const MAX_QUOTE = 1000;
const MAX_CONTEXT = 200;

function text(value: unknown, max: number): value is string {
    return typeof value === 'string' && value.length <= max;
}

export function parseFrameMessage(data: unknown): FrameMessage | null {
    if (typeof data !== 'object' || data === null) {
        return null;
    }

    const message = data as { type?: unknown; selection?: unknown };

    if (message.type === 'artfct:review-ready') {
        return { type: 'ready' };
    }

    if (message.type !== 'artfct:review-selection') {
        return null;
    }

    if (message.selection === null) {
        return { type: 'selection', selection: null };
    }

    if (typeof message.selection !== 'object') {
        return null;
    }

    const { quote, prefix, suffix } = message.selection as Record<
        string,
        unknown
    >;

    if (
        !text(quote, MAX_QUOTE) ||
        quote.trim() === '' ||
        !text(prefix, MAX_CONTEXT) ||
        !text(suffix, MAX_CONTEXT)
    ) {
        return null;
    }

    return { type: 'selection', selection: { quote, prefix, suffix } };
}
