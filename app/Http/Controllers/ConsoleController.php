<?php

namespace App\Http\Controllers;

use App\Contracts\ArtifactContentSource;
use App\Contracts\ArtifactDirectory;
use App\Enums\ArtifactType;
use App\Enums\AuditEventType;
use App\Enums\McpScope;
use App\Enums\TeamRole;
use App\Jobs\IndexArtifactJob;
use App\Models\ArtifactIndexEntry;
use App\Models\ArtifactIndexingFailure;
use App\Models\Collection;
use App\Models\Team;
use App\Models\User;
use App\Services\Artifacts\ArtifactAccessLink;
use App\Services\Artifacts\ArtifactServiceUnavailableException;
use App\Services\Artifacts\ArtifactTypeResolver;
use App\Services\Artifacts\OrganizationExportArchive;
use App\Services\Artifacts\WorkerCredential;
use App\Services\FeatureFlags;
use App\Services\Governance\AuditLogger;
use App\Services\Indexing\ArtifactTextPurger;
use App\Services\Indexing\IndexingService;
use App\Services\Sharing\ArtifactVisibility;
use App\Services\Templates\PullFailedException;
use App\Services\Templates\TemplateCatalog;
use App\Services\Templates\TemplateFeatures;
use App\Services\Templates\TemplateListing;
use App\Services\Templates\TemplatePull;
use App\Services\Templates\TemplatePuller;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Admin console for managing artifacts in an organization.
 * Routes do not use EnsureTeamMembership; instead, they resolve
 * the team through the user's memberships to produce 404 for
 * cross-org access attempts (not 403).
 */
class ConsoleController extends Controller
{
    use AuthorizesRequests;

    /** The most ids one type filter sends to the Worker, as in `list_artifacts`. */
    private const MAX_TYPE_FILTER_IDS = 200;

    public function __construct(
        private readonly ArtifactDirectory $artifacts,
        private readonly AuditLogger $auditLogger,
        private readonly IndexingService $indexer,
    ) {}

    /**
     * Show the artifact listing console.
     * Accessible to all team members (viewers see no revoke/export buttons).
     */
    public function index(Request $request, string $teamSlug): InertiaResponse
    {
        $user = $request->user();
        $team = $this->resolveTeam($user, $teamSlug);

        Gate::authorize('view', $team);

        $typeInput = $request->query('type');

        $filters = [
            'user_id' => $request->query('user_id'),
            'repo_url' => $request->query('repo_url'),
            'agent' => $request->query('agent'),
            'q' => $request->query('q'),
            // An unknown or malformed type (`?type[]=post`) is ignored, like any
            // other filter the page does not offer, so a stale link still lists
            // the library.
            'type' => is_string($typeInput) ? ArtifactType::tryFrom($typeInput)?->value : null,
        ];

        $cursor = $request->query('cursor');
        $limit = 50;

        $data = $this->listFilteredArtifacts($team, $filters, is_string($cursor) ? $cursor : null, $limit);

        // The filter's tool list is built from the artifacts on screen rather
        // than a hardcoded subset, so a tool the org actually uses can never be
        // missing from the dropdown. Free: the page is already in memory.
        $agents = collect($data['artifacts'])
            ->pluck('provenance.agent')
            ->filter(fn ($agent): bool => is_string($agent) && $agent !== '')
            ->unique()
            ->sort()
            ->values()
            ->all();

        $artifactIds = collect($data['artifacts'])->pluck('id')->all();
        $indexed = ArtifactIndexEntry::query()->where('team_id', $team->id)->whereIn('artifact_id', $artifactIds)->pluck('artifact_id')->all();
        $failed = ArtifactIndexingFailure::query()->where('team_id', $team->id)->whereIn('artifact_id', $artifactIds)->pluck('artifact_id')->all();
        $indexingEnabled = (bool) config('indexing.enabled');

        // A revoked artifact has no preview (the route answers it with its
        // refusal page), so it gets no URL and the card shows a placeholder.
        $previewUrls = collect($data['artifacts'])
            ->filter(fn (array $artifact): bool => empty($artifact['revoked_at']))
            ->mapWithKeys(fn (array $artifact): array => [
                $artifact['id'] => route('teams.artifacts.preview', ['team' => $team->slug, 'artifactId' => $artifact['id'], 'v' => $artifact['version'] ?? null]),
            ])->all();

        return Inertia::render('console/index', [
            'view' => $request->query('view') === 'list' ? 'list' : 'grid',
            'currentUserId' => (string) $user->id,
            'previewUrls' => $previewUrls,
            'collections' => fn () => Collection::query()->where('team_id', $team->id)->orderBy('name')->get(['id', 'name']),
            'canCollect' => $user->teamRole($team) !== TeamRole::Viewer,
            'indexingEnabled' => $indexingEnabled,
            'indexing' => collect($artifactIds)->mapWithKeys(fn (string $id): array => [
                $id => ! $indexingEnabled ? 'off' : (in_array($id, $failed, true) ? 'failed' : (in_array($id, $indexed, true) ? 'indexed' : 'pending')),
            ])->all(),
            'team' => $team,
            'artifacts' => $data['artifacts'],
            'agents' => $agents,
            'artifactTypes' => ArtifactType::options(),
            'typeFilterCapped' => $data['type_filter_capped'],
            'filters' => $filters,
            'nextCursor' => $data['next_cursor'],
            'cursor' => is_string($cursor) ? $cursor : null,
            'isAdmin' => $user->isAdminOf($team),
            // Templates stay hidden until released for the team; an unreleased
            // team gets an empty list and no section.
            'templatesReleased' => $templatesReleased = app(FeatureFlags::class)->enabled(TemplateFeatures::ARTIFACT_TEMPLATES, $team),
            'templates' => $templatesReleased ? TemplateListing::summaries(app(TemplateCatalog::class), app(FeatureFlags::class), $team) : [],
            // Viewers lack the deploy scope, so the puller would refuse them:
            // the section offers no Use control to them either.
            'canPullTemplates' => in_array('artifacts:deploy', McpScope::forRole($user->teamRole($team)), true),
            // The signing secret belongs to the environment, not the member:
            // without one the page is not given an open control. A secure row
            // would only 503, and the list the Worker returns carries no tier,
            // so the page cannot single out the public rows that would not
            // need the secret. The token itself never reaches props.
            'canOpenArtifacts' => ArtifactAccessLink::default()->configured(),
            // Spec 12 DoD: dead-letter reasons are visible in the console.
            'indexingFailures' => fn () => ArtifactIndexingFailure::query()
                ->where('team_id', $team->id)
                ->latest('failed_at')
                ->limit(20)
                ->get(['artifact_id', 'attempts', 'reason', 'failed_at']),
        ]);
    }

    /**
     * List the team's artifacts through the Worker. A type filter resolves to
     * the ids the type assignments hold, exactly as the `list_artifacts` tool
     * does, because the Worker has no notion of an artifact's type.
     *
     * @param  array{user_id: mixed, repo_url: mixed, agent: mixed, q: mixed, type: ?string}  $filters
     * @return array{artifacts: list<array<string, mixed>>, next_cursor: ?string, type_filter_capped: bool}
     */
    private function listFilteredArtifacts(Team $team, array $filters, ?string $cursor, int $limit): array
    {
        $type = $filters['type'];
        $capped = false;
        unset($filters['type']);

        if ($type !== null) {
            $ids = app(ArtifactTypeResolver::class)->artifactIdsOfType($team, ArtifactType::from($type));

            if ($ids === []) {
                return ['artifacts' => [], 'next_cursor' => null, 'type_filter_capped' => false];
            }

            $capped = count($ids) > self::MAX_TYPE_FILTER_IDS;
            $filters['ids'] = implode(',', array_slice($ids, 0, self::MAX_TYPE_FILTER_IDS));
        }

        // RUB-656: newest first, matching the Home "Recent" shelf. The Worker's historical default is oldest first.
        $filters['sort'] = 'created_desc';

        return [...$this->artifacts->listArtifacts($team->slug, $filters, $cursor, $limit), 'type_filter_capped' => $capped];
    }

    /**
     * Pull an Artfct-authored template into the library as a new artifact
     * owned by the team (spec 21). The pull runs as the signed-in member
     * with their role's scopes through the same path as `pull_template`, so
     * a double click (two posts, one request id) still makes one board.
     */
    public function pull(Request $request, string $teamSlug, string $templateKey, TemplatePuller $puller): RedirectResponse
    {
        $user = $request->user();
        $team = $this->resolveTeam($user, $teamSlug);

        Gate::authorize('view', $team);
        abort_unless(app(FeatureFlags::class)->enabled(TemplateFeatures::ARTIFACT_TEMPLATES, $team), 404);

        $validated = $request->validate([
            'request_id' => ['nullable', 'string', 'max:64'],
            'title' => ['nullable', 'string', 'max:200'],
            'sharing' => ['nullable', 'string', 'in:private,team'],
            'collection' => ['nullable', 'string', 'max:100'],
        ]);

        $requestId = $validated['request_id'] ?? null;

        try {
            $result = $puller->pull(new TemplatePull(
                team: $team,
                actor: (string) $user->id,
                credentialToken: WorkerCredential::forOrg($team->slug),
                templateKey: $templateKey,
                startedAt: hrtime(true),
                scopes: McpScope::forRole($user->teamRole($team)),
                title: $validated['title'] ?? null,
                sharing: $validated['sharing'] ?? null,
                collection: $validated['collection'] ?? null,
                requestId: is_string($requestId) && trim($requestId) !== '' ? $requestId : null,
                source: 'library',
                ip: $request->ip() ?? '127.0.0.1',
                userAgent: $request->userAgent() ?? 'unknown',
                recordTelemetry: false,
            ));
        } catch (PullFailedException $exception) {
            if (in_array($exception->errorCode, ['template_not_found', 'collection_not_found', 'feature_not_enabled'], true)) {
                abort(404);
            }

            if ($exception->errorCode === 'insufficient_scope') {
                abort(403);
            }

            if (! in_array($exception->errorCode, ['quota_exceeded', 'invalid_request'], true)) {
                report($exception);
            }

            Inertia::flash('toast', ['type' => 'error', 'message' => 'Could not pull the template right now. Try again in a minute.']);

            return redirect()->route('console.index', ['team' => $team->slug]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Template pulled into your library.']);

        return redirect()->route('console.index', ['team' => $team->slug]);
    }

    /**
     * Queue a failed (or not yet indexed) artifact for indexing again. A
     * second click while the first is still queued is a no-op, and an
     * artifact that is already indexed is skipped.
     */
    public function reindex(Request $request, string $teamSlug, string $artifactId, ArtifactContentSource $content): RedirectResponse
    {
        $user = $request->user();
        $team = $this->resolveTeam($user, $teamSlug);

        abort_if(! $user->isAdminOf($team), 403);
        abort_unless(config('indexing.enabled'), 409, 'Indexing is turned off.');

        $alreadyIndexed = ArtifactIndexEntry::query()->where('team_id', $team->id)->where('artifact_id', $artifactId)->exists();
        $hasFailure = ArtifactIndexingFailure::query()->where('team_id', $team->id)->where('artifact_id', $artifactId)->exists();

        $reindexCacheKey = IndexArtifactJob::reindexCacheKey($team->id, $artifactId);
        if ((! $alreadyIndexed || $hasFailure) && Cache::add($reindexCacheKey, true, now()->addMinutes(10))) {
            try {
                $artifact = $content->fetch($team->slug, $artifactId);
                abort_if($artifact === null, 404);

                // The system token sees private artifacts; a member who is not
                // the owner and not an admin must not, and reads as a 404
                // exactly like a missing artifact.
                abort_unless(
                    ArtifactVisibility::canView($artifact['sharing'] ?? null, $artifact['owner_user_id'] ?? null, $user, $team),
                    404,
                );

                IndexArtifactJob::dispatch($team->id, $artifactId, null, $artifact['provenance'], $artifact['version'] ?? null)->onQueue('indexing');
            } catch (Throwable $exception) {
                Cache::forget($reindexCacheKey);

                throw $exception;
            }
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Indexing queued.')]);

        return redirect()->route('console.index', ['team' => $team]);
    }

    /**
     * Revoke an artifact (soft delete).
     * Admin only.
     */
    public function revoke(Request $request, string $teamSlug, string $artifactId): RedirectResponse
    {
        $user = $request->user();
        $team = $this->resolveTeam($user, $teamSlug);

        abort_if(! $user->isAdminOf($team), 403);

        try {
            // The Worker must confirm the revoke before any local state moves:
            // an unconfirmed revoke leaves the index and the audit log as they were.
            try {
                $artifact = $this->artifacts->revokeArtifact($team->slug, $artifactId);
            } catch (ArtifactServiceUnavailableException $exception) {
                report($exception);

                Inertia::flash('toast', ['type' => 'error', 'message' => __("Couldn't revoke the artifact right now. It is still live, so try again in a minute.")]);

                return redirect()->route('console.index', ['team' => $team]);
            }

            ArtifactTextPurger::purgeIndexText($team, $artifactId);

            try {
                $this->indexer->removeFromIndex($team, $artifactId);
            } catch (Throwable $exception) {
                report($exception);
            }

            $this->auditLogger->recordForRequest($request, AuditEventType::ArtifactRevoked, $team, (string) $user->id, "artifact:{$artifactId}");

            Inertia::flash('toast', ['type' => 'success', 'message' => __('Artifact revoked.')]);

            return redirect()->route('console.index', ['team' => $team]);
        } catch (\Exception $e) {
            if ($e->getCode() === 404) {
                abort(404);
            }
            throw $e;
        }
    }

    /**
     * Download all permanent artifacts for the organization as a zip
     * (metadata plus every file). Admin only, rate-limited, audited.
     */
    public function export(Request $request, string $teamSlug, OrganizationExportArchive $archive): BinaryFileResponse|RedirectResponse
    {
        $user = $request->user();
        $team = $this->resolveTeam($user, $teamSlug);

        abort_if(! $user->isAdminOf($team), 403);

        // Rate limiting: 3 exports per hour per team
        $cacheKey = "console_export:{$team->id}";
        $exports = cache()->increment($cacheKey, 1);

        if ($exports === 1) {
            cache()->put($cacheKey, 1, now()->addHour());
        }

        if ($exports > 3) {
            abort(429, 'Too many export requests. Please try again later.');
        }

        try {
            try {
                $path = $archive->build($team->slug);
            } catch (ArtifactServiceUnavailableException $exception) {
                // An export the Worker did not confirm is never offered as a download.
                report($exception);

                Inertia::flash('toast', ['type' => 'error', 'message' => __("Couldn't prepare the export right now. Try again in a minute.")]);

                return redirect()->route('console.index', ['team' => $team]);
            }

            $this->auditLogger->recordForRequest($request, AuditEventType::ExportPerformed, $team, (string) $user->id, "team:{$team->slug}");

            return response()
                ->download($path, "{$team->slug}-artifacts-".now()->format('Y-m-d').'.zip', ['Content-Type' => 'application/zip'])
                ->deleteFileAfterSend();
        } catch (\Exception $e) {
            if ($e->getCode() === 404) {
                abort(404);
            }
            if ($e->getCode() === 429) {
                abort(429, 'Rate limited');
            }
            throw $e;
        }
    }

    /**
     * Send the browser (typically a new tab) to the artifact's one short link
     * (RUB-439). This route stays as the console's open control and as a
     * permanent redirect for old links.
     *
     * Any member who can see the artifact may open it. The checks are
     * unchanged: an artifact that is not in this team's org, or that the
     * member may not view, is a 404 indistinguishable from a missing one —
     * never an existence oracle for another org's ids. The short link then
     * authorizes the viewer and mints there, so this route no longer mints a
     * token and no mint is audited here; the viewer audits it exactly once,
     * for artifacts that need one.
     */
    public function open(Request $request, string $teamSlug, string $artifactId, ArtifactContentSource $content): RedirectResponse
    {
        $user = $request->user();
        $team = $this->resolveTeam($user, $teamSlug);

        Gate::authorize('view', $team);

        // `version` names one published version to open; omitted, the "current"
        // version is opened exactly as before. A non-positive or non-integer
        // value is a malformed link, refused as 422 rather than redirected to
        // a version that can only 404. Validation is explicit because the
        // app's exception handler renders validation failures as a redirect
        // for non-API routes.
        $versionValidator = Validator::make($request->query(), [
            'version' => ['nullable', 'integer', 'min:1'],
        ]);
        if ($versionValidator->fails()) {
            abort(422, (string) $versionValidator->errors()->first('version'));
        }
        $validated = $versionValidator->validated();
        $version = isset($validated['version']) ? (int) $validated['version'] : null;

        // Org-scoped existence check. A revoked artifact reads as absent here,
        // matching the Worker, which serves no content for it either.
        $artifact = $content->fetch($team->slug, $artifactId);

        abort_if($artifact === null, 404);

        // The Worker refuses a private artifact to a caller without the
        // `artifacts:read_private` scope, but this system token carries it and
        // so sees every level: apply the Private rule here. A member who is not
        // the owner and not an admin gets the same 404 as a missing artifact.
        abort_unless(
            ArtifactVisibility::canView($artifact['sharing'] ?? null, $artifact['owner_user_id'] ?? null, $user, $team),
            404,
        );

        return redirect()->to($version === null
            ? route('artifacts.show', ['artifactId' => $artifactId])
            : route('artifacts.version', ['artifactId' => $artifactId, 'version' => $version]));
    }

    /**
     * Resolve team from the user's memberships only.
     * Returns 404 if user is not a member, not 403.
     */
    private function resolveTeam(User $user, string $teamSlug): Team
    {
        $team = $user->teams()
            ->where('slug', $teamSlug)
            ->firstOrFail();

        return $team;
    }
}
