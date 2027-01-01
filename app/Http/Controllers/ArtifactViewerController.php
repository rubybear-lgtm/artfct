<?php

namespace App\Http\Controllers;

use App\Contracts\ArtifactContentSource;
use App\Contracts\ArtifactDirectory;
use App\Contracts\PublicArtifactSource;
use App\Enums\ArtifactType;
use App\Enums\AuditEventType;
use App\Models\ArtifactComment;
use App\Models\Team;
use App\Models\User;
use App\Services\Analytics\ProductAnalytics;
use App\Services\Artifacts\ArtifactAccessLink;
use App\Services\Artifacts\ArtifactIdShape;
use App\Services\Artifacts\ArtifactTypeResolver;
use App\Services\Artifacts\ArtifactViewLink;
use App\Services\Artifacts\HandoffPackBuilder;
use App\Services\Artifacts\HandoffPackException;
use App\Services\Artifacts\StandaloneBundlePacker;
use App\Services\Artifacts\StandalonePackException;
use App\Services\Events\ArtifactEventFeed;
use App\Services\Governance\AuditLogger;
use App\Services\Sharing\ArtifactVisibility;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The artifact viewer (RUB-438), addressed by one short route for every sharing
 * level (RUB-439): a thin header above one artifact running in a sandboxed
 * iframe on its isolated origin.
 *
 * The route carries only an artifact id, so a signed-in member's artifact is
 * resolved from their own memberships — current team first. A team the caller
 * is not in is never asked about. An artifact that resolves in no team of
 * theirs is then offered to the Worker's unauthenticated public read: a live
 * public artifact renders for anyone, and everything else is the one answer
 * each visitor gets — a sign-in redirect for a signed-out one, the same 404 as
 * a missing artifact for a signed-in one — so the page is never an existence
 * oracle.
 *
 * The header is rendered by the app around the frame and is never injected
 * into the artifact's HTML. A non-public artifact needs a short-lived signed
 * link to be framed, and the mint is audited here. A public artifact is served
 * by the Worker to anyone, so it is framed untokened and nothing is minted;
 * a visitor with no session gets a quiet "Sign in to edit" prompt when the
 * artifact's edit access says so, never edit controls.
 */
final class ArtifactViewerController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly AuditLogger $auditLogger) {}

    /**
     * Show one artifact's viewer. A signed-in member's artifact renders exactly
     * as it always has. A visitor who resolves no artifact in their own teams
     * is then offered the Worker's public read; a public artifact renders in
     * public mode, and everything else sends a signed-out visitor to sign in
     * and 404s a signed-in one.
     */
    public function show(
        Request $request,
        string $artifactId,
        ArtifactDirectory $artifacts,
        PublicArtifactSource $publicArtifacts,
        ?int $version = null,
    ): InertiaResponse|RedirectResponse|Response {
        abort_unless(ArtifactIdShape::isPermanent($artifactId), 404);

        // A framed navigation to a viewer URL (an artifact-to-artifact link
        // followed inside the sandboxed frame, RUB-628) gets a minimal shim
        // instead of the full Inertia viewer, so the frame never renders a
        // second header inside itself. The shim posts its URL to the parent,
        // which navigates the top window; unanswered it stays a working
        // "Open this artifact" link. Before auth so a private link signs in
        // at the top level, and before artifact resolution so nothing is
        // minted or audited for the nested load.
        if (strtolower((string) $request->header('Sec-Fetch-Dest')) === 'iframe') {
            return $this->framedNavigationShim($request);
        }

        // The version route names the version in the path; `?version=` on
        // `artifacts.show` stays supported, and the path wins when both exist.
        $selectedVersion = $version ?? $this->selectedVersion($request);

        $user = $request->user();

        if ($user !== null) {
            $resolved = $this->findArtifact($user, $artifactId, $artifacts);

            if ($resolved !== null) {
                [$team, $artifact] = $resolved;

                return $this->memberViewer($request, $user, $team, $artifact, $artifactId, $artifacts, $selectedVersion);
            }
        }

        $public = $publicArtifacts->find($artifactId);

        if ($public !== null) {
            return $this->publicViewer($request, $artifactId, $public, $selectedVersion);
        }

        // A visitor with no session comes back after sign-in; a signed-in
        // visitor gets the same 404 a missing artifact gets, so neither can
        // tell a team/private artifact from an id that does not exist.
        if ($user === null) {
            return redirect()->guest(route('login'));
        }

        abort(404);
    }

    /**
     * The framed-navigation shim (RUB-628): a minimal HTML page for a viewer
     * URL loaded as a subframe, so an artifact-to-artifact link followed
     * inside the sandboxed artifact frame never renders the full viewer
     * (and its header) nested inside itself. The script announces its URL to
     * the parent viewer until acknowledged, so a post that fires before the
     * parent hydrates (SSR pages) is not lost; the link stays for a parent
     * that does not answer (a cross-environment embed) or a reader who opens
     * it directly. The link opens a new tab: a same-tab click inside the
     * frame would only load the shim again. Never cached, never indexed, and
     * deliberately branchless on freshness, previews, or downloads.
     */
    private function framedNavigationShim(Request $request): Response
    {
        $url = $request->fullUrl();
        $safeUrl = e($url);

        $html = '<!doctype html>'.
            '<html lang="en"><head><meta charset="utf-8">'.
            '<meta name="viewport" content="width=device-width, initial-scale=1">'.
            '<meta name="referrer" content="no-referrer">'.
            '<title>Open this artifact</title></head>'.
            '<body><p><a href="'.$safeUrl.'" target="_blank" rel="noopener">Open this artifact</a></p>'.
            '<script>(function(){var acked=false,tries=0,via="navigate";'.
            'try{via=(performance.getEntriesByType("navigation")[0]||{}).type||"navigate";}catch(e){}'.
            'function announce(){if(acked||tries>=20)return;tries++;'.
            'try{window.parent.postMessage({type:"artfct:navigate",url:location.href,via:via},location.origin);}catch(e){}'.
            'if(!acked&&tries<20)setTimeout(announce,500);}'.
            'window.addEventListener("message",function(e){'.
            'try{if(e.origin===location.origin&&e.data&&e.data.type==="artfct:ack")acked=true;}catch(err){}});'.
            'window.addEventListener("pagehide",function(){acked=true;});'.
            'announce();})();</script>'.
            '</body></html>';

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * A cheap metadata poll for the viewer shell: the current version and
     * sharing, or a revoked flag when the artifact stopped resolving. The
     * shell reloads the iframe only when one of these differs from what it
     * rendered, instead of the reader refreshing blindly. Nothing about byte
     * caching changes here: every iframe load still fetches with `no-store`.
     *
     * The visibility posture mirrors `show` exactly, so the poll is never an
     * existence oracle: the signed-in member's own teams first, then the
     * Worker's public read, then a sign-in redirect for a signed-out visitor
     * and the same 404 a missing artifact gets for a signed-in one.
     *
     * The `revoked: true` answer is confined to a viewer that already saw the
     * artifact: it needs the `X-Freshness-Known` header the shell sends only
     * after its first successful poll, plus any team membership — the one
     * proxy for a still-valid session the viewer would have rendered. A fresh
     * visitor without the header gets the same 404/sign-in as `show`.
     */
    public function freshness(
        Request $request,
        string $artifactId,
        ArtifactDirectory $artifacts,
        PublicArtifactSource $publicArtifacts,
    ): JsonResponse|RedirectResponse {
        abort_unless(ArtifactIdShape::isPermanent($artifactId), 404);

        $user = $request->user();

        if ($user !== null) {
            $resolved = $this->findArtifact($user, $artifactId, $artifacts);

            if ($resolved !== null) {
                [, $artifact] = $resolved;

                return $this->freshnessResponse((int) ($artifact['version'] ?? 1), $artifact['sharing'] ?? null, false);
            }
        }

        $public = $publicArtifacts->find($artifactId);

        if ($public !== null) {
            return $this->freshnessResponse($public['version'], 'public', false);
        }

        // A viewer that already rendered this artifact is told it went away,
        // so the shell can unmount the frame without another blind reload.
        // The header confines the signal: without it this branch answers
        // exactly as `show` does, and the id stays unconfirmed.
        if ($user !== null && $request->header('X-Freshness-Known') === '1' && $user->teams()->exists()) {
            return $this->freshnessResponse(null, null, true);
        }

        if ($user === null) {
            return redirect()->guest(route('login'));
        }

        abort(404);
    }

    /**
     * The ~50-byte poll verdict. `no-store` on the way out, matching the
     * token responses: a shared cache must never serve a stale verdict.
     *
     * @param  int|null  $version  Null only with `revoked: true`.
     */
    private function freshnessResponse(?int $version, mixed $sharing, bool $revoked): JsonResponse
    {
        return response()
            ->json(['version' => $version, 'sharing' => $sharing, 'revoked' => $revoked])
            ->header('Cache-Control', 'no-store')
            ->header('Pragma', 'no-cache');
    }

    /**
     * The signed-in member's viewer. A `public` artifact is served by the
     * Worker to anyone, so no token is minted for it and nothing is audited;
     * every other artifact needs a short-lived signed link to be framed, and
     * that mint is audited exactly as `ConsoleController::open` used to do.
     *
     * @param  array<string, mixed>  $artifact
     */
    private function memberViewer(
        Request $request,
        User $user,
        Team $team,
        array $artifact,
        string $artifactId,
        ArtifactDirectory $artifacts,
        ?int $selectedVersion,
    ): InertiaResponse {
        Gate::authorize('view', $team);

        $request->attributes->set('feature_team', $team);

        $sharing = $artifact['sharing'] ?? null;
        if ($sharing === 'public') {
            $publicFrameUrl = ArtifactAccessLink::default()->publicArtifactUrl($team->slug, $artifactId, $selectedVersion);
            $frameUrl = fn (): string => $publicFrameUrl;
            $openUrl = $publicFrameUrl;
        } else {
            // Minting is deferred to a prop closure so partial reloads (such as
            // posting/resolving a comment or updating edit access) skip minting,
            // avoid duplicate audit rows, and never reload the artifact iframe.
            $frameUrl = fn (): string => $this->mintSignedArtifactUrl($request, $user, $team, $artifactId, $selectedVersion);
            $openUrl = route('artifacts.open', array_filter([
                'artifactId' => $artifactId,
                'version' => $selectedVersion,
            ], fn (mixed $value): bool => $value !== null));
        }

        $versionCount = (int) ($artifact['version_count'] ?? 1);
        $isSlideDeck = (app(ArtifactTypeResolver::class)->typesFor($team, [$artifactId])[$artifactId] ?? null) === ArtifactType::SlideDeck->value;

        $props = [
            'publicView' => false,
            'canSignInToEdit' => false,
            'team' => [
                'slug' => $team->slug,
                'name' => $team->name,
                'publicSharingAllowed' => $team->allowsPublicSharing(),
            ],
            'artifact' => [
                'id' => $artifactId,
                'title' => $artifact['title'] ?? null,
                'description' => $artifact['description'] ?? null,
                'sharing' => $sharing,
                'editAccess' => $artifact['edit_access'] ?? null,
                'canEdit' => (bool) ($artifact['can_edit'] ?? false),
                'canChangeSharing' => (bool) ($artifact['can_change_sharing'] ?? false),
                'ownerName' => $this->ownerName($team, $artifact['owner_user_id'] ?? null),
                'updatedAt' => $artifact['updated_at'] ?? null,
                'version' => (int) ($artifact['version'] ?? 1),
                'versionCount' => $versionCount,
            ],
            'selectedVersion' => $selectedVersion,
            'frameUrl' => $frameUrl,
            'viewerUrl' => ArtifactViewLink::appOpenUrl($team->slug, $artifactId, $selectedVersion),
            'openUrl' => $openUrl,
            'downloadUrl' => route('artifacts.download', ['artifactId' => $artifactId]),
            'isSlideDeck' => $isSlideDeck,
            'comments' => fn (): array => ArtifactComment::query()
                ->with('reviewSeat')
                ->where('team_id', $team->id)
                ->where('artifact_id', $artifactId)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit(200)
                ->get()
                ->reverse()
                ->map(fn (ArtifactComment $comment): array => $comment->toThreadItem())
                ->values()
                ->all(),
        ];

        // The picker is only offered when there is more than one version to
        // choose between, so a single-version artifact costs no history call.
        // Wrapped in a closure so partial reloads skip the extra Worker call.
        if ($versionCount > 1) {
            $props['versions'] = function () use ($artifacts, $team, $artifactId): array {
                $history = $artifacts->listVersions($team->slug, $artifactId);

                return collect($history['versions'] ?? [])
                    ->map(fn (array $version): array => [
                        'number' => (int) ($version['version'] ?? 0),
                        'created_at' => $version['created_at'] ?? null,
                        'current' => (bool) ($version['current'] ?? false),
                    ])
                    ->values()
                    ->all();
            };
        }

        return Inertia::render('artifacts/show', $props);
    }

    /**
     * The public viewer, for a signed-out visitor or one from a team the
     * artifact does not belong to: the same thin header, owning org and
     * version, framed untokened on the isolated origin. The owner's name and
     * the sharing control are not shown, and no Download is offered. When the
     * artifact's edit access says so, a signed-out visitor is offered a quiet
     * sign-in prompt with this page as the intended destination; publishing a
     * version always happens through the signed-in MCP path.
     *
     * @param  array<string, mixed>  $artifact
     */
    private function publicViewer(
        Request $request,
        string $artifactId,
        array $artifact,
        ?int $selectedVersion,
    ): InertiaResponse {
        $org = (string) $artifact['org'];
        $frameUrl = ArtifactAccessLink::default()->publicArtifactUrl($org, $artifactId, $selectedVersion);

        $viewerUrl = $selectedVersion === null
            ? route('artifacts.show', ['artifactId' => $artifactId])
            : route('artifacts.version', ['artifactId' => $artifactId, 'version' => $selectedVersion]);

        $editAccess = $artifact['edit_access'] ?? null;
        $canSignInToEdit = $editAccess === 'edit' && $request->user() === null;

        if ($canSignInToEdit) {
            $request->session()->put('url.intended', $viewerUrl);
        }

        $versionCount = (int) ($artifact['version_count'] ?? 1);
        $version = (int) ($artifact['version'] ?? 1);

        // The type is metadata about content the visitor may already read, so a
        // public deck can offer Present like a member's view does.
        $ownerTeam = Team::query()->where('slug', $org)->first();
        $isSlideDeck = $ownerTeam !== null
            && (app(ArtifactTypeResolver::class)->typesFor($ownerTeam, [$artifactId])[$artifactId] ?? null) === ArtifactType::SlideDeck->value;

        $props = [
            'publicView' => true,
            'canSignInToEdit' => $canSignInToEdit,
            'team' => [
                'slug' => $org,
                'name' => $org,
                'publicSharingAllowed' => false,
            ],
            'artifact' => [
                'id' => $artifactId,
                'title' => $artifact['title'] ?? null,
                'description' => $artifact['description'] ?? null,
                'sharing' => 'public',
                'editAccess' => $editAccess,
                'canEdit' => false,
                'canChangeSharing' => false,
                'ownerName' => null,
                'updatedAt' => $artifact['updated_at'] ?? null,
                'version' => $version,
                'versionCount' => $versionCount,
            ],
            'selectedVersion' => $selectedVersion,
            'frameUrl' => $frameUrl,
            'viewerUrl' => $viewerUrl,
            'openUrl' => $frameUrl,
            'downloadUrl' => null,
            'isSlideDeck' => $isSlideDeck,
        ];

        // The public read names no per-version history, only how many there
        // are, so the picker offers that many numbers and links straight at
        // `/a/{id}/v/{n}`.
        if ($versionCount > 1) {
            $props['versions'] = collect(range(1, $versionCount))
                ->sortDesc()
                ->map(fn (int $number): array => [
                    'number' => $number,
                    'created_at' => null,
                    'current' => $number === $version,
                ])
                ->values()
                ->all();
        }

        return Inertia::render('artifacts/show', $props);
    }

    /**
     * Change who can open or edit an artifact. The Worker is the authority on
     * who may: the owner or a team admin, with `public` refused when the team
     * turned public links off. Every refusal is a plain toast and a redirect
     * back to the viewer, never a dead end.
     */
    public function updateSharing(Request $request, string $artifactId, ArtifactDirectory $artifacts): RedirectResponse
    {
        abort_unless(ArtifactIdShape::isPermanent($artifactId), 404);

        $user = $request->user();
        [$team, $artifact] = $this->resolveArtifact($user, $artifactId, $artifacts);

        Gate::authorize('view', $team);

        $validated = $request->validate([
            'sharing' => ['nullable', 'string', 'in:private,team,public'],
            'edit_access' => ['nullable', 'string', 'in:view,edit'],
        ]);

        $changes = array_filter([
            'sharing' => $validated['sharing'] ?? null,
            'edit_access' => $validated['edit_access'] ?? null,
        ], fn ($value): bool => $value !== null);

        $result = $artifacts->updateSharing($team->slug, $artifactId, $changes);

        if ($result['status'] === 'not_found') {
            abort(404);
        }

        [$type, $message] = match ($result['status']) {
            'updated' => ['success', 'Sharing updated.'],
            'forbidden' => ['error', 'Only the owner or a team admin can change sharing.'],
            'public_disabled' => ['error', 'Your team has turned off public links.'],
        };

        if ($result['status'] === 'updated') {
            app(ProductAnalytics::class)->artifactShared(
                $user,
                $team,
                'web',
                [
                    'artifact_id' => $artifactId,
                    'sharing' => $validated['sharing'] ?? null,
                    'edit_access' => $validated['edit_access'] ?? null,
                ],
            );
        }

        Inertia::flash('toast', ['type' => $type, 'message' => __($message)]);

        return redirect()->route('artifacts.show', ['artifactId' => $artifactId]);
    }

    /**
     * Add a comment, or a reply with `parent_id`, as the signed-in member. The
     * member must be able to see the artifact, the same rule the viewer uses.
     */
    public function storeComment(Request $request, string $artifactId, ArtifactDirectory $artifacts): RedirectResponse
    {
        abort_unless(ArtifactIdShape::isPermanent($artifactId), 404);

        $user = $request->user();
        [$team] = $this->resolveArtifact($user, $artifactId, $artifacts);

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:'.ArtifactComment::MAX_BODY_LENGTH],
            'parent_id' => ['nullable', 'integer'],
        ]);

        $parentId = null;
        if (isset($validated['parent_id'])) {
            $parent = ArtifactComment::query()
                ->where('team_id', $team->id)
                ->where('artifact_id', $artifactId)
                ->findOrFail($validated['parent_id']);
            $parentId = $parent->parent_id ?? $parent->id;
        }

        DB::transaction(function () use ($team, $artifactId, $parentId, $user, $validated): void {
            $comment = ArtifactComment::query()->create([
                'team_id' => $team->id,
                'artifact_id' => $artifactId,
                'parent_id' => $parentId,
                'author_user_id' => (string) $user->id,
                'author_name' => $user->name,
                'body' => trim($validated['body']),
            ]);

            app(ArtifactEventFeed::class)->appendInCurrentTransaction(
                team: $team,
                eventId: (string) Str::uuid(),
                eventType: 'comment.created',
                artifactId: $artifactId,
                actorId: "user:{$user->id}",
                payload: [
                    'artifact_id' => $artifactId,
                    'comment_id' => $comment->id,
                    'parent_id' => $comment->parent_id,
                ],
                occurredAt: $comment->created_at ?? now(),
            );
        });

        return redirect()->route('artifacts.show', ['artifactId' => $artifactId]);
    }

    /**
     * Resolve or reopen a comment thread.
     */
    public function resolveComment(Request $request, string $artifactId, int $commentId, ArtifactDirectory $artifacts): RedirectResponse
    {
        abort_unless(ArtifactIdShape::isPermanent($artifactId), 404);

        $user = $request->user();
        [$team] = $this->resolveArtifact($user, $artifactId, $artifacts);

        $comment = ArtifactComment::query()
            ->where('team_id', $team->id)
            ->where('artifact_id', $artifactId)
            ->findOrFail($commentId);
        $root = $comment->parent_id !== null ? ArtifactComment::query()->where('team_id', $team->id)->where('artifact_id', $artifactId)->find($comment->parent_id) ?? $comment : $comment;
        $resolve = $request->boolean('resolved', true);

        $alreadyResolved = $root->resolved_at !== null;
        if ($resolve !== $alreadyResolved) {
            DB::transaction(function () use ($root, $resolve, $user, $team, $artifactId): void {
                $root->forceFill([
                    'resolved_at' => $resolve ? now() : null,
                    'resolved_by' => $resolve ? (string) $user->id : null,
                ])->save();

                app(ArtifactEventFeed::class)->appendInCurrentTransaction(
                    team: $team,
                    eventId: (string) Str::uuid(),
                    eventType: 'comment.resolved',
                    artifactId: $artifactId,
                    actorId: "user:{$user->id}",
                    payload: [
                        'artifact_id' => $artifactId,
                        'comment_id' => $root->id,
                        'resolved' => $resolve,
                    ],
                );
            });
        }

        return redirect()->route('artifacts.show', ['artifactId' => $artifactId]);
    }

    /**
     * Open one artifact standalone on its isolated origin, minting a fresh
     * signed link on click so a viewer tab open past the frame TTL still works
     * and bearer tokens stay out of render-time viewer links.
     */
    public function open(Request $request, string $artifactId, ArtifactDirectory $artifacts): RedirectResponse
    {
        abort_unless(ArtifactIdShape::isPermanent($artifactId), 404);

        $selectedVersion = $this->selectedVersion($request);
        $user = $request->user();
        [$team, $artifact] = $this->resolveArtifact($user, $artifactId, $artifacts);

        Gate::authorize('view', $team);

        $url = ($artifact['sharing'] ?? null) === 'public'
            ? ArtifactAccessLink::default()->publicArtifactUrl($team->slug, $artifactId, $selectedVersion)
            : $this->mintSignedArtifactUrl($request, $user, $team, $artifactId, $selectedVersion);

        return redirect()
            ->away($url)
            ->header('Cache-Control', 'no-store')
            ->header('Pragma', 'no-cache')
            ->header('Referrer-Policy', 'no-referrer');
    }

    /**
     * Mint a short-lived signed isolated-origin URL for one member's click or
     * viewer load, auditing the mint without recording the bearer token.
     */
    private function mintSignedArtifactUrl(
        Request $request,
        User $user,
        Team $team,
        string $artifactId,
        ?int $selectedVersion,
    ): string {
        $links = ArtifactAccessLink::default();
        $expiresAt = now()->addMinutes($links->ttlMinutes());
        $url = $links->forArtifact($team->slug, $artifactId, $expiresAt, $selectedVersion, (string) $user->id, $user->isAdminOf($team));

        abort_if($url === null, 503, 'Signed artifact links are not configured on this environment.');

        // `target` carries the artifact and the expiry and nothing else:
        // the token is a bearer credential, so it belongs in the isolated-origin
        // URL and nowhere near an append-only row that is read back on the
        // audit page and exported to SIEM.
        $this->auditLogger->recordForRequest(
            $request,
            AuditEventType::ArtifactLinkMinted,
            $team,
            (string) $user->id,
            "artifact:{$artifactId} expires:".$expiresAt->toIso8601String(),
        );

        return $url;
    }

    /**
     * Download one artifact's entrypoint as an HTML attachment. `getArtifact`
     * for the signed-in member comes first, but the content read itself uses a
     * system credential that can see private artifacts, so it must never be the
     * thing that decides what the member may have: the Private rule is applied
     * to what the content read returned, as the preview and the console do.
     */
    public function download(Request $request, string $artifactId, ArtifactDirectory $artifacts, ArtifactContentSource $content): Response
    {
        abort_unless(ArtifactIdShape::isPermanent($artifactId), 404);

        $user = $request->user();
        [$team, $artifact] = $this->resolveArtifact($user, $artifactId, $artifacts);

        Gate::authorize('view', $team);

        $entry = $content->fetch($team->slug, $artifactId);

        abort_if($entry === null, 404);

        // The same 404 as a missing artifact, so a refusal is not an existence oracle.
        abort_unless(
            ArtifactVisibility::canView($entry['sharing'] ?? null, $entry['owner_user_id'] ?? null, $user, $team),
            404,
        );

        $filename = (Str::slug((string) ($artifact['title'] ?? '')) ?: $artifactId).'.html';

        return response($entry['html'], 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * The artifact packed into one HTML file that opens offline (RUB-563, spec
     * 40). Visibility is decided as for `download`, and every refusal of
     * visibility is the same 404. A bundle the publish contract refuses, or one
     * whose files the Worker does not list, is answered with the reasons in JSON
     * and nothing is packed.
     */
    public function downloadHtml(
        Request $request,
        string $artifactId,
        ArtifactDirectory $artifacts,
        ArtifactContentSource $content,
        StandaloneBundlePacker $packer,
    ): Response|JsonResponse {
        abort_unless(ArtifactIdShape::isPermanent($artifactId), 404);

        $user = $request->user();
        [$team, $artifact] = $this->resolveArtifact($user, $artifactId, $artifacts);

        Gate::authorize('view', $team);

        $entry = $content->fetch($team->slug, $artifactId);

        abort_if($entry === null, 404);

        abort_unless(
            ArtifactVisibility::canView($entry['sharing'] ?? null, $entry['owner_user_id'] ?? null, $user, $team),
            404,
        );

        try {
            $html = $packer->pack($team->slug, $artifactId, $entry);
        } catch (StandalonePackException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'errors' => $exception->errors,
            ], $exception->status);
        }

        $filename = (Str::slug((string) ($artifact['title'] ?? '')) ?: $artifactId).'.html';

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'X-Content-Type-Options' => 'nosniff',
            // A backstop: the file is a download, but if it is ever rendered from
            // the app origin its inline script must not run with the app's access.
            'Content-Security-Policy' => 'sandbox',
        ]);
    }

    /**
     * The engineering handoff pack for a mockup (RUB-564, spec 41): a zip of the
     * bundle with its HANDOFF.md promoted to README.md. Visibility is decided as
     * for `download`, and every refusal of visibility is the same 404. A mockup
     * the pack cannot be built for is answered in JSON with its `code`.
     */
    public function downloadHandoff(
        Request $request,
        string $artifactId,
        ArtifactDirectory $artifacts,
        ArtifactContentSource $content,
        ArtifactTypeResolver $types,
        HandoffPackBuilder $builder,
    ): BinaryFileResponse|JsonResponse {
        abort_unless(ArtifactIdShape::isPermanent($artifactId), 404);

        $user = $request->user();
        [$team, $artifact] = $this->resolveArtifact($user, $artifactId, $artifacts);

        Gate::authorize('view', $team);

        $entry = $content->fetch($team->slug, $artifactId);

        abort_if($entry === null, 404);

        abort_unless(
            ArtifactVisibility::canView($entry['sharing'] ?? null, $entry['owner_user_id'] ?? null, $user, $team),
            404,
        );

        try {
            $path = $builder->build($team->slug, $artifactId, $entry, $types->typesFor($team, [$artifactId])[$artifactId] ?? null);
        } catch (HandoffPackException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'code' => $exception->errorCode,
                'errors' => $exception->errors,
            ], $exception->status);
        }

        $filename = (Str::slug((string) ($artifact['title'] ?? '')) ?: $artifactId).'-handoff.zip';

        return response()->download($path, $filename)->deleteFileAfterSend();
    }

    /**
     * The first of the caller's teams that has this artifact, current team
     * first, or a 404 when no team of theirs owns it. The Worker answers 404
     * for an artifact the caller cannot see, including a private one, so a
     * null from every team is the same 404 as a missing artifact and the
     * caller cannot tell the two apart.
     *
     * @return array{0: Team, 1: array<string, mixed>}
     */
    private function resolveArtifact(User $user, string $artifactId, ArtifactDirectory $artifacts): array
    {
        $found = $this->findArtifact($user, $artifactId, $artifacts);

        abort_if($found === null, 404);

        return $found;
    }

    /**
     * The artifact when one of the caller's own teams owns it, or null. The
     * viewer uses this to decide whether to fall through to the Worker's
     * public read instead of aborting, so a foreign or missing artifact is not
     * a dead end for a public one.
     *
     * @return array{0: Team, 1: array<string, mixed>}|null
     */
    private function findArtifact(User $user, string $artifactId, ArtifactDirectory $artifacts): ?array
    {
        $teams = $user->teams()->orderBy('teams.id')->get();

        if ($user->current_team_id !== null) {
            $currentTeamId = $user->current_team_id;
            $teams = $teams->sortBy(fn (Team $team): int => $team->id === $currentTeamId ? 0 : 1)->values();
        }

        foreach ($teams as $team) {
            $artifact = $artifacts->getArtifact($team->slug, $artifactId);

            // A deleted/revoked artifact must 404 for a signed-in member the
            // same way a missing id does — never a login redirect (RUB-515).
            // The Worker normally answers 404 already; this also covers a row
            // that still carries revoked_at.
            if ($artifact !== null && ($artifact['revoked_at'] ?? null) === null) {
                return [$team, $artifact];
            }
        }

        return null;
    }

    /**
     * The version named by the `version` query, or null for the current one.
     * A malformed value is a 422 rather than a frame built for a version that
     * can only be refused.
     */
    private function selectedVersion(Request $request): ?int
    {
        $validator = Validator::make($request->query(), [
            'version' => ['nullable', 'integer', 'min:1'],
        ]);

        if ($validator->fails()) {
            abort(422, (string) $validator->errors()->first('version'));
        }

        $validated = $validator->validated();

        return isset($validated['version']) ? (int) $validated['version'] : null;
    }

    /**
     * The owning team member's display name for the artifact's owner, or null
     * when the owner has left the team or none was recorded.
     */
    private function ownerName(Team $team, mixed $ownerUserId): ?string
    {
        if (! is_string($ownerUserId) || $ownerUserId === '') {
            return null;
        }

        $name = $team->members()->where('users.id', $ownerUserId)->value('name');

        return is_string($name) ? $name : null;
    }
}
