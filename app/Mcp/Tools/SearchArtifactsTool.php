<?php

namespace App\Mcp\Tools;

use App\Enums\ArtifactType;
use App\Enums\ReviewLabel;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpErrorResponse;
use App\Mcp\Support\McpTelemetry;
use App\Mcp\Support\McpTimestamp;
use App\Services\Artifacts\ArtifactViewLink;
use App\Services\Billing\PlanGateException;
use App\Services\Search\CollectionNotFoundException;
use App\Services\Search\SearchResult;
use App\Services\Search\SearchService;
use App\Support\ClientIp;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Use when the person asks what the team agreed, about a product decision, an announcement, or anything the team already wrote or published. Search in their words, then read_artifact on a promising id and cite id and version; a snippet is only a short excerpt. get_guidance (topic search) documents the formats and limits. Searches by meaning, provenance, repository, agent or date and returns summaries, snippets and a view_url per result, never full contents. If the first search is thin, rephrase once or twice before saying not found. For a list by owner, date or collection, use list_artifacts instead.')]
#[Name('search_artifacts')]
#[Title('Search artifacts')]
#[IsReadOnly]
#[IsIdempotent]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
final class SearchArtifactsTool extends Tool
{
    /** @var array<string, mixed> */
    protected ?array $meta = [
        'artfct' => [
            'contractVersion' => '1.0.0',
            'guidanceVersion' => '1.22.0',
            'toolVersion' => '1.0.0',
            'owner' => 'artfct-mcp',
            'requiredScopes' => ['artifacts:read'],
            'compatibility' => 'stable',
            'examples' => [[
                'description' => 'Find an existing dashboard before generating a new one.',
                'arguments' => ['query' => 'status dashboard', 'limit' => 5],
            ]],
        ],
    ];

    /**
     * Handle the tool request.
     */
    public function handle(Request $request, SearchService $search): ResponseFactory
    {
        $startedAt = hrtime(true);
        McpContext::requireScope('artifacts:read', 'search_artifacts');
        $validated = $request->validate([
            'query' => ['required', 'string', 'min:1', 'max:500'],
            'repo' => ['nullable', 'string', 'max:500'],
            'agent' => ['nullable', 'string', 'max:100'],
            'since' => ['nullable', 'date'],
            'collection' => ['nullable', 'string', 'max:100'],
            'artifact_type' => ['nullable', 'string', 'in:'.implode(',', ArtifactType::values())],
            'changed_since' => ['nullable', 'date'],
            'review_status' => ['nullable', Rule::in(ReviewLabel::values())],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $team = McpContext::team();
        $httpRequest = McpContext::httpRequest();

        if (! config('indexing.enabled')) {
            app(McpTelemetry::class)->record('search_artifacts', 'search_not_configured', $startedAt);

            return McpErrorResponse::error(
                'Search is not enabled for this workspace yet.',
                'search_not_configured',
                false,
                'enable_indexing',
            );
        }

        try {
            $results = $search->search(
                $team,
                $validated['query'],
                [
                    'repo' => $validated['repo'] ?? null,
                    'agent' => $validated['agent'] ?? null,
                    'since' => $validated['since'] ?? null,
                    'collection' => $validated['collection'] ?? null,
                    'artifact_type' => $validated['artifact_type'] ?? null,
                    'changed_since' => $validated['changed_since'] ?? null,
                    'review_status' => $validated['review_status'] ?? null,
                ],
                (int) ($validated['limit'] ?? 10),
                actor: McpContext::actor(),
                ip: ClientIp::for($httpRequest),
                userAgent: $httpRequest->userAgent() ?? 'mcp',
                source: 'mcp',
            );
        } catch (CollectionNotFoundException $exception) {
            app(McpTelemetry::class)->record('search_artifacts', 'collection_not_found', $startedAt);

            return McpErrorResponse::error($exception->getMessage(), 'collection_not_found');
        } catch (PlanGateException $exception) {
            app(McpTelemetry::class)->record('search_artifacts', 'plan_upgrade_required', $startedAt);

            return McpErrorResponse::error($exception->getMessage(), 'plan_upgrade_required', false, 'upgrade_plan');
        } catch (\Throwable $exception) {
            report($exception);
            app(McpTelemetry::class)->record('search_artifacts', 'error', $startedAt);

            if (str_contains($exception->getMessage(), 'must be configured')
                || str_contains($exception->getMessage(), 'not implemented')) {
                return McpErrorResponse::error(
                    'Search is not enabled for this workspace yet.',
                    'search_not_configured',
                    false,
                    'enable_indexing',
                );
            }

            return McpErrorResponse::error('The artifact search service is temporarily unavailable.', 'upstream_unavailable', true);
        }

        $payload = [
            'results' => array_map(fn (SearchResult $result): array => [
                'id' => $result->id,
                'title' => $result->title,
                'artifact_type' => $result->artifactType,
                'version' => $result->version,
                'updated_at' => McpTimestamp::format($result->updatedAt),
                'description' => $result->description,
                // Search results are workspace artifacts; the index carries no
                // tier, so every one of them links through the app's open
                // route. That route is the link that is correct either way: it
                // authorizes the viewer, then either redirects a public
                // artifact to its credential-less `/p/{id}` URL without
                // minting, or mints a signed link for a secure one.
                'view_url' => ArtifactViewLink::forArtifact($team->slug, $result->id, null),
                // Longer than the UI snippet: an MCP caller cannot open the artifact, so the excerpt is the evidence it answers from.
                'snippet' => $result->excerpt !== '' ? $result->excerpt : $result->snippet,
                'provenance' => [
                    'agent' => $result->agent,
                    'repo_url' => $result->repoUrl,
                    'commit_sha' => $result->commitSha,
                    'model' => $result->model,
                ],
                // displayScore from SearchRanking — the same value results are
                // ordered by (exact/near title bands, then similarity).
                'score' => $result->score,
                // The review standing at this version, or null when the caller
                // cannot open the page or it has no review. Never comment text.
                'review' => $result->review,
                // Which text the snippet came from, and its version: the indexed page or a closing note.
                'text' => ['source' => $result->textSource, 'version' => $result->textVersion],
            ], $results),
        ];

        if ($results === []) {
            $payload['hint'] = 'No artifacts matched. Try fewer filters, a broader query, or list_collections / list_artifacts to confirm what is in this workspace.';
        }

        app(McpTelemetry::class)->record('search_artifacts', 'success', $startedAt);

        return Response::structured($payload);
    }

    /**
     * Get the tool's input schema.
     *
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->min(1)->max(500)->description('The natural-language search query.')->required(),
            'repo' => $schema->string()->max(500)->description('Optional exact repository URL.')->nullable(),
            'agent' => $schema->string()->max(100)->description('Optional agent identity filter.')->nullable(),
            'since' => $schema->string()->description('Optional ISO-8601 date/time lower bound.')->nullable(),
            'collection' => $schema->string()->max(100)->description('Optional collection name or numeric id. Unknown collections return collection_not_found (same as list_artifacts).')->nullable(),
            'artifact_type' => $schema->string()->enum(ArtifactType::values())->description('Optional type filter: report, table, document, mockup, slide_deck, dashboard, post, design_system or other.')->nullable(),
            'changed_since' => $schema->string()->description('Optional ISO-8601 time: only artifacts updated at or after it, to find sources that changed since you last read them.')->nullable(),
            'review_status' => $schema->string()->enum(ReviewLabel::values())->description('Optional review filter: open, approved (a person approved the current version), changes_requested or unreviewed.')->nullable(),
            'limit' => $schema->integer()->min(1)->max(50)->description('Maximum number of results, from 1 to 50.')->nullable(),
        ];
    }
}
