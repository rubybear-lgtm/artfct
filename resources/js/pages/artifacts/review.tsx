import { Head, Link, router, usePage } from '@inertiajs/react';
import { ArrowLeft, ExternalLink } from 'lucide-react';
import { useState } from 'react';
import type { SubmitEvent } from 'react';
import { toast } from 'sonner';

import { AiToolIcon } from '@/components/ai-tool-icon';
import ArtifactComments from '@/components/artifact-comments';
import type { ArtifactComment } from '@/components/artifact-comments';
import { ReviewFrame } from '@/components/review-frame';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import ViewerLayout from '@/layouts/viewer-layout';
import type { Quote } from '@/lib/review-frame';
import { cn } from '@/lib/utils';
import artifacts from '@/routes/artifacts';
import review from '@/routes/artifacts/review';

type Tab = 'overview' | 'page' | 'comments';

interface ReviewState {
    id: string;
    question: string;
    state: 'open' | 'closed';
    outcome: string | null;
    closingNote: string | null;
    startedVersion: number;
    label: 'open' | 'approved' | 'changes_requested' | 'unreviewed';
    labelNote: string | null;
    starterName: string | null;
    isStarter: boolean;
}

interface Seat {
    id: number;
    label: string;
    joined: boolean;
    removed: boolean;
    isAuthor: boolean;
    app: string | null;
    saysItIs: string | null;
    monitoring: string;
    verdict: {
        verdict: 'approve' | 'changes' | 'comment';
        summary: string;
        version: number;
        stale: boolean;
    } | null;
}

interface PageComment {
    id: number;
    parent_id: number | null;
    from_seat: boolean;
    body: string;
    author: string | null;
    agent: string | null;
    seat: string | null;
    app: string | null;
    version: number | null;
    blocking: boolean;
    quote: string | null;
    outdated: boolean;
    anchor: {
        quote: string;
        prefix: string | null;
        suffix: string | null;
    } | null;
    resolved: boolean;
    created_at: string | null;
}

interface Activity {
    type: string;
    at: string | null;
    seat: string | null;
    version: number | null;
    verdict: string | null;
    approver: string | null;
}

interface VersionDiff {
    from: number;
    to: number;
    status: 'unchanged' | 'changed' | 'too_large' | 'unavailable';
    segments: {
        op: 'equal' | 'added' | 'removed' | 'gap';
        text: string;
    }[];
}

interface Props {
    team: { name: string; slug: string };
    artifact: {
        id: string;
        title: string | null;
        version: number;
        versionCount: number;
    };
    outline: { level: number; text: string }[];
    review: ReviewState | null;
    seats: Seat[];
    comments: PageComment[];
    activity: Activity[];
    signoffs: {
        name: string | null;
        version: number;
        approvedAt: string | null;
    }[];
    canManageSeats: boolean;
    canApprove: boolean;
    viewerSignedOff: boolean;
    invites: Record<string, string>;
    frameUrl?: string;
    canClose: boolean;
    canEditNote: boolean;
    versionDiff?: VersionDiff | null;
}

const LABELS: Record<ReviewState['label'], string> = {
    open: 'Open',
    approved: 'Approved',
    changes_requested: 'Changes requested',
    unreviewed: 'Not reviewed',
};

const OUTCOMES: { value: 'proceed' | 'revise' | 'dropped'; label: string }[] = [
    { value: 'proceed', label: 'Proceed' },
    { value: 'revise', label: 'Revise' },
    { value: 'dropped', label: 'Dropped' },
];

const VERDICTS: Record<string, string> = {
    approve: 'Approves',
    changes: 'Requests changes',
    comment: 'Commented',
};

const ACTIVITY: Record<string, string> = {
    'review.started': 'Review started',
    'review.joined': 'Seat joined',
    'review.submitted': 'Verdict sent',
    'review.approved': 'Approved',
    'review.closed': 'Review closed',
    'review.stale': 'Verdicts went stale',
};

function activityLine(item: Activity): string {
    const base = ACTIVITY[item.type] ?? item.type;

    if (item.type === 'review.stale') {
        return `${base} on v${item.version}`;
    }

    if (item.type === 'review.approved') {
        return `${base} v${item.version}${item.approver ? ` by ${item.approver}` : ''}`;
    }

    if (item.type === 'review.submitted') {
        const verdict = item.verdict
            ? (VERDICTS[item.verdict] ?? item.verdict)
            : 'Verdict';

        return `${item.seat ?? 'A seat'}: ${verdict.toLowerCase()} on v${item.version}`;
    }

    return item.seat ? `${base}: ${item.seat}` : base;
}

function seatStatus(seat: Seat): string {
    if (seat.removed) {
        return 'Removed';
    }

    if (seat.verdict) {
        const verdict = VERDICTS[seat.verdict.verdict];
        const stale = seat.verdict.stale ? ' (older version)' : '';

        return `${verdict} on v${seat.verdict.version}${stale}`;
    }

    return seat.joined ? 'Joined, no verdict yet' : 'Not joined yet';
}

function copyText(text: string): void {
    navigator.clipboard.writeText(text).then(
        () => toast.success('Invite copied. Paste it into another agent.'),
        () => toast.error('Could not copy the invite.'),
    );
}

export default function ArtifactReview({
    team,
    artifact,
    outline,
    review: current,
    seats,
    comments,
    activity,
    signoffs,
    canManageSeats,
    canApprove,
    viewerSignedOff,
    invites,
    frameUrl,
    canClose,
    canEditNote,
    versionDiff,
}: Props) {
    const [tab, setTab] = useState<Tab>('overview');
    const [busy, setBusy] = useState(false);
    const [body, setBody] = useState('');
    // Set only by the reader's click on "Comment on selection".
    const [quote, setQuote] = useState<Quote | null>(null);
    // The frame keeps the URL it first loaded with. A later full visit mints a
    // new link, and swapping it in would reload the page the reviewer is reading.
    const [frameSrc] = useState(frameUrl);
    const [outcome, setOutcome] = useState<
        'proceed' | 'revise' | 'dropped' | ''
    >('');
    const [closingNote, setClosingNote] = useState('');
    const [noteDraft, setNoteDraft] = useState(current?.closingNote ?? '');
    const [seatLabel, setSeatLabel] = useState('');
    const [question, setQuestion] = useState('');
    const [seatLines, setSeatLines] = useState('');
    const errors = usePage().props.errors as Record<string, string> | undefined;
    const error =
        errors?.review ??
        errors?.body ??
        errors?.label ??
        errors?.question ??
        errors?.seats;
    const closed = current?.state === 'closed';
    const inviteIds = Object.keys(invites);
    const firstOpenInvite =
        inviteIds.find((id) =>
            seats.find((seat) => String(seat.id) === id && !seat.joined),
        ) ?? inviteIds[0];
    const artifactName = artifact.title ?? 'Untitled artifact';
    const comment: ArtifactComment[] = comments.map((item) => ({
        id: item.id,
        parent_id: item.parent_id,
        author: item.author,
        agent: item.agent,
        body: item.body,
        created_at: item.created_at ?? '',
        resolved: item.resolved,
        review: item.from_seat
            ? {
                  seat: item.seat,
                  app: item.app,
                  version: item.version,
                  blocking: item.blocking,
                  quote: item.quote,
                  outdated: item.outdated,
              }
            : null,
    }));

    const run = (action: () => void) => {
        setBusy(true);
        action();
    };
    const done = () => setBusy(false);

    const submitComment = (requestChanges: boolean) => {
        if (body.trim() === '' || busy) {
            return;
        }

        run(() =>
            router.post(
                review.comments.store.url(artifact.id),
                {
                    body,
                    request_changes: requestChanges,
                    quote: quote?.quote,
                    quote_prefix: quote?.prefix,
                    quote_suffix: quote?.suffix,
                },
                {
                    preserveScroll: true,
                    onSuccess: () => {
                        setBody('');
                        setQuote(null);
                    },
                    onFinish: done,
                },
            ),
        );
    };

    const attachQuote = (selected: Quote) => {
        setQuote(selected);
        const composer = document.getElementById('review-comment');
        composer?.scrollIntoView({ behavior: 'smooth', block: 'center' });
        composer?.focus({ preventScroll: true });
    };

    const approve = () =>
        run(() =>
            router.post(
                review.approve.url(artifact.id),
                {},
                {
                    preserveScroll: true,
                    onSuccess: () =>
                        toast.success(`Approved v${artifact.version}.`),
                    onFinish: done,
                },
            ),
        );

    const closeReview = (event: SubmitEvent) => {
        event.preventDefault();

        if (outcome === '' || busy) {
            return;
        }

        run(() =>
            router.post(
                review.close.url(artifact.id),
                { outcome, closing_note: closingNote },
                {
                    preserveScroll: true,
                    onSuccess: () => toast.success('Review closed.'),
                    onFinish: done,
                },
            ),
        );
    };

    const saveNote = (event: SubmitEvent) => {
        event.preventDefault();

        if (busy) {
            return;
        }

        run(() =>
            router.post(
                review.note.url(artifact.id),
                { closing_note: noteDraft },
                {
                    preserveScroll: true,
                    onSuccess: () => toast.success('Closing note saved.'),
                    onFinish: done,
                },
            ),
        );
    };

    const startReview = (event: SubmitEvent) => {
        event.preventDefault();
        const seatNames = seatLines
            .split('\n')
            .map((line) => line.trim())
            .filter(Boolean);

        run(() =>
            router.post(
                review.start.url(artifact.id),
                { question, seats: seatNames },
                {
                    preserveScroll: true,
                    onFinish: done,
                },
            ),
        );
    };

    const addSeat = (event: SubmitEvent) => {
        event.preventDefault();

        if (seatLabel.trim() === '') {
            return;
        }

        run(() =>
            router.post(
                review.seats.store.url(artifact.id),
                { label: seatLabel },
                {
                    preserveScroll: true,
                    onSuccess: () => setSeatLabel(''),
                    onFinish: done,
                },
            ),
        );
    };

    const removeSeat = (seat: Seat) =>
        run(() =>
            router.delete(
                review.seats.remove.url({
                    artifactId: artifact.id,
                    seatId: seat.id,
                }),
                {
                    preserveScroll: true,
                    onFinish: done,
                },
            ),
        );

    const resetSeat = (seat: Seat) =>
        run(() =>
            router.post(
                review.seats.reset.url({
                    artifactId: artifact.id,
                    seatId: seat.id,
                }),
                {},
                {
                    preserveScroll: true,
                    onFinish: done,
                },
            ),
        );

    return (
        <ViewerLayout>
            <Head title={`Review: ${artifactName}`} />
            <header className="flex flex-wrap items-center gap-3 border-b border-border bg-background px-4 py-3">
                <Link
                    href={artifacts.show.url(artifact.id)}
                    className="inline-flex min-h-11 items-center gap-1.5 text-sm text-muted-foreground hover:text-foreground"
                >
                    <ArrowLeft className="size-4" aria-hidden="true" />
                    Back to artifact
                </Link>
                <div className="min-w-0 flex-1">
                    <p className="truncate text-base font-medium">
                        {artifactName}
                    </p>
                    <p className="text-xs text-muted-foreground">
                        {team.name} · v{artifact.version}
                        {current && ` · ${LABELS[current.label]}`}
                        {current?.labelNote && ` · ${current.labelNote}`}
                    </p>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    {current?.isStarter && firstOpenInvite && (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            className="min-h-11"
                            onClick={() => copyText(invites[firstOpenInvite])}
                        >
                            Copy invite
                        </Button>
                    )}
                    {current && !closed && (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            className="min-h-11"
                            onClick={() =>
                                document
                                    .getElementById('review-composer')
                                    ?.scrollIntoView({ behavior: 'smooth' })
                            }
                        >
                            Review
                        </Button>
                    )}
                    {current && (
                        <Button
                            type="button"
                            size="sm"
                            className="min-h-11"
                            disabled={!canApprove || busy}
                            onClick={approve}
                        >
                            {viewerSignedOff
                                ? 'Approved by you'
                                : `Approve v${artifact.version}`}
                        </Button>
                    )}
                </div>
            </header>

            <div className="min-h-0 flex-1 overflow-y-auto">
                <div className="mx-auto grid w-full max-w-6xl gap-8 px-4 py-6 lg:grid-cols-[minmax(0,1fr)_300px]">
                    <main className="min-w-0">
                        {error && (
                            <Alert variant="destructive" className="mb-4">
                                {error}
                            </Alert>
                        )}

                        {!current && (
                            <section
                                aria-label="Start a review"
                                className="max-w-xl"
                            >
                                <h2 className="text-xl font-normal">
                                    No review yet
                                </h2>
                                <p className="mt-2 text-sm text-muted-foreground">
                                    Ask the question you want answered, then
                                    name one seat per reviewer. Each seat gets
                                    an invite to paste into an agent.
                                </p>
                                <form
                                    className="mt-4 flex flex-col gap-3"
                                    onSubmit={startReview}
                                >
                                    <label className="flex flex-col gap-1 text-sm">
                                        Question
                                        <textarea
                                            value={question}
                                            onChange={(event) =>
                                                setQuestion(event.target.value)
                                            }
                                            rows={2}
                                            maxLength={1000}
                                            className="rounded-md border border-border bg-transparent p-2 text-base"
                                        />
                                    </label>
                                    <label className="flex flex-col gap-1 text-sm">
                                        Seats, one per line
                                        <textarea
                                            value={seatLines}
                                            onChange={(event) =>
                                                setSeatLines(event.target.value)
                                            }
                                            rows={4}
                                            className="rounded-md border border-border bg-transparent p-2 text-base"
                                        />
                                    </label>
                                    <Button
                                        type="submit"
                                        className="min-h-11 self-start"
                                        disabled={busy}
                                    >
                                        Start review
                                    </Button>
                                </form>
                            </section>
                        )}

                        {current && tab === 'overview' && (
                            <section
                                aria-label="Overview"
                                className="max-w-2xl"
                            >
                                <TabBar tab={tab} onChange={setTab} />
                                <h2 className="mt-6 text-xl font-normal">
                                    {current.question}
                                </h2>
                                <p className="mt-2 text-sm text-muted-foreground">
                                    Started by{' '}
                                    {current.starterName ?? 'a team member'} on
                                    v{current.startedVersion}.
                                </p>
                                {current.labelNote && (
                                    <p className="mt-2 text-sm">
                                        {current.labelNote}
                                    </p>
                                )}
                                {closed && (
                                    <div className="mt-2 text-sm">
                                        <p>
                                            This review is closed
                                            {current.outcome
                                                ? `: ${OUTCOME_LABELS[current.outcome] ?? current.outcome}`
                                                : ''}
                                            .
                                        </p>
                                        {current.closingNote && (
                                            <p className="mt-1 whitespace-pre-line text-muted-foreground">
                                                {current.closingNote}
                                            </p>
                                        )}
                                        {canEditNote && (
                                            <form
                                                aria-label="Edit closing note"
                                                className="mt-3 flex max-w-xl flex-col gap-3"
                                                onSubmit={saveNote}
                                            >
                                                <label className="flex flex-col gap-1 text-sm">
                                                    Closing note
                                                    <textarea
                                                        value={noteDraft}
                                                        onChange={(event) =>
                                                            setNoteDraft(
                                                                event.target
                                                                    .value,
                                                            )
                                                        }
                                                        rows={3}
                                                        maxLength={2000}
                                                        disabled={busy}
                                                        className="rounded-md border border-border bg-transparent p-2 text-base"
                                                    />
                                                </label>
                                                <p className="text-sm text-muted-foreground">
                                                    Search shows the saved note
                                                    for this page. The outcome
                                                    and the closed state do not
                                                    change.
                                                </p>
                                                <Button
                                                    type="submit"
                                                    variant="outline"
                                                    className="min-h-11 self-start"
                                                    disabled={busy}
                                                >
                                                    Save closing note
                                                </Button>
                                            </form>
                                        )}
                                    </div>
                                )}
                                <h3 className="mt-8 text-sm font-medium tracking-wide text-muted-foreground uppercase">
                                    Approvals
                                </h3>
                                {signoffs.length === 0 ? (
                                    <p className="mt-2 text-sm">
                                        No one has approved this page yet.
                                    </p>
                                ) : (
                                    <ul className="mt-2 divide-y divide-border">
                                        {signoffs.map((signoff) => (
                                            <li
                                                key={`${signoff.name}-${signoff.version}`}
                                                className="py-2 text-sm"
                                            >
                                                {signoff.name ?? 'Someone'}{' '}
                                                approved v{signoff.version}
                                            </li>
                                        ))}
                                    </ul>
                                )}
                                {versionDiff && (
                                    <VersionChanges diff={versionDiff} />
                                )}
                                {canClose && !closed && (
                                    <section
                                        aria-label="Close review"
                                        className="mt-8"
                                    >
                                        <h3 className="text-sm font-medium tracking-wide text-muted-foreground uppercase">
                                            Close review
                                        </h3>
                                        <p className="mt-2 text-sm text-muted-foreground">
                                            Closing records how the review ended
                                            and stops new verdicts. It is not
                                            approval.
                                        </p>
                                        <form
                                            className="mt-3 flex max-w-xl flex-col gap-3"
                                            onSubmit={closeReview}
                                        >
                                            <fieldset className="flex flex-wrap gap-4 text-sm">
                                                <legend className="mb-2 text-sm">
                                                    Outcome
                                                </legend>
                                                {OUTCOMES.map((option) => (
                                                    <label
                                                        key={option.value}
                                                        className="flex min-h-11 items-center gap-2"
                                                    >
                                                        <input
                                                            type="radio"
                                                            name="outcome"
                                                            value={option.value}
                                                            checked={
                                                                outcome ===
                                                                option.value
                                                            }
                                                            onChange={() =>
                                                                setOutcome(
                                                                    option.value,
                                                                )
                                                            }
                                                            disabled={busy}
                                                        />
                                                        {option.label}
                                                    </label>
                                                ))}
                                            </fieldset>
                                            <label className="flex flex-col gap-1 text-sm">
                                                Closing note (optional)
                                                <textarea
                                                    value={closingNote}
                                                    onChange={(event) =>
                                                        setClosingNote(
                                                            event.target.value,
                                                        )
                                                    }
                                                    rows={3}
                                                    maxLength={2000}
                                                    disabled={busy}
                                                    className="rounded-md border border-border bg-transparent p-2 text-base"
                                                />
                                            </label>
                                            <Button
                                                type="submit"
                                                variant="outline"
                                                className="min-h-11 self-start"
                                                disabled={
                                                    outcome === '' || busy
                                                }
                                            >
                                                Close review
                                            </Button>
                                        </form>
                                    </section>
                                )}
                                {outline.length > 0 && (
                                    <div className="mt-8">
                                        <OutlineSection outline={outline} />
                                    </div>
                                )}
                            </section>
                        )}

                        {current && tab === 'page' && (
                            <section aria-label="Page" className="max-w-5xl">
                                <TabBar tab={tab} onChange={setTab} />
                                <div className="mt-6 grid gap-6 lg:grid-cols-[minmax(0,1fr)_220px]">
                                    {frameSrc ? (
                                        <ReviewFrame
                                            src={frameSrc}
                                            title={`Page: ${artifactName}`}
                                            anchors={comments.flatMap((item) =>
                                                item.anchor && !item.resolved
                                                    ? [item.anchor]
                                                    : [],
                                            )}
                                            canComment={!closed}
                                            onQuote={attachQuote}
                                        />
                                    ) : (
                                        <p className="text-sm">
                                            The page cannot be shown here.
                                        </p>
                                    )}
                                    <div className="min-w-0">
                                        {outline.length > 0 && (
                                            <OutlineSection outline={outline} />
                                        )}
                                        <a
                                            href={artifacts.show.url(
                                                artifact.id,
                                            )}
                                            className="mt-6 inline-flex min-h-11 items-center gap-1.5 text-sm underline-offset-4 hover:underline"
                                        >
                                            Open the page
                                            <ExternalLink
                                                className="size-3.5"
                                                aria-hidden="true"
                                            />
                                        </a>
                                    </div>
                                </div>
                                <div className="mt-8 max-w-2xl">
                                    <ArtifactComments
                                        artifactId={artifact.id}
                                        comments={comment}
                                        showComposer={false}
                                        resolveFrom="review"
                                        className="mt-0 max-w-none border-t-0 pt-0"
                                    />
                                </div>
                            </section>
                        )}

                        {current && tab === 'comments' && (
                            <section
                                aria-label="Comments and activity"
                                className="max-w-2xl"
                            >
                                <TabBar tab={tab} onChange={setTab} />
                                <div className="mt-6">
                                    <ArtifactComments
                                        artifactId={artifact.id}
                                        comments={comment}
                                        showComposer={false}
                                        resolveFrom="review"
                                        className="mt-0 max-w-none border-t-0 pt-0"
                                    />
                                </div>
                                <h3 className="mt-8 text-sm font-medium tracking-wide text-muted-foreground uppercase">
                                    Activity
                                </h3>
                                {activity.length === 0 ? (
                                    <p className="mt-2 text-sm">Nothing yet.</p>
                                ) : (
                                    <ul className="mt-2 divide-y divide-border">
                                        {activity.map((item, index) => (
                                            <li
                                                key={`${item.type}-${index}`}
                                                className="py-2 text-sm"
                                            >
                                                {activityLine(item)}
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </section>
                        )}
                    </main>

                    {current && (
                        <aside
                            aria-label="Reviewers"
                            className="min-w-0 space-y-8"
                        >
                            <section>
                                <h2 className="text-sm font-medium tracking-wide text-muted-foreground uppercase">
                                    Reviewers
                                </h2>
                                {seats.length === 0 ? (
                                    <p className="mt-2 text-sm">
                                        No seats yet.
                                    </p>
                                ) : (
                                    <ul className="mt-2 divide-y divide-border">
                                        {seats
                                            .filter(
                                                (seat) =>
                                                    !seat.removed ||
                                                    canManageSeats,
                                            )
                                            .map((seat) => (
                                                <li
                                                    key={seat.id}
                                                    className={cn(
                                                        'py-3 text-sm',
                                                        seat.removed &&
                                                            'opacity-60',
                                                    )}
                                                >
                                                    <div className="flex items-center gap-2">
                                                        <AiToolIcon
                                                            tool={seat.app}
                                                            size={16}
                                                        />
                                                        <span className="font-medium">
                                                            {seat.label}
                                                        </span>
                                                        {seat.isAuthor && (
                                                            <span className="text-xs text-muted-foreground">
                                                                Starter
                                                            </span>
                                                        )}
                                                    </div>
                                                    <p className="mt-1 text-xs text-muted-foreground">
                                                        {seatStatus(seat)}
                                                    </p>
                                                    {seat.saysItIs && (
                                                        <p className="text-xs text-muted-foreground">
                                                            Says it is{' '}
                                                            {seat.saysItIs}
                                                        </p>
                                                    )}
                                                    {canManageSeats &&
                                                        !seat.removed && (
                                                            <div className="mt-2 flex flex-wrap gap-2">
                                                                {invites[
                                                                    String(
                                                                        seat.id,
                                                                    )
                                                                ] && (
                                                                    <Button
                                                                        type="button"
                                                                        variant="ghost"
                                                                        size="sm"
                                                                        className="min-h-11"
                                                                        onClick={() =>
                                                                            copyText(
                                                                                invites[
                                                                                    String(
                                                                                        seat.id,
                                                                                    )
                                                                                ],
                                                                            )
                                                                        }
                                                                    >
                                                                        Copy
                                                                        invite
                                                                    </Button>
                                                                )}
                                                                <Button
                                                                    type="button"
                                                                    variant="ghost"
                                                                    size="sm"
                                                                    className="min-h-11"
                                                                    disabled={
                                                                        busy ||
                                                                        closed
                                                                    }
                                                                    onClick={() =>
                                                                        resetSeat(
                                                                            seat,
                                                                        )
                                                                    }
                                                                >
                                                                    Reset
                                                                </Button>
                                                                <Button
                                                                    type="button"
                                                                    variant="ghost"
                                                                    size="sm"
                                                                    className="min-h-11"
                                                                    disabled={
                                                                        busy ||
                                                                        closed
                                                                    }
                                                                    onClick={() =>
                                                                        removeSeat(
                                                                            seat,
                                                                        )
                                                                    }
                                                                >
                                                                    Remove
                                                                </Button>
                                                            </div>
                                                        )}
                                                </li>
                                            ))}
                                    </ul>
                                )}
                                {canManageSeats && !closed && (
                                    <form
                                        className="mt-4 flex gap-2"
                                        onSubmit={addSeat}
                                    >
                                        <input
                                            value={seatLabel}
                                            onChange={(event) =>
                                                setSeatLabel(event.target.value)
                                            }
                                            maxLength={80}
                                            aria-label="Seat name"
                                            placeholder="Seat name"
                                            className="min-h-11 min-w-0 flex-1 rounded-md border border-border bg-transparent px-2 text-base"
                                        />
                                        <Button
                                            type="submit"
                                            variant="outline"
                                            className="min-h-11"
                                            disabled={busy}
                                        >
                                            Add seat
                                        </Button>
                                    </form>
                                )}
                            </section>

                            <section
                                id="review-composer"
                                aria-label="Your review"
                            >
                                <h2 className="text-sm font-medium tracking-wide text-muted-foreground uppercase">
                                    Your review
                                </h2>
                                <form
                                    className="mt-3 flex flex-col gap-2"
                                    onSubmit={(event) => {
                                        event.preventDefault();
                                        submitComment(false);
                                    }}
                                >
                                    {quote && (
                                        <div className="border-l-2 border-primary pl-2 text-sm">
                                            <p className="text-xs text-muted-foreground">
                                                Commenting on
                                            </p>
                                            <blockquote className="max-h-24 overflow-y-auto break-words italic">
                                                {quote.quote}
                                            </blockquote>
                                            <button
                                                type="button"
                                                className="min-h-11 text-xs underline underline-offset-4"
                                                onClick={() => setQuote(null)}
                                            >
                                                Remove quote
                                            </button>
                                        </div>
                                    )}
                                    <textarea
                                        id="review-comment"
                                        value={body}
                                        onChange={(event) =>
                                            setBody(event.target.value)
                                        }
                                        rows={4}
                                        maxLength={4000}
                                        disabled={closed || busy}
                                        aria-label="Review comment"
                                        placeholder="Write a comment or what needs to change"
                                        className="rounded-md border border-border bg-transparent p-2 text-base"
                                    />
                                    <div className="flex flex-wrap gap-2">
                                        <Button
                                            type="submit"
                                            variant="outline"
                                            className="min-h-11"
                                            disabled={closed || busy}
                                        >
                                            Comment
                                        </Button>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            className="min-h-11"
                                            disabled={closed || busy}
                                            onClick={() => submitComment(true)}
                                        >
                                            Request changes
                                        </Button>
                                    </div>
                                </form>
                            </section>
                        </aside>
                    )}
                </div>
            </div>
        </ViewerLayout>
    );
}

const OUTCOME_LABELS: Record<string, string> = {
    proceed: 'Proceed',
    revise: 'Revise',
    dropped: 'Dropped',
};

/**
 * The words added and removed since the version this reviewer last acted on.
 * The text is React text throughout: the page's words are untrusted data and
 * are never parsed as HTML.
 */
function VersionChanges({ diff }: { diff: VersionDiff }) {
    return (
        <section
            aria-label="Changes since the version you reviewed"
            className="mt-8"
        >
            <h3 className="text-sm font-medium tracking-wide text-muted-foreground uppercase">
                Changes since v{diff.from}
            </h3>
            {diff.status === 'unchanged' && (
                <p className="mt-2 text-sm">
                    No text has changed since v{diff.from}.
                </p>
            )}
            {diff.status === 'too_large' && (
                <p className="mt-2 text-sm text-muted-foreground">
                    This page or its change is too large to compare here.
                </p>
            )}
            {diff.status === 'unavailable' && (
                <p className="mt-2 text-sm text-muted-foreground">
                    v{diff.from} could not be read, so no comparison is shown.
                </p>
            )}
            {diff.status === 'changed' && (
                <p className="mt-2 text-sm leading-relaxed break-words">
                    {diff.segments.map((segment, index) => {
                        if (segment.op === 'added') {
                            return (
                                <ins
                                    key={index}
                                    className="rounded-sm bg-primary/10 no-underline"
                                >
                                    {segment.text}{' '}
                                </ins>
                            );
                        }

                        if (segment.op === 'removed') {
                            return (
                                <del
                                    key={index}
                                    className="text-muted-foreground"
                                >
                                    {segment.text}{' '}
                                </del>
                            );
                        }

                        if (segment.op === 'gap') {
                            return (
                                <span
                                    key={index}
                                    className="text-muted-foreground"
                                >
                                    …{' '}
                                </span>
                            );
                        }

                        return <span key={index}>{segment.text} </span>;
                    })}
                </p>
            )}
            <p className="mt-2 text-xs text-muted-foreground">
                Added text is highlighted. Removed text is struck through.
            </p>
        </section>
    );
}

function OutlineSection({
    outline,
}: {
    outline: { level: number; text: string }[];
}) {
    return (
        <>
            <h3 className="text-sm font-medium tracking-wide text-muted-foreground uppercase">
                Sections
            </h3>
            <ol className="mt-2 space-y-1 text-sm">
                {outline.map((heading, index) => (
                    <li
                        key={`${heading.text}-${index}`}
                        className={cn(
                            heading.level === 1 ? 'font-medium' : '',
                            heading.level === 3
                                ? 'pl-4 text-muted-foreground'
                                : heading.level === 2
                                  ? 'pl-2'
                                  : '',
                        )}
                    >
                        {heading.text}
                    </li>
                ))}
            </ol>
        </>
    );
}

function TabBar({ tab, onChange }: { tab: Tab; onChange: (tab: Tab) => void }) {
    const tabs: { id: Tab; label: string }[] = [
        { id: 'overview', label: 'Overview' },
        { id: 'page', label: 'Page' },
        { id: 'comments', label: 'Comments and activity' },
    ];

    return (
        <nav
            aria-label="Review sections"
            className="flex flex-wrap gap-1 border-b border-border"
        >
            {tabs.map((item) => (
                <button
                    key={item.id}
                    type="button"
                    aria-pressed={tab === item.id}
                    onClick={() => onChange(item.id)}
                    className={cn(
                        'min-h-11 border-b-2 px-3 text-sm',
                        tab === item.id
                            ? 'border-foreground font-medium'
                            : 'border-transparent text-muted-foreground hover:text-foreground',
                    )}
                >
                    {item.label}
                </button>
            ))}
        </nav>
    );
}
