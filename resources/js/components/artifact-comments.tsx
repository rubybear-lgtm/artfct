import { router } from '@inertiajs/react';
import { useState } from 'react';
import { toast } from 'sonner';

import { AiToolIcon } from '@/components/ai-tool-icon';
import LocalDate from '@/components/local-date';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import comments from '@/routes/artifacts/comments';

export interface ArtifactComment {
    id: number;
    parent_id: number | null;
    author: string | null;
    agent: string | null;
    body: string;
    created_at: string;
    resolved: boolean;
    /** Set on a comment a review seat filed: the seat, its app, the quote it anchors to. */
    review?: ArtifactCommentReview | null;
}

export interface ArtifactCommentReview {
    seat: string | null;
    app: string | null;
    version: number | null;
    blocking: boolean;
    quote: string | null;
    outdated: boolean;
}

interface Props {
    artifactId: string;
    comments: ArtifactComment[];
    className?: string;
    /** False hides the general composer, for pages with their own. */
    showComposer?: boolean;
    /** Where replying and resolving return the reader: 'review' keeps them on the review page. */
    resolveFrom?: 'review';
}

type PendingAction =
    | { kind: 'comment' }
    | { kind: 'reply'; rootId: number }
    | { kind: 'resolve'; commentId: number };

function authorLabel(comment: ArtifactComment): string {
    const name = comment.author ?? 'Someone';

    return comment.agent ? `${name} via ${comment.agent}` : name;
}

/** A discussion under the artifact: threads, replies, and resolve. */
export default function ArtifactComments({
    artifactId,
    comments: items,
    className,
    showComposer = true,
    resolveFrom,
}: Props) {
    const [body, setBody] = useState('');
    const [replyTo, setReplyTo] = useState<number | null>(null);
    const [replies, setReplies] = useState<Record<number, string>>({});
    const [pending, setPending] = useState<PendingAction | null>(null);

    const roots = items.filter((comment) => comment.parent_id === null);
    const repliesTo = (id: number) =>
        items.filter((comment) => comment.parent_id === id);

    const busy = pending !== null;

    const post = (
        text: string,
        parentId: number | null,
        action: PendingAction,
        done: () => void,
    ) => {
        if (text.trim() === '' || busy) {
            return;
        }

        setPending(action);
        router.post(
            comments.store.url(artifactId),
            { body: text, parent_id: parentId, from: resolveFrom },
            {
                only: ['comments'],
                preserveScroll: true,
                preserveState: true,
                onSuccess: done,
                onError: () =>
                    toast.error(
                        'Could not post your comment. Check it and try again.',
                    ),
                onFinish: () => setPending(null),
            },
        );
    };

    const toggleResolved = (comment: ArtifactComment) => {
        if (busy) {
            return;
        }

        setPending({ kind: 'resolve', commentId: comment.id });
        router.patch(
            comments.resolve.url({ artifactId, commentId: comment.id }),
            { resolved: !comment.resolved, from: resolveFrom },
            {
                only: ['comments'],
                preserveScroll: true,
                preserveState: true,
                onFinish: () => setPending(null),
            },
        );
    };

    return (
        <section
            aria-label="Comments"
            data-testid="artifact-comments"
            className={cn(
                'mx-auto mt-8 w-full max-w-3xl border-t border-border pt-6',
                className,
            )}
        >
            <h2 className="text-lg font-normal">Comments</h2>

            {roots.length === 0 && (
                <p className="mt-2 text-sm text-muted-foreground">
                    No comments yet.
                </p>
            )}

            <ul className="mt-4 divide-y divide-border">
                {roots.map((root) => (
                    <li
                        key={root.id}
                        className={`py-4 ${root.resolved ? 'opacity-60' : ''}`}
                    >
                        {[root, ...repliesTo(root.id)].map((comment) => (
                            <div key={comment.id} className="mb-3 last:mb-0">
                                <p className="text-xs text-muted-foreground">
                                    {authorLabel(comment)}
                                    <LocalDate
                                        value={comment.created_at}
                                        prefix=" · "
                                    />
                                </p>
                                {comment.review && (
                                    <ReviewNote review={comment.review} />
                                )}
                                <p className="mt-0.5 text-sm whitespace-pre-wrap">
                                    {comment.body}
                                </p>
                            </div>
                        ))}

                        <div className="mt-2 flex flex-wrap gap-3">
                            <button
                                type="button"
                                className="inline-flex min-h-11 items-center text-base text-muted-foreground underline-offset-4 hover:text-foreground hover:underline disabled:opacity-50"
                                disabled={busy}
                                onClick={() =>
                                    setReplyTo(
                                        replyTo === root.id ? null : root.id,
                                    )
                                }
                            >
                                Reply
                            </button>
                            <button
                                type="button"
                                className="inline-flex min-h-11 items-center text-base text-muted-foreground underline-offset-4 hover:text-foreground hover:underline disabled:opacity-50"
                                disabled={busy}
                                onClick={() => toggleResolved(root)}
                            >
                                {root.resolved ? 'Reopen' : 'Resolve'}
                            </button>
                        </div>

                        {replyTo === root.id && (
                            <form
                                className="mt-3 flex flex-col gap-2"
                                onSubmit={(event) => {
                                    event.preventDefault();
                                    post(
                                        replies[root.id] ?? '',
                                        root.id,
                                        { kind: 'reply', rootId: root.id },
                                        () => {
                                            setReplies((current) => {
                                                const next = { ...current };
                                                delete next[root.id];

                                                return next;
                                            });
                                            setReplyTo(null);
                                        },
                                    );
                                }}
                            >
                                <textarea
                                    value={replies[root.id] ?? ''}
                                    onChange={(event) =>
                                        setReplies((current) => ({
                                            ...current,
                                            [root.id]: event.target.value,
                                        }))
                                    }
                                    maxLength={4000}
                                    rows={2}
                                    aria-label="Reply"
                                    disabled={busy}
                                    className="w-full rounded-md border border-border bg-transparent p-2 text-base"
                                />
                                <div>
                                    <Button
                                        type="submit"
                                        size="sm"
                                        className="min-h-11"
                                        disabled={busy}
                                    >
                                        Reply
                                    </Button>
                                </div>
                            </form>
                        )}
                    </li>
                ))}
            </ul>

            {showComposer && (
                <form
                    className="mt-4 flex flex-col gap-2"
                    onSubmit={(event) => {
                        event.preventDefault();
                        post(body, null, { kind: 'comment' }, () =>
                            setBody(''),
                        );
                    }}
                >
                    <textarea
                        value={body}
                        onChange={(event) => setBody(event.target.value)}
                        maxLength={4000}
                        rows={3}
                        aria-label="Add a comment"
                        placeholder="Add a comment"
                        disabled={busy}
                        className="w-full rounded-md border border-border bg-transparent p-2 text-base"
                    />
                    <div>
                        <Button
                            type="submit"
                            size="sm"
                            className="min-h-11"
                            disabled={busy}
                        >
                            Comment
                        </Button>
                    </div>
                </form>
            )}
        </section>
    );
}

/** The seat, its app, and the quote a review comment is anchored to. */
function ReviewNote({ review }: { review: ArtifactCommentReview }) {
    return (
        <div className="mb-1 text-xs text-muted-foreground">
            <p className="flex items-center gap-1.5">
                <AiToolIcon tool={review.app} size={14} />
                <span>{review.seat ?? 'Reviewer'}</span>
                {review.version !== null && <span>· v{review.version}</span>}
                {review.blocking && <span>· Blocking</span>}
                {review.outdated && (
                    <span className="rounded border border-border px-1.5 py-0.5 text-[11px] tracking-wide uppercase">
                        Outdated
                    </span>
                )}
            </p>
            {review.quote && (
                <blockquote className="mt-1 border-l-2 border-border pl-2 text-sm text-foreground/80 italic">
                    {review.quote}
                </blockquote>
            )}
        </div>
    );
}
