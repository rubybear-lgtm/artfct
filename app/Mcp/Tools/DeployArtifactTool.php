<?php

namespace App\Mcp\Tools;

use App\Enums\ArtifactType;
use App\Mcp\Resources\ArtifactCard;
use App\Mcp\Support\ArtifactContentWarnings;
use App\Mcp\Support\McpArtifactLink;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpErrorResponse;
use App\Mcp\Support\McpTelemetry;
use App\Mcp\Support\PublishProvenance;
use App\Models\Collection;
use App\Services\Artifacts\ArtifactIdShape;
use App\Services\Artifacts\ArtifactPublish;
use App\Services\Artifacts\ArtifactPublisher;
use App\Services\Artifacts\PublishFailedException;
use App\Services\Billing\DailyPublishLimiter;
use App\Services\Billing\QuotaService;
use App\Services\Collections\CollectionService;
use App\Services\FeatureFlags;
use App\Services\Indexing\ExtractionHeuristics;
use App\Support\ClientIp;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\RendersApp;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Use when the person asks you to publish, share, preview or send a link to a decision, announcement, report, one-pager or other page the team should keep. get_guidance (topic publish) documents the formats and limits. Search first with search_artifacts for a page with the same title and update it with artifact_id and base_version instead of publishing a duplicate. To change part of a page, use edit_artifact instead of resending it, and read it with read_artifact format source first, because the default text has lost its formatting. On a version publish with artifact_id, omitted fields (title, description, sharing, edit_access, collection) keep their previous values. Give one self-contained HTML document in html, or a bundle in files with an entrypoint. Inline `<script>` blocks, `onclick=` handlers, `data:` images and resources from other sites do not load on the served page: put scripts, images and fonts in files. Publishing content that still has an inline `<script>`, `onclick=` or `data:image` returns a warnings array. For markdown, pass files with entrypoint set to a .md path such as README.md (the html parameter rejects markdown). Optional collection adds a newly created artifact to that collection in the same call and requires collections:write. `db: null` turns the database off. Omitting `db` keeps the existing database. The db_* tools and get_guidance topic data hold the data. Always pass base_version with artifact_id (from get_artifact or read_artifact) so updates check for conflicts atomically; workspaces with strict write guards reject updates without base_version, and otherwise omitting it overwrites without a conflict check (`base_version_checked: false`). When overwriting a live public artifact, also pass expected_sharing: "public" (and optionally expected_title). Publishing identical content again returns the same artifact, except that a new artifact with a database is a fresh copy on each create. The returned view_url is where a person opens it; call get_artifact for a fresh one.')]
#[Name('deploy_artifact')]
#[Title('Publish artifact')]
#[IsReadOnly(false)]
#[IsIdempotent(false)]
#[IsDestructive]
#[IsOpenWorld(true)]
#[RendersApp(ArtifactCard::class)]
final class DeployArtifactTool extends Tool
{
    /** @var array<string, mixed> */
    protected ?array $meta = [
        'artfct' => [
            'contractVersion' => '1.0.0',
            'guidanceVersion' => '1.20.0',
            'toolVersion' => '1.2.2',
            'owner' => 'artfct-mcp',
            'requiredScopes' => ['artifacts:deploy'],
            'compatibility' => 'stable',
            'examples' => [[
                'description' => 'Publish a report into an existing collection in one call.',
                'arguments' => [
                    'html' => '<!doctype html><title>Q3 report</title><p>Summary</p>',
                    'sharing' => 'team',
                    'collection' => 'Launch',
                ],
            ], [
                'description' => 'Publish markdown via files so list kind stays markdown.',
                'arguments' => [
                    'files' => [['path' => 'README.md', 'content' => "# Notes\n\nHello"]],
                    'entrypoint' => 'README.md',
                ],
            ]],
        ],
    ];

    private const MAX_HTML_BYTES = 1024 * 1024;

    private const MAX_BUNDLE_FILES = 500;

    private const MAX_BUNDLE_BYTES = 8 * 1024 * 1024;

    private const DEFAULT_ENTRYPOINT = 'index.html';

    private const CONTENT_TYPE = 'text/html; charset=utf-8';

    /**
     * Handle the tool request.
     */
    public function handle(Request $request, QuotaService $quotaService, DailyPublishLimiter $dailyPublish, CollectionService $collections): ResponseFactory
    {
        $startedAt = hrtime(true);
        McpContext::requireScope('artifacts:deploy', 'deploy_artifact');
        $validated = $request->validate([
            'html' => ['nullable', 'string', 'max:1048576'],
            'files' => ['nullable', 'array', 'min:1', 'max:'.self::MAX_BUNDLE_FILES],
            'files.*.path' => ['required', 'string', 'max:255'],
            'files.*.content' => ['required', 'string'],
            'files.*.encoding' => ['nullable', 'string', 'in:utf8,base64'],
            'files.*.content_type' => ['nullable', 'string', 'max:100'],
            'entrypoint' => ['nullable', 'string', 'max:255'],
            'artifact_id' => ['nullable', 'string', 'max:128'],
            'base_version' => ['nullable', 'integer', 'min:1'],
            'expected_sharing' => ['nullable', 'string', 'in:private,team,public'],
            'expected_title' => ['nullable', 'string', 'max:200'],
            'mode' => ['nullable', 'string', 'in:replace,patch'],
            'remove' => ['nullable', 'array', 'max:'.self::MAX_BUNDLE_FILES],
            'remove.*' => ['required', 'string', 'max:255'],
            'artifact_type' => ['nullable', 'string', 'in:'.implode(',', ArtifactType::values())],
            'sharing' => ['nullable', 'string', 'in:private,team,public'],
            'edit_access' => ['nullable', 'string', 'in:view,edit'],
            'tier' => ['nullable', 'string', 'in:public,secure'],
            'title' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:1000'],
            'model' => ['nullable', 'string', 'max:100'],
            'collection' => ['nullable', 'string', 'max:100'],
            // Optional analytics add-on marker. Channel source stays `mcp`;
            // artfct-pstack does not yet send this.
            'source' => ['nullable', 'string', 'in:artfct-pstack'],
            'db' => ['nullable', 'array'],
            'db.collections' => ['required_with:db', 'array', 'min:1', 'max:16'],
            'db.collections.*' => ['nullable', 'array'],
            'db.collections.*.index' => ['nullable', 'string', 'max:64'],
            'db.collections.*.protected_handoffs' => ['nullable', 'boolean'],
            'db.seed' => ['nullable', 'array', 'max:200'],
            'db.seed.*.collection' => ['required', 'string', 'max:64'],
            'db.seed.*.doc_id' => ['required', 'string', 'max:128'],
            'db.seed.*.body' => ['present', 'array'],
            'handoff_fence' => ['nullable', 'array'],
            'handoff_fence.board_id' => ['required_with:handoff_fence', 'string', 'max:128'],
            'handoff_fence.doc_id' => ['required_with:handoff_fence', 'string', 'max:128'],
            'handoff_fence.claim_id' => ['required_with:handoff_fence', 'string', 'max:128'],
            'handoff_fence.idempotency_key' => ['required_with:handoff_fence', 'string', 'min:1', 'max:128'],
        ]);

        // `validated()` drops a collection declared with no fields (an empty map),
        // which is exactly a collection with no index, so read the declared
        // collection names from the request itself and check them here.
        if (isset($validated['db'])) {
            $declared = $request->get('db')['collections'] ?? [];
            foreach (array_keys(is_array($declared) ? $declared : []) as $name) {
                if (! is_string($name) || preg_match('/^[A-Za-z0-9_-][A-Za-z0-9._-]{0,63}$/', $name) !== 1 || in_array($name, ['session', 'batch', 'schema'], true)) {
                    return McpErrorResponse::error(
                        'Collection names use letters, digits, dot, underscore and hyphen (at most 64), may not start with a dot, and may not be session, batch or schema.',
                        'invalid_request',
                    );
                }
            }
            $validated['db']['collections'] = $declared;
        }

        $team = McpContext::team();
        $strictWriteGuards = app(FeatureFlags::class)->enabled('strict-write-guards', $team);

        if (isset($validated['db']) && ! app(FeatureFlags::class)->enabled(DatabaseTool::FEATURE, $team)) {
            app(McpTelemetry::class)->record('deploy_artifact', 'feature_not_enabled', $startedAt);

            return McpErrorResponse::error(
                'The artifact database is not enabled for this workspace yet, so `db` cannot be used. Publish without it.',
                'feature_not_enabled',
            );
        }

        $artifactIdInput = $validated['artifact_id'] ?? null;
        if ($artifactIdInput !== null && ! ArtifactIdShape::isPermanent($artifactIdInput)) {
            return McpErrorResponse::error('`artifact_id` must be the permanent artifact id deploy_artifact returned: 13 lowercase base36 characters or 32 hexadecimal characters.', 'invalid_request');
        }
        $versionPublish = $artifactIdInput !== null;
        $baseVersion = isset($validated['base_version']) ? (int) $validated['base_version'] : null;
        if ($baseVersion !== null && ! $versionPublish) {
            return McpErrorResponse::error('`base_version` only applies when `artifact_id` is given.', 'invalid_request');
        }
        if ($versionPublish && $baseVersion === null && $strictWriteGuards) {
            return McpErrorResponse::error('Updating an existing artifact requires `base_version`. Call `get_artifact` to read the current version first.', 'invalid_request', false, 'get_artifact');
        }

        $mode = $validated['mode'] ?? 'replace';
        /** @var list<string> $remove */
        $remove = array_values($validated['remove'] ?? []);
        if (($mode === 'patch' || $remove !== []) && ! $versionPublish) {
            return McpErrorResponse::error('`mode: "patch"` and `remove` only apply when updating an existing artifact with `artifact_id`.', 'invalid_request');
        }
        if ($remove !== [] && $mode !== 'patch') {
            return McpErrorResponse::error('`remove` requires `mode: "patch"`.', 'invalid_request');
        }
        foreach ($remove as $removePath) {
            if (! $this->isValidPath($removePath) || str_starts_with($removePath, '__artfct/')) {
                return McpErrorResponse::error("Invalid path [{$removePath}] in `remove`: use a relative bundle path without leading slash, `..`, or `__artfct/`.", 'invalid_request');
            }
        }

        // Collection membership only applies to a new artifact; a version
        // publish keeps the existing collections and ignores this field.
        $targetCollection = null;
        $collectionInput = isset($validated['collection']) ? trim($validated['collection']) : '';
        if ($collectionInput !== '' && ! $versionPublish) {
            McpContext::requireScope('collections:write', 'deploy_artifact');
            $targetCollection = $collections->findForTeam(McpContext::team(), $collectionInput);
            if ($targetCollection === null) {
                app(McpTelemetry::class)->record('deploy_artifact', 'collection_not_found', $startedAt);

                return McpErrorResponse::error('That collection was not found in the authenticated workspace. Pass its id or exact name from list_collections, or create it first with create_collection.', 'collection_not_found', false, 'list_collections');
            }
        }

        $hasHtml = isset($validated['html']) && trim($validated['html']) !== '';
        $hasFiles = ! empty($validated['files']);
        if ($mode === 'patch') {
            if ($hasHtml) {
                return McpErrorResponse::error('`mode: "patch"` uses `files` and/or `remove`, not `html`.', 'invalid_request');
            }
            if (! $hasFiles && $remove === []) {
                return McpErrorResponse::error('`mode: "patch"` requires at least one file in `files` or one path in `remove`.', 'invalid_request');
            }
        } elseif ($hasHtml === $hasFiles) {
            return McpErrorResponse::error('Provide either `html` (one document) or `files` (a bundle), not both and not neither.', 'invalid_request');
        }

        // Choice (RUB-515): reject markdown in `html` rather than convert it.
        // Agents must use `files` + `entrypoint: README.md` so list kind stays
        // `markdown`. Raw markdown is stored as text/markdown; the Worker is
        // the sole HTML renderer (strips raw HTML on serve).
        if ($hasHtml && ExtractionHeuristics::looksLikeMarkdown(trim($validated['html']))) {
            return McpErrorResponse::error(
                'The `html` parameter expects HTML, not markdown. Publish markdown with `files` and `entrypoint` set to a `.md` path such as `README.md`.',
                'invalid_request',
            );
        }

        $bundle = $hasFiles
            ? $this->bundleFromFiles(
                $validated['files'],
                $validated['entrypoint'] ?? ($mode === 'patch' ? '' : self::DEFAULT_ENTRYPOINT),
                requireEntrypoint: $mode !== 'patch',
            )
            : ($mode === 'patch'
                ? ['entrypoint' => $validated['entrypoint'] ?? '', 'files' => []]
                : $this->bundleFromHtml(trim($validated['html'])));

        if (is_string($bundle)) {
            return McpErrorResponse::error($bundle, 'invalid_request');
        }

        $entrypoint = $bundle['entrypoint'];
        $files = $bundle['files'];

        if ($mode === 'patch') {
            foreach ($files as $path => $file) {
                if (str_ends_with(strtolower($path), '.json')) {
                    json_decode($file['bytes']);
                    if (json_last_error() !== JSON_ERROR_NONE) {
                        return McpErrorResponse::error("Patched JSON file [{$path}] is not valid JSON: ".json_last_error_msg(), 'invalid_request');
                    }
                }
            }
        }

        // Markdown entrypoints keep raw bytes (and text/markdown) for type
        // inference and Worker-side render — never pre-render to HTML here.
        $typeSourceBytes = $files[$entrypoint]['bytes'] ?? '';

        $totalBytes = 0;
        foreach ($files as $file) {
            $totalBytes += strlen($file['bytes']);
        }
        $entryBytes = $files[$entrypoint]['bytes'] ?? '';
        $dbGiven = array_key_exists('db', $validated);
        $dbFragment = $dbGiven && $validated['db'] !== null ? $this->databaseManifest($validated['db']) : null;
        $hasKnownDatabase = ($versionPublish && ! $dbGiven) ? null : ($dbFragment !== null);
        $warnings = ArtifactContentWarnings::for($files, $hasKnownDatabase);

        if ($mode !== 'patch' && ($totalBytes < 1 || $totalBytes > ($hasFiles ? self::MAX_BUNDLE_BYTES : self::MAX_HTML_BYTES))) {
            return McpErrorResponse::error($hasFiles ? 'The bundle must be between 1 byte and 8 MB in total.' : 'The HTML payload must be between 1 byte and 1 MB.', 'payload_too_large');
        }
        if ($mode === 'patch' && $totalBytes > self::MAX_BUNDLE_BYTES) {
            return McpErrorResponse::error('The patch files exceed the 8 MB bundle limit.', 'payload_too_large');
        }

        $actor = McpContext::actor();
        $httpRequest = McpContext::httpRequest();
        $titleProvided = array_key_exists('title', $validated) && ($mode !== 'patch' || $validated['title'] !== null);
        $descriptionProvided = array_key_exists('description', $validated) && ($mode !== 'patch' || $validated['description'] !== null);
        $title = $titleProvided
            ? ($validated['title'] ?? $this->extractTitle($entryBytes))
            : ($mode === 'patch' && $entryBytes === '' ? '' : $this->extractTitle($entryBytes));
        $fallbackDescription = $mode === 'patch' && $entryBytes === ''
            ? ''
            : (ExtractionHeuristics::metaContent($entryBytes, 'description')
                ?? ExtractionHeuristics::metaContent($entryBytes, 'artfct:search')
                ?? $title);
        $description = $descriptionProvided
            ? ($validated['description'] ?? $fallbackDescription)
            : $fallbackDescription;

        try {
            $published = app(ArtifactPublisher::class)->publish(new ArtifactPublish(
                team: $team,
                actor: $actor,
                credentialToken: (string) $httpRequest->bearerToken(),
                files: $files,
                entrypoint: $entrypoint,
                startedAt: $startedAt,
                title: $title,
                titleProvided: $titleProvided,
                description: $description,
                descriptionProvided: $descriptionProvided,
                sharing: $validated['sharing']
                    ?? $this->sharingForTier($validated['tier'] ?? null)
                    ?? 'team',
                editAccess: $validated['edit_access'] ?? 'view',
                artifactId: $artifactIdInput,
                baseVersion: $baseVersion,
                collection: $targetCollection,
                provenance: PublishProvenance::for('deploy_artifact', $validated['model'] ?? null),
                declaredType: isset($validated['artifact_type']) ? ArtifactType::from($validated['artifact_type']) : null,
                source: 'mcp',
                publisher: $validated['source'] ?? null,
                tool: 'deploy_artifact',
                ip: ClientIp::for($httpRequest),
                userAgent: $httpRequest->userAgent() ?? 'unknown',
                clientName: is_string($clientName = $httpRequest->header('MCP-Client-Name')) && trim($clientName) !== '' ? trim($clientName) : null,
                db: $dbFragment,
                dbGiven: $dbGiven,
                mode: $mode,
                remove: $remove,
                expectedSharing: $validated['expected_sharing'] ?? null,
                expectedTitle: $validated['expected_title'] ?? null,
                requirePublicConfirmation: $strictWriteGuards,
                handoffFence: isset($validated['handoff_fence']) ? [
                    'board_id' => (string) $validated['handoff_fence']['board_id'],
                    'doc_id' => (string) $validated['handoff_fence']['doc_id'],
                    'claim_id' => (string) $validated['handoff_fence']['claim_id'],
                    'idempotency_key' => (string) $validated['handoff_fence']['idempotency_key'],
                ] : null,
            ));
        } catch (PublishFailedException $exception) {
            return McpErrorResponse::error(
                $exception->getMessage(),
                $exception->errorCode,
                $exception->retryable,
                $exception->nextAction,
                $exception->details,
            );
        }

        $artifactId = $published['id'];
        $link = McpArtifactLink::forArtifact($team->slug, $artifactId, $published['tier'], $published['url']);

        if ($link instanceof ResponseFactory) {
            app(McpTelemetry::class)->record('deploy_artifact', McpArtifactLink::ERROR_CODE, $startedAt, $artifactId);

            return $link;
        }

        $result = [
            'id' => $artifactId,
            'artifact_type' => $published['artifact_type'],
            'view_url' => $link,
            'sharing' => $published['sharing'],
            'version' => $published['version'],
            'created' => $published['created'],
            'title' => $published['title'],
            'organization' => $team->slug,
            'organization_name' => $team->name,
        ];

        if ($warnings !== []) {
            $result['warnings'] = $warnings;
        }

        if ($targetCollection instanceof Collection) {
            $result['collection_id'] = $targetCollection->id;
            $result['collection'] = $targetCollection->name;
        }

        if ($versionPublish) {
            $result['base_version_checked'] = $baseVersion !== null;
        }

        if (isset($published['handoff_version'])) {
            $result['handoff_version'] = $published['handoff_version'];
        }

        return Response::structured($result);
    }

    /**
     * The manifest's `db` section in the shape the Worker expects. PHP turns an
     * empty map into `[]`, which is not a JSON object, so each empty map is
     * sent as `{}`.
     *
     * @param  array<string, mixed>  $db
     * @return array<string, mixed>
     */
    private function databaseManifest(array $db): array
    {
        $collections = [];
        foreach ($db['collections'] ?? [] as $name => $declaration) {
            $entry = [];
            if (is_array($declaration)) {
                if (isset($declaration['index'])) {
                    $entry['index'] = $declaration['index'];
                }
                if (! empty($declaration['protected_handoffs'])) {
                    $entry['protected_handoffs'] = true;
                }
            }
            $collections[$name] = $entry === [] ? new \stdClass : $entry;
        }

        return [
            'collections' => $collections,
            'seed' => array_values(array_map(static fn (array $row): array => [
                'collection' => $row['collection'],
                'doc_id' => $row['doc_id'],
                'body' => $row['body'] === [] ? new \stdClass : $row['body'],
            ], $db['seed'] ?? [])),
        ];
    }

    /**
     * Get the tool's input schema.
     *
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'html' => $schema->string()->max(self::MAX_HTML_BYTES)->description('A self-contained HTML document, without inline scripts, onclick handlers, data: images or outside resources (they do not load; put scripts, images and fonts in `files`). Markdown is refused here — use `files` with `entrypoint: README.md` instead. Give this or `files`, not both.')->nullable(),
            'files' => $schema->array()->items($schema->object([
                'path' => $schema->string()->max(255)->description('Relative path inside the bundle, e.g. `index.html`, `README.md` or `assets/app.css`. No leading slash, `..` or backslashes.')->required(),
                'content' => $schema->string()->description('The file content.')->required(),
                'encoding' => $schema->string()->enum(['utf8', 'base64'])->description('How `content` is encoded: utf8 (default, for text) or base64 (for images, fonts and other binary files).')->nullable(),
                'content_type' => $schema->string()->max(100)->description('Optional media type; inferred from the file extension when omitted.')->nullable(),
            ]))->max(self::MAX_BUNDLE_FILES)->description('A multi-file bundle (up to 500 files, 8 MB in total) in place of `html`. For markdown, include a `.md`/`.markdown` entrypoint such as `README.md`. Pages reference other files by relative path.')->nullable(),
            'entrypoint' => $schema->string()->max(255)->description('Path of the file people open first; defaults to `index.html`. Must be one of `files`. Use `README.md` (or another `.md`/`.markdown` path) to publish markdown.')->nullable(),
            'artifact_id' => $schema->string()->max(128)->description('To update an artifact you published before, pass its id; this publishes a new version with the same link instead of a new artifact. Omitted title, description, sharing, edit_access and collection keep their previous values.')->nullable(),
            'artifact_type' => $schema->string()->enum(ArtifactType::values())->description('What this is: report, table, document, mockup, slide_deck, dashboard, post, design_system or other. Optional; inferred from the content when omitted, and a later version keeps a type you declared.')->nullable(),
            'base_version' => $schema->integer()->min(1)->description('Pass with `artifact_id`: the version your change is built on (from get_artifact or read_artifact). Enforced atomically by the Worker; if the artifact moved on, nothing is published and stale_base returns live_version. Required when strict write guards are enabled.')->nullable(),
            'expected_sharing' => $schema->string()->enum(['private', 'team', 'public'])->description('With `artifact_id`: pass `"public"` to confirm overwriting a live `public` artifact (required when strict write guards are enabled).')->nullable(),
            'expected_title' => $schema->string()->max(200)->description('Optional with `artifact_id` and `expected_sharing: "public"`: confirms the live public artifact title matches before overwriting.')->nullable(),
            'mode' => $schema->string()->enum(['replace', 'patch'])->description('With `artifact_id`: `replace` (default) replaces the whole bundle; `patch` carries over unchanged files and only adds/overwrites `files` and deletes paths in `remove`.')->nullable(),
            'remove' => $schema->array()->items($schema->string()->max(255))->max(self::MAX_BUNDLE_FILES)->description('With `artifact_id` and `mode: "patch"`: relative file paths to remove from the bundle (cannot remove the entrypoint without replacing it).')->nullable(),
            'sharing' => $schema->string()->enum(['private', 'team', 'public'])->description('Who can open it: team (default, everyone on your team), private (only you and team admins) or public (anyone with the link). A version published with `artifact_id` never changes sharing.')->nullable(),
            'edit_access' => $schema->string()->enum(['view', 'edit'])->description('Whether the people it is shared with can publish new versions. Defaults to view. A version published with `artifact_id` never changes it.')->nullable(),
            'tier' => $schema->string()->enum(['public', 'secure'])->description('Deprecated alias for sharing on input only; use sharing. Not returned in the response.')->nullable(),
            'title' => $schema->string()->max(200)->description('Optional title; defaults to the document title on create. On a version publish, omit to keep the previous title.')->nullable(),
            'description' => $schema->string()->max(1000)->description('Optional summary used in search results. On a version publish, omit to keep the previous description.')->nullable(),
            'model' => $schema->string()->max(100)->description('Optional model name for provenance.')->nullable(),
            'collection' => $schema->string()->max(100)->description('Optional workspace collection name or numeric id. On a new publish, adds the artifact to that collection (requires collections:write). Ignored when publishing a new version with `artifact_id` (membership is kept).')->nullable(),
            'source' => $schema->string()->enum(['artfct-pstack'])->description('Optional. Set to `artfct-pstack` when the artfct-pstack add-on publishes the artifact, so analytics can tell that path apart from other MCP clients. Omit otherwise.')->nullable(),
            'db' => $schema->object([
                'collections' => $schema->object()->description('Map of collection name to {index: field name, protected_handoffs?: boolean}, e.g. {"cards": {"index": "column"}}. `index` is the one field db_list can filter on.')->required(),
                'seed' => $schema->array()->items($schema->object([
                    'collection' => $schema->string()->required(),
                    'doc_id' => $schema->string()->required(),
                    'body' => $schema->object()->required(),
                ]))->description('Starter records written once when the artifact is first published, never on a new version.')->nullable(),
            ])->description('Give the artifact a shared database. Only for teams that have the artifact database.')->nullable(),
            'handoff_fence' => $schema->object([
                'board_id' => $schema->string()->required(),
                'doc_id' => $schema->string()->required(),
                'claim_id' => $schema->string()->required(),
                'idempotency_key' => $schema->string()->required(),
            ])->description('Optional atomic handoff claim fence for version publishes. Verifies your active claim and records result_version in the same transaction.')->nullable(),
        ];
    }

    /**
     * @param  list<array{path: string, content: string, encoding?: ?string, content_type?: ?string}>  $input
     * @return array{entrypoint: string, files: array<string, array{path: string, bytes: string, content_type: string, sha256: string}>}|string An error message when the bundle is invalid.
     */
    private function bundleFromFiles(array $input, string $entrypoint, bool $requireEntrypoint = true): array|string
    {
        $files = [];
        foreach ($input as $file) {
            $path = $file['path'];
            if (! $this->isValidPath($path)) {
                return "Invalid file path [{$path}]: use a relative path without a leading slash, `..`, empty segments, backslashes or colons.";
            }
            // Spec 20 reserves `__artfct/` for the artifact database endpoint on
            // the artifact origin; a bundle path there would shadow the db.
            if (str_starts_with($path, '__artfct/')) {
                return "File path [{$path}] is reserved: paths under `__artfct/` serve the artifact database, so pages cannot bundle files there.";
            }
            if (isset($files[$path])) {
                return "Duplicate file path [{$path}].";
            }

            $bytes = ($file['encoding'] ?? 'utf8') === 'base64'
                ? base64_decode($file['content'], true)
                : $file['content'];
            if ($bytes === false) {
                return "File [{$path}] is not valid base64.";
            }

            $files[$path] = [
                'path' => $path,
                'bytes' => $bytes,
                'content_type' => $file['content_type'] ?? $this->contentTypeFor($path),
                'sha256' => hash('sha256', $bytes),
            ];
        }

        if ($requireEntrypoint && (! $this->isValidPath($entrypoint) || ! isset($files[$entrypoint]))) {
            return "The entrypoint [{$entrypoint}] must be one of the files in the bundle.";
        }

        if (! $requireEntrypoint && $entrypoint !== '' && ! $this->isValidPath($entrypoint)) {
            return "Invalid entrypoint path [{$entrypoint}]: use a relative path without a leading slash, `..`, empty segments, backslashes or colons.";
        }

        return ['entrypoint' => $entrypoint, 'files' => $files];
    }

    /**
     * @return array{entrypoint: string, files: array<string, array{path: string, bytes: string, content_type: string, sha256: string}>}
     */
    private function bundleFromHtml(string $html): array
    {
        return [
            'entrypoint' => self::DEFAULT_ENTRYPOINT,
            'files' => [self::DEFAULT_ENTRYPOINT => [
                'path' => self::DEFAULT_ENTRYPOINT,
                'bytes' => $html,
                'content_type' => self::CONTENT_TYPE,
                'sha256' => hash('sha256', $html),
            ]],
        ];
    }

    /** Mirrors the Worker's `is_valid_relative_path`, so a bad path is named here instead of refused opaquely there. */
    private function isValidPath(string $path): bool
    {
        return $path !== ''
            && strlen($path) <= 255
            && ! str_starts_with($path, '/')
            && ! str_contains($path, '\\')
            && ! str_contains($path, ':')
            && ! in_array('..', explode('/', $path), true)
            && ! in_array('', explode('/', $path), true);
    }

    private function contentTypeFor(string $path): string
    {
        return ArtifactPublisher::contentTypeFor($path);
    }

    /** The sharing a deprecated `tier` alias names, or null when it names none. */
    private function sharingForTier(?string $tier): ?string
    {
        return match ($tier) {
            'secure' => 'team',
            'public' => 'public',
            'private' => 'private',
            default => null,
        };
    }

    private function extractTitle(string $html): string
    {
        if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $matches) === 1) {
            $title = trim(strip_tags($matches[1]));

            if ($title !== '') {
                return Str::limit($title, 200, '');
            }
        }

        $heading = ExtractionHeuristics::titleFromHtml($html);
        if ($heading !== null) {
            return Str::limit($heading, 200, '');
        }

        return 'Untitled artifact';
    }
}
