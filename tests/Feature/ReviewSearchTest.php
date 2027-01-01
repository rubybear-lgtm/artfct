<?php

use App\Contracts\ArtifactDirectory;
use App\Enums\Plan;
use App\Enums\ReviewOutcome;
use App\Enums\TeamRole;
use App\Jobs\IndexReviewNotesJob;
use App\Models\ArtifactIndexEntry;
use App\Models\Review;
use App\Models\Team;
use App\Models\User;
use App\Services\Artifacts\FakeArtifactDirectory;
use App\Services\Auth\OrgJwtService;
use App\Services\Indexing\EmbeddingsContract;
use App\Services\Indexing\IndexingService;
use App\Services\Indexing\RealEmbeddings;
use App\Services\Indexing\VectorChunk;
use App\Services\Indexing\VectorIndexContract;
use App\Services\Reviews\ArtifactSnapshot;
use App\Services\Reviews\ReviewActor;
use App\Services\Reviews\ReviewException;
use App\Services\Reviews\ReviewService;
use App\Services\Search\SearchResult;
use App\Services\Search\SearchService;
use App\Services\WorkerEvents\ArtifactDeletedHandler;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * RUB-717 / spec 45 "Search": status and filter on results, who approved which
 * version, and the closing note indexed on close and on edit.
 */

const RS_ARTIFACT = 'rs00000000001';

const RS_OTHER_ARTIFACT = 'rs00000000002';

function rsSeedArtifact(Team $team, string $id = RS_ARTIFACT, int $version = 1, array $overrides = []): void
{
    /** @var FakeArtifactDirectory $directory */
    $directory = app(ArtifactDirectory::class);
    $directory->seedArtifact(array_merge([
        'id' => $id,
        'org_id' => $team->slug,
        'user_id' => 1,
        'owner_user_id' => null,
        'sharing' => 'team',
        'title' => 'Rollout plan',
        'version' => $version,
        'content_hash' => md5($id.$version),
        'created_at' => now()->subDay()->toIso8601String(),
        'updated_at' => now()->toIso8601String(),
        'revoked_at' => null,
        'provenance' => ['agent' => 'cursor', 'repo_url' => null, 'commit_sha' => null],
    ], $overrides));
    $directory->seedVersions($id, [['version' => $version, 'created_at' => now()->toIso8601String()]], $version);
}

/** Publishes the next version of an artifact in the directory. */
function rsPublish(Team $team, int $version, string $id = RS_ARTIFACT): void
{
    rsSeedArtifact($team, $id, $version);
}

/** The page text as the index holds it, tagged with the version it was written against. */
function rsIndexPage(Team $team, string $text, int $textVersion, string $id = RS_ARTIFACT): void
{
    app(VectorIndexContract::class)->upsertChunks($team->slug, $id, [
        new VectorChunk(
            text: $text,
            vector: app(EmbeddingsContract::class)->embed([$text])[0],
            artifactId: $id,
            orgId: $team->slug,
            createdAt: now()->toIso8601String(),
            agent: 'cursor',
            repoUrl: null,
            commitSha: null,
            source: VectorChunk::SOURCE_PAGE,
            sourceVersion: $textVersion,
        ),
    ]);
}

function rsSnapshot(int $version = 1, string $id = RS_ARTIFACT): ArtifactSnapshot
{
    return new ArtifactSnapshot($id, $version, 'Rollout plan');
}

function rsBrowserActor(User $user): ReviewActor
{
    return new ReviewActor($user->id, "user:{$user->id}", null, signedInBrowser: true);
}

function rsStart(Team $team, User $starter, int $version = 1, string $id = RS_ARTIFACT): Review
{
    return app(ReviewService::class)->start(
        $team,
        new ReviewActor($starter->id, "user:{$starter->id}"),
        rsSnapshot($version, $id),
        'Is the rollout plan ready?',
        ['Claude seat'],
        'start-'.$id.'-'.$starter->id,
    );
}

/** @return list<SearchResult> */
function rsSearch(Team $team, User $viewer, string $query = 'pricing page', array $filters = []): array
{
    return app(SearchService::class)->search($team, $query, $filters, 10, actor: (string) $viewer->id);
}

/** @param  list<SearchResult>  $results */
function rsFind(array $results, string $artifactId): ?SearchResult
{
    foreach ($results as $result) {
        if ($result->id === $artifactId) {
            return $result;
        }
    }

    return null;
}

/** Indexed closing-note chunks of one artifact, as stored. */
function rsNoteChunks(Team $team, string $artifactId = RS_ARTIFACT): array
{
    return array_values(array_filter(
        app(VectorIndexContract::class)->allVectorsForOrg($team->slug),
        fn (VectorChunk $chunk): bool => $chunk->artifactId === $artifactId && $chunk->source === VectorChunk::SOURCE_CLOSING_NOTE,
    ));
}

beforeEach(function () {
    config([
        'services.worker.base_url' => 'https://worker.test',
        'indexing.enabled' => true,
    ]);
    configureSigning(testSigningKey());
    configureArtifactLinks();

    $this->team = Team::factory()->create(['plan' => Plan::Team]);
    $this->starter = memberOfTeam($this->team, TeamRole::Member);
    rsSeedArtifact($this->team);
    rsIndexPage($this->team, 'Rollout plan for the pricing page.', 1);
});

test('a version approved earlier never reads as approved once a newer version exists', function () {
    $review = rsStart($this->team, $this->starter);
    app(ReviewService::class)->signOff($review, rsBrowserActor($this->starter), rsSnapshot(1));

    $approved = rsFind(rsSearch($this->team, $this->starter), RS_ARTIFACT);
    expect($approved->review['status'])->toBe('approved');

    rsPublish($this->team, 2);
    $current = rsFind(rsSearch($this->team, $this->starter), RS_ARTIFACT);

    expect($current->review['status'])->not->toBe('approved')
        ->and($current->review['note'])->toBe('v1 approved, v2 not reviewed')
        ->and($current->review['approved_version'])->toBe(1);
});

test('approval is read from the current version even when the index still holds an older text', function () {
    rsPublish($this->team, 2);
    $review = rsStart($this->team, $this->starter, version: 2);
    app(ReviewService::class)->signOff($review, rsBrowserActor($this->starter), rsSnapshot(2));

    $result = rsFind(rsSearch($this->team, $this->starter), RS_ARTIFACT);

    expect($result->version)->toBe(2)
        ->and($result->review['status'])->toBe('approved')
        ->and($result->textVersion)->toBe(1);
});

test('a result names who approved which version and when, and the version its text came from', function () {
    $approver = memberOfTeam($this->team, TeamRole::Member);
    $review = rsStart($this->team, $this->starter);
    app(ReviewService::class)->signOff($review, rsBrowserActor($approver), rsSnapshot(1));

    $result = rsFind(rsSearch($this->team, $this->starter), RS_ARTIFACT);

    expect($result->review['approvals'])->toHaveCount(1)
        ->and($result->review['approvals'][0])->toMatchArray(['name' => $approver->name, 'version' => 1])
        ->and($result->review['approvals'][0]['approved_at'])->toBeString()
        ->and($result->textVersion)->toBe(1)
        ->and($result->textSource)->toBe(VectorChunk::SOURCE_PAGE);
});

test('the status filter keeps only the results with that status', function () {
    rsSeedArtifact($this->team, RS_OTHER_ARTIFACT, 1, ['title' => 'Pricing sheet']);
    rsIndexPage($this->team, 'Pricing sheet for the pricing page.', 1, RS_OTHER_ARTIFACT);
    rsSeedArtifact($this->team, 'rs00000000003', 1, ['title' => 'Pricing notes']);
    rsIndexPage($this->team, 'Pricing notes for the pricing page.', 1, 'rs00000000003');

    $review = rsStart($this->team, $this->starter);
    app(ReviewService::class)->signOff($review, rsBrowserActor($this->starter), rsSnapshot(1));
    rsStart($this->team, $this->starter, 1, RS_OTHER_ARTIFACT);

    $ids = fn (array $results): array => array_map(fn (SearchResult $result): string => $result->id, $results);

    expect($ids(rsSearch($this->team, $this->starter, filters: ['review_status' => 'approved'])))->toBe([RS_ARTIFACT])
        ->and($ids(rsSearch($this->team, $this->starter, filters: ['review_status' => 'open'])))->toBe([RS_OTHER_ARTIFACT])
        ->and($ids(rsSearch($this->team, $this->starter, filters: ['review_status' => 'unreviewed'])))->toBe([])
        ->and($ids(rsSearch($this->team, $this->starter)))->toEqualCanonicalizing([RS_ARTIFACT, RS_OTHER_ARTIFACT, 'rs00000000003']);
});

test('a viewer who cannot open the page gets the result without any review data', function () {
    $owner = memberOfTeam($this->team, TeamRole::Member);
    rsSeedArtifact($this->team, RS_ARTIFACT, 1, ['sharing' => 'private', 'owner_user_id' => $owner->id]);
    $review = rsStart($this->team, $owner);
    app(ReviewService::class)->signOff($review, rsBrowserActor($owner), rsSnapshot(1));

    expect(rsFind(rsSearch($this->team, $owner), RS_ARTIFACT)->review['status'])->toBe('approved');

    $viewerResult = rsFind(rsSearch($this->team, $this->starter), RS_ARTIFACT);

    expect($viewerResult?->review)->toBeNull();
});

test('a member removed from the team sees no review data on their next search', function () {
    $review = rsStart($this->team, $this->starter);
    app(ReviewService::class)->signOff($review, rsBrowserActor($this->starter), rsSnapshot(1));
    $this->team->memberships()->where('user_id', $this->starter->id)->delete();

    $result = rsFind(rsSearch($this->team, $this->starter), RS_ARTIFACT);

    expect($result?->review)->toBeNull();
});

test('search never returns comment text', function () {
    $review = rsStart($this->team, $this->starter);
    app(ReviewService::class)->commentOnPage($review, rsBrowserActor($this->starter), rsSnapshot(1), 'SECRETCOMMENT the rollout is blocked on legal', false);

    foreach (['SECRETCOMMENT', 'blocked on legal'] as $query) {
        foreach (rsSearch($this->team, $this->starter, $query) as $result) {
            expect($result->snippet.' '.$result->excerpt.' '.$result->title)->not->toContain('SECRETCOMMENT')
                ->not->toContain('blocked on legal');
        }
    }
    expect(rsNoteChunks($this->team))->toBeEmpty();
});

test('a closing note is searchable and says which version it was closed on', function () {
    $review = rsStart($this->team, $this->starter);
    app(ReviewService::class)->close(
        $review,
        new ReviewActor($this->starter->id, "user:{$this->starter->id}"),
        rsSnapshot(1),
        ReviewOutcome::Revise,
        'Decided: ship the pricing page. Still open: annual discounts.',
    );
    rsPublish($this->team, 2);

    $result = rsFind(rsSearch($this->team, $this->starter, 'annual discounts'), RS_ARTIFACT);

    expect($result)->not->toBeNull()
        ->and($result->textSource)->toBe(VectorChunk::SOURCE_CLOSING_NOTE)
        ->and($result->textVersion)->toBe(1)
        ->and($result->version)->toBe(2)
        ->and($result->review['status'])->toBe('unreviewed');
});

test('the closing note is indexed on close through the real embeddings client and re-indexed on edit', function () {
    config([
        'services.cloudflare.account_id' => 'acc-test',
        'services.cloudflare.api_token' => 'token-test',
        'services.cloudflare.embeddings_model' => '@cf/baai/bge-m3',
    ]);
    app()->instance(EmbeddingsContract::class, app(RealEmbeddings::class));
    Http::fake(['api.cloudflare.com/*' => function (Request $request) {
        $texts = $request->data()['text'];

        return Http::response(['success' => true, 'result' => ['data' => array_map(fn (): array => array_fill(0, 1024, 0.01), $texts)]]);
    }]);

    $review = rsStart($this->team, $this->starter);
    app(ReviewService::class)->close(
        $review,
        new ReviewActor($this->starter->id, "user:{$this->starter->id}"),
        rsSnapshot(1),
        ReviewOutcome::Proceed,
        'Decided: ship the pricing page.',
    );

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'accounts/acc-test/ai/run/@cf/baai/bge-m3')
        && $request->hasHeader('Authorization', 'Bearer token-test')
        && $request->data()['text'] === ['Decided: ship the pricing page.']);

    $notes = rsNoteChunks($this->team);
    expect($notes)->toHaveCount(1)
        ->and($notes[0]->text)->toBe('Decided: ship the pricing page.')
        ->and($notes[0]->sourceVersion)->toBe(1);

    app(ReviewService::class)->editClosingNote(
        $review->refresh(),
        new ReviewActor($this->starter->id, "user:{$this->starter->id}"),
        rsSnapshot(1),
        'Decided: ship the pricing page after legal review.',
    );

    $notes = rsNoteChunks($this->team);
    expect($notes)->toHaveCount(1)
        ->and($notes[0]->text)->toBe('Decided: ship the pricing page after legal review.');
});

test('the note job fails when the embeddings request fails and leaves the indexed note as it was', function () {
    config([
        'services.cloudflare.account_id' => 'acc-test',
        'services.cloudflare.api_token' => 'token-test',
        'services.cloudflare.embeddings_model' => '@cf/baai/bge-m3',
    ]);

    $review = rsStart($this->team, $this->starter);
    app(ReviewService::class)->close(
        $review,
        new ReviewActor($this->starter->id, "user:{$this->starter->id}"),
        rsSnapshot(1),
        ReviewOutcome::Proceed,
        'Decided: ship the pricing page.',
    );
    expect(rsNoteChunks($this->team))->toHaveCount(1);

    app()->instance(EmbeddingsContract::class, app(RealEmbeddings::class));
    Http::fake(['api.cloudflare.com/*' => Http::response(['success' => false, 'errors' => [['message' => 'boom']]], 500)]);

    expect(fn () => (new IndexReviewNotesJob($this->team->id, RS_ARTIFACT))->handle(app(IndexingService::class)))
        ->toThrow(RuntimeException::class);
    expect(rsNoteChunks($this->team))->toHaveCount(1);
});

test('a page re-index keeps the closing note in the index', function () {
    $review = rsStart($this->team, $this->starter);
    app(ReviewService::class)->close(
        $review,
        new ReviewActor($this->starter->id, "user:{$this->starter->id}"),
        rsSnapshot(1),
        ReviewOutcome::Proceed,
        'Decided: ship the pricing page.',
    );

    ArtifactIndexEntry::factory()->create([
        'team_id' => $this->team->id,
        'artifact_id' => RS_ARTIFACT,
        'version' => 1,
        'extracted_text' => 'Rollout plan for the pricing page.',
        'title' => 'Rollout plan',
        'headings' => [],
        'extracted_at' => now(),
    ]);

    app(IndexingService::class)->reembed($this->team, RS_ARTIFACT, ['agent' => 'cursor', 'repo_url' => null, 'commit_sha' => null]);

    expect(rsNoteChunks($this->team))->toHaveCount(1)
        ->and(rsSearch($this->team, $this->starter, 'ship pricing'))->not->toBeEmpty();
});

test('deleting an artifact removes its closing note from the index and purges its reviews', function () {
    $review = rsStart($this->team, $this->starter);
    app(ReviewService::class)->close(
        $review,
        new ReviewActor($this->starter->id, "user:{$this->starter->id}"),
        rsSnapshot(1),
        ReviewOutcome::Proceed,
        'Decided: ship the pricing page.',
    );
    expect(rsNoteChunks($this->team))->toHaveCount(1);

    app(ArtifactDeletedHandler::class)->handle([
        'org_id' => $this->team->slug,
        'data' => ['artifact_id' => RS_ARTIFACT],
    ]);

    expect(rsNoteChunks($this->team))->toBeEmpty()
        ->and(Review::query()->where('artifact_id', RS_ARTIFACT)->exists())->toBeFalse()
        ->and(rsSearch($this->team, $this->starter, 'ship pricing'))->toBeEmpty();
});

test('only the starter or a team admin edits a closed review note, and the outcome and closed state stay', function () {
    $service = app(ReviewService::class);
    $admin = memberOfTeam($this->team, TeamRole::Admin);
    $review = rsStart($this->team, $this->starter);
    $service->close($review, new ReviewActor($this->starter->id, "user:{$this->starter->id}"), rsSnapshot(1), ReviewOutcome::Revise, 'First note.');

    $closed = $review->refresh();
    $service->editClosingNote($closed, new ReviewActor($admin->id, "user:{$admin->id}"), rsSnapshot(1), 'Admin note.');
    expect($closed->refresh()->closing_note)->toBe('Admin note.')
        ->and($closed->outcome)->toBe(ReviewOutcome::Revise)
        ->and($closed->closed_at)->not->toBeNull();

    $outsider = memberOfTeam($this->team, TeamRole::Member);
    expect(fn () => $service->editClosingNote($closed, new ReviewActor($outsider->id, "user:{$outsider->id}"), rsSnapshot(1), 'Nope.'))
        ->toThrow(ReviewException::class, 'Only the person who started this review');

    expect(fn () => $service->close($closed, new ReviewActor($this->starter->id, "user:{$this->starter->id}"), rsSnapshot(1), ReviewOutcome::Proceed, 'Changed outcome.'))
        ->toThrow(ReviewException::class);
    expect($closed->refresh()->outcome)->toBe(ReviewOutcome::Revise);
});

test('a note cannot be edited while the review is still open', function () {
    $review = rsStart($this->team, $this->starter);

    expect(fn () => app(ReviewService::class)->editClosingNote($review, new ReviewActor($this->starter->id, "user:{$this->starter->id}"), rsSnapshot(1), 'Too early.'))
        ->toThrow(ReviewException::class, 'Close the review before editing its closing note.');
});

test('the review page edits the closing note for the starter and refuses other members', function () {
    $review = rsStart($this->team, $this->starter);
    app(ReviewService::class)->close($review, new ReviewActor($this->starter->id, "user:{$this->starter->id}"), rsSnapshot(1), ReviewOutcome::Proceed, 'Old note.');
    $route = route('artifacts.review.note', ['artifactId' => RS_ARTIFACT]);

    $intruder = memberOfTeam($this->team, TeamRole::Member);
    $this->actingAs($intruder)->post($route, ['closing_note' => 'Hijacked.'])->assertSessionHasErrors('review');
    expect($review->refresh()->closing_note)->toBe('Old note.');

    $this->actingAs($this->starter)->post($route, ['closing_note' => 'New note.'])->assertRedirect();
    expect($review->refresh()->closing_note)->toBe('New note.');
});

test('the dashboard search filters by review status and carries the review to the page', function () {
    $review = rsStart($this->team, $this->starter);
    app(ReviewService::class)->signOff($review, rsBrowserActor($this->starter), rsSnapshot(1));

    $this->actingAs($this->starter)
        ->get(route('dashboard', ['current_team' => $this->team->slug, 'q' => 'pricing page', 'review' => 'approved']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('dashboard')
            ->where('home.filters.review', 'approved')
            ->has('home.results', 1)
            ->where('home.results.0.review.status', 'approved')
            ->where('home.results.0.version', 1)
            ->where('home.results.0.textVersion', 1));

    $this->actingAs($this->starter)
        ->get(route('dashboard', ['current_team' => $this->team->slug, 'q' => 'pricing page', 'review' => 'open']))
        ->assertInertia(fn ($page) => $page->has('home.results', 0));
});

test('the MCP search tool filters by review status and returns review data and the text version', function () {
    $review = rsStart($this->team, $this->starter);
    app(ReviewService::class)->signOff($review, rsBrowserActor($this->starter), rsSnapshot(1));
    $token = OrgJwtService::default()->mint($this->team, $this->starter, TeamRole::Member)['token'];

    $call = fn (array $arguments): array => test()->flushHeaders()
        ->withToken($token)
        ->withHeaders(['MCP-Client-Name' => 'review-search-test'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'search_artifacts', 'arguments' => $arguments]])
        ->assertOk()
        ->json('result');

    $approved = $call(['query' => 'pricing page', 'review_status' => 'approved']);
    expect($approved['isError'] ?? false)->toBeFalse()
        ->and($approved['structuredContent']['results'])->toHaveCount(1)
        ->and($approved['structuredContent']['results'][0]['review']['status'])->toBe('approved')
        ->and($approved['structuredContent']['results'][0]['text'])->toMatchArray(['source' => VectorChunk::SOURCE_PAGE, 'version' => 1]);

    $open = $call(['query' => 'pricing page', 'review_status' => 'open']);
    expect($open['structuredContent']['results'])->toBeEmpty();

    $invalid = $call(['query' => 'pricing page', 'review_status' => 'shipped']);
    expect($invalid['isError'] ?? false)->toBeTrue();
});

test('review_close edits the note of a closed review with the same outcome and indexes the new note', function () {
    Http::fake(['worker.test/v1/artifacts/*' => Http::response(['id' => RS_ARTIFACT, 'version' => 1, 'title' => 'Rollout plan'])]);
    $review = rsStart($this->team, $this->starter);
    $token = OrgJwtService::default()->mint($this->team, $this->starter, TeamRole::Member)['token'];

    $call = fn (array $arguments): array => test()->flushHeaders()
        ->withToken($token)
        ->withHeaders(['MCP-Client-Name' => 'review-search-test'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'review_close', 'arguments' => $arguments]])
        ->assertOk()
        ->json('result');

    $closed = $call(['review_id' => $review->public_id, 'outcome' => 'revise', 'closing_note' => 'Add a rollback step.']);
    expect($closed['isError'] ?? false)->toBeFalse();

    $edited = $call(['review_id' => $review->public_id, 'outcome' => 'revise', 'closing_note' => 'Add a rollback step. Pricing is open.']);
    expect($edited['isError'] ?? false)->toBeFalse();

    expect($review->refresh()->closing_note)->toBe('Add a rollback step. Pricing is open.')
        ->and($review->outcome)->toBe(ReviewOutcome::Revise);
    expect(rsNoteChunks($this->team))->toHaveCount(1)
        ->and(rsNoteChunks($this->team)[0]->text)->toBe('Add a rollback step. Pricing is open.');

    $refused = $call(['review_id' => $review->public_id, 'outcome' => 'proceed', 'closing_note' => 'Changed.']);
    expect($refused['isError'] ?? false)->toBeTrue();
});
