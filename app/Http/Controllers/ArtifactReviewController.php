<?php

namespace App\Http\Controllers;

use App\Contracts\ArtifactContentSource;
use App\Enums\ReviewOutcome;
use App\Models\ArtifactComment;
use App\Models\Review;
use App\Models\Team;
use App\Models\User;
use App\Services\Artifacts\ArtifactFrameUrl;
use App\Services\Artifacts\ArtifactIdShape;
use App\Services\Artifacts\SignedInArtifactLookup;
use App\Services\Reviews\ArtifactSnapshot;
use App\Services\Reviews\ReviewActor;
use App\Services\Reviews\ReviewException;
use App\Services\Reviews\ReviewPageProps;
use App\Services\Reviews\ReviewService;
use App\Services\Reviews\ReviewVersionDiff;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * The review page (RUB-714), reached from an artifact's page by signed-in team
 * members who can open that artifact. Every rule is in ReviewService; this
 * resolves access the way the artifact viewer does, then hands over.
 */
final class ArtifactReviewController extends Controller
{
    public function __construct(
        private readonly ReviewService $reviews,
        private readonly SignedInArtifactLookup $lookup,
        private readonly ReviewPageProps $pageProps,
        private readonly ArtifactFrameUrl $frames,
        private readonly ReviewVersionDiff $versionDiff,
    ) {}

    public function show(Request $request, string $artifactId, ArtifactContentSource $content): InertiaResponse
    {
        [$user, $team, $artifact] = $this->member($request, $artifactId);
        $snapshot = $this->snapshot($artifactId, $artifact);
        $actor = $this->actor($user);

        try {
            $review = $this->reviews->findForArtifact($team, $actor, $artifactId);
        } catch (ReviewException) {
            $review = null;
        }

        $html = $content->fetch($team->slug, $artifactId)['html'] ?? null;
        $props = $this->pageProps->build($team, $user, $actor, $snapshot, $artifact, $html, $review);

        // The diff fetches one past version from the Worker, so it is a closure too:
        // only the loads that ask for it pay for it (RUB-719).
        $props['versionDiff'] = function () use ($user, $team, $review, $snapshot, $html): ?array {
            return $review === null || $html === null
                ? null
                : $this->versionDiff->forReviewer($review, $user, $snapshot, $team->slug, $html);
        };

        // The frame is a prop closure, so only a full load mints a signed link;
        // partial reloads (comments, seats, approval) never do.
        // `artfct_review` asks the Worker to add the highlight script (RUB-718).
        $props['frameUrl'] = function () use ($request, $user, $team, $artifactId, $artifact): string {
            $url = $this->frames->forMember($request, $user, $team, $artifactId, null, $artifact['sharing'] ?? null);

            return $url.(str_contains($url, '?') ? '&' : '?').'artfct_review=1';
        };

        return Inertia::render('artifacts/review', $props);
    }

    public function start(Request $request, string $artifactId): RedirectResponse
    {
        [$user, $team, $artifact] = $this->member($request, $artifactId);
        $validated = $request->validate([
            'question' => ['required', 'string', 'max:'.ReviewService::MAX_QUESTION_LENGTH],
            'seats' => ['required', 'array', 'min:1', 'max:'.ReviewService::MAX_SEATS],
            'seats.*' => ['required', 'string', 'max:'.ReviewService::MAX_SEAT_LABEL_LENGTH],
        ]);

        return $this->act($artifactId, fn () => $this->reviews->start(
            $team,
            $this->actor($user),
            $this->snapshot($artifactId, $artifact),
            $validated['question'],
            array_values($validated['seats']),
            (string) Str::uuid(),
        ));
    }

    public function storeSeat(Request $request, string $artifactId): RedirectResponse
    {
        [$user, $team, $artifact] = $this->member($request, $artifactId);
        $validated = $request->validate(['label' => ['required', 'string', 'max:'.ReviewService::MAX_SEAT_LABEL_LENGTH]]);

        return $this->act($artifactId, function () use ($team, $user, $artifact, $artifactId, $validated): void {
            $this->reviews->addSeat($this->currentReview($team, $user, $artifactId), $this->actor($user), $this->snapshot($artifactId, $artifact), $validated['label']);
        });
    }

    public function removeSeat(Request $request, string $artifactId, int $seatId): RedirectResponse
    {
        [$user, $team, $artifact] = $this->member($request, $artifactId);

        return $this->act($artifactId, function () use ($team, $user, $artifact, $artifactId, $seatId): void {
            $this->reviews->removeSeat($this->currentReview($team, $user, $artifactId), $this->actor($user), $this->snapshot($artifactId, $artifact), $seatId);
        });
    }

    public function resetSeat(Request $request, string $artifactId, int $seatId): RedirectResponse
    {
        [$user, $team, $artifact] = $this->member($request, $artifactId);

        return $this->act($artifactId, function () use ($team, $user, $artifact, $artifactId, $seatId): void {
            $this->reviews->resetSeat($this->currentReview($team, $user, $artifactId), $this->actor($user), $this->snapshot($artifactId, $artifact), $seatId);
        });
    }

    public function storeComment(Request $request, string $artifactId, ArtifactContentSource $content): RedirectResponse
    {
        [$user, $team, $artifact] = $this->member($request, $artifactId);
        $validated = $request->validate([
            'body' => ['required', 'string', 'max:'.ArtifactComment::MAX_BODY_LENGTH],
            'request_changes' => ['sometimes', 'boolean'],
            // The same limits as add_artifact_comment. The browser builds these
            // from what the page frame said, so they are only ever text.
            'quote' => ['nullable', 'string', 'max:1000'],
            'quote_prefix' => ['nullable', 'string', 'max:200'],
            'quote_suffix' => ['nullable', 'string', 'max:200'],
        ]);
        $quote = $validated['quote'] ?? null;
        $html = $quote === null ? null : ($content->fetch($team->slug, $artifactId)['html'] ?? null);

        return $this->act($artifactId, function () use ($team, $user, $artifact, $artifactId, $validated, $quote, $html): void {
            $comment = $this->reviews->commentOnPage(
                $this->currentReview($team, $user, $artifactId),
                $this->actor($user),
                $this->snapshot($artifactId, $artifact),
                $validated['body'],
                (bool) ($validated['request_changes'] ?? false),
                $quote,
                $validated['quote_prefix'] ?? null,
                $validated['quote_suffix'] ?? null,
                $html === null ? null : ReviewService::pageText($html),
            );

            if ($quote !== null && $comment->quote === null) {
                Inertia::flash('toast', ['type' => 'info', 'message' => 'That text cannot be anchored, so your comment is on the whole page.']);
            }
        });
    }

    public function close(Request $request, string $artifactId): RedirectResponse
    {
        [$user, $team, $artifact] = $this->member($request, $artifactId);
        $validated = $request->validate([
            'outcome' => ['required', Rule::enum(ReviewOutcome::class)],
            'closing_note' => ['nullable', 'string', 'max:2000'],
        ]);

        return $this->act($artifactId, function () use ($team, $user, $artifact, $artifactId, $validated): void {
            $this->reviews->close(
                $this->currentReview($team, $user, $artifactId),
                $this->actor($user),
                $this->snapshot($artifactId, $artifact),
                ReviewOutcome::from($validated['outcome']),
                $validated['closing_note'] ?? null,
            );
        });
    }

    /** Edits the closing note of a closed review; the outcome and the closed state stay (RUB-717). */
    public function editNote(Request $request, string $artifactId): RedirectResponse
    {
        [$user, $team, $artifact] = $this->member($request, $artifactId);
        $validated = $request->validate([
            'closing_note' => ['nullable', 'string', 'max:2000'],
        ]);

        return $this->act($artifactId, function () use ($team, $user, $artifact, $artifactId, $validated): void {
            $this->reviews->editClosingNote(
                $this->currentReview($team, $user, $artifactId),
                $this->actor($user),
                $this->snapshot($artifactId, $artifact),
                $validated['closing_note'] ?? null,
            );
        });
    }

    public function approve(Request $request, string $artifactId): RedirectResponse
    {
        [$user, $team, $artifact] = $this->member($request, $artifactId);

        return $this->act($artifactId, function () use ($team, $user, $artifact, $artifactId): void {
            $this->reviews->signOff(
                $this->currentReview($team, $user, $artifactId),
                $this->actor($user, signedInBrowser: true),
                $this->snapshot($artifactId, $artifact),
            );
        });
    }

    /**
     * The signed-in member and the artifact they may open, or a 404. The same
     * rule the artifact viewer uses: a team they are not in is never asked.
     *
     * @return array{0: User, 1: Team, 2: array<string, mixed>}
     */
    private function member(Request $request, string $artifactId): array
    {
        abort_unless(ArtifactIdShape::isPermanent($artifactId), 404);

        /** @var User $user */
        $user = $request->user();
        $found = $this->lookup->find($user, $artifactId);

        abort_if($found === null, 404);

        [$team, $artifact] = $found;
        Gate::authorize('view', $team);

        return [$user, $team, $artifact];
    }

    private function currentReview(Team $team, User $user, string $artifactId): Review
    {
        return $this->reviews->findForArtifact($team, $this->actor($user), $artifactId);
    }

    /** @param  array<string, mixed>  $artifact */
    private function snapshot(string $artifactId, array $artifact): ArtifactSnapshot
    {
        return new ArtifactSnapshot(
            artifactId: $artifactId,
            version: (int) ($artifact['version'] ?? 1),
            title: $artifact['title'] ?? null,
        );
    }

    private function actor(User $user, bool $signedInBrowser = false): ReviewActor
    {
        return new ReviewActor(
            userId: $user->id,
            actorId: "user:{$user->id}",
            clientName: null,
            signedInBrowser: $signedInBrowser,
        );
    }

    /** Runs a rule and returns to the page, with its refusal shown on the page. */
    private function act(string $artifactId, callable $work): RedirectResponse
    {
        try {
            $work();
        } catch (ReviewException $exception) {
            return back()->withErrors(['review' => $exception->getMessage()]);
        }

        return redirect()->route('artifacts.review', ['artifactId' => $artifactId]);
    }
}
