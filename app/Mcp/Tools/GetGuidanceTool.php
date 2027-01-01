<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\ArtifactGuidance;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpErrorResponse;
use App\Models\User;
use App\Services\FeatureFlags;
use App\Services\Onboarding\OnboardingChecklist;
use App\Services\Templates\TemplateCatalog;
use App\Services\Templates\TemplateListing;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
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

#[Description('Use when you are about to author, publish, search, comment, use a board\'s data, pull a template or set up Artfct. Call it before you write the page, not after. Pass intent (dashboard, report, diagram, deck, doc, board, wiki, mockup, other) for recommended topics, routing rules and available templates in one call, or pass topic (publish, search, collaborate, data, onboarding, templates, kanban, team-wiki, announcements, handoffs, context-post, team-doc, handoff, design, diagrams, dataviz, editorial). Pass host with onboarding, the app you run in.')]
#[Name('get_guidance')]
#[Title('Get guidance')]
#[IsReadOnly]
#[IsIdempotent]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
final class GetGuidanceTool extends Tool
{
    /** @var array<string, mixed> */
    protected ?array $meta = [
        'artfct' => [
            'contractVersion' => '1.0.0',
            'guidanceVersion' => '1.22.0',
            'toolVersion' => '1.2.1',
            'owner' => 'artfct-mcp',
            'requiredScopes' => [],
            'compatibility' => 'stable',
            'examples' => [[
                'description' => 'Get routing, taste topics, and available templates before building a dashboard.',
                'arguments' => ['intent' => 'dashboard'],
            ], [
                'description' => 'Read the publishing rules before sharing a report.',
                'arguments' => ['topic' => 'publish'],
            ]],
        ],
    ];

    public function handle(
        Request $request,
        OnboardingChecklist $checklist,
        TemplateCatalog $catalog,
        FeatureFlags $gates,
    ): ResponseFactory {
        // Accept any string first so an unknown topic or intent can list the
        // allowed values instead of Laravel's generic `in:` validation message.
        $validated = $request->validate([
            'topic' => ['nullable', 'string', 'max:100'],
            'intent' => ['nullable', 'string', 'max:100'],
            'host' => ['nullable', 'string', 'max:100'],
        ]);

        $topic = $validated['topic'] ?? null;
        $intent = $validated['intent'] ?? null;
        $host = $validated['host'] ?? null;

        if ($topic === null && $intent === null) {
            return McpErrorResponse::error(
                'Provide either topic ('.implode(', ', ArtifactGuidance::TOPICS).') or intent ('.implode(', ', ArtifactGuidance::INTENTS).').',
                'invalid_request',
            );
        }

        $intentPayload = null;
        if ($intent !== null) {
            $intentPayload = ArtifactGuidance::intent($intent);

            if ($intentPayload === null) {
                return McpErrorResponse::error(
                    'Unknown guidance intent. Allowed intents: '.implode(', ', ArtifactGuidance::INTENTS).'.',
                    'invalid_request',
                );
            }

            $team = McpContext::team();
            if ($gates->enabled('artifact-templates', $team)) {
                $availableTemplates = TemplateListing::summaries($catalog, $gates, $team);
                $availableKeys = array_column(
                    array_values(array_filter(
                        $availableTemplates,
                        static fn (array $template): bool => $template['available'],
                    )),
                    'key',
                );
                $intentPayload['templates'] = $availableTemplates;
                $intentPayload['preferred_templates'] = array_values(array_intersect(
                    $intentPayload['preferred_templates'],
                    $availableKeys,
                ));
            } else {
                $intentPayload['templates'] = [];
                $intentPayload['preferred_templates'] = [];
            }
        }

        if ($topic === null) {
            return Response::structured($intentPayload);
        }

        if ($topic === 'onboarding' && $host !== null && ! array_key_exists($host, ArtifactGuidance::HOST_MODES)) {
            return McpErrorResponse::error(
                'Unknown host. Allowed hosts: '.implode(', ', array_keys(ArtifactGuidance::HOST_MODES)).'.',
                'invalid_request',
            );
        }

        $guidance = ArtifactGuidance::topic($topic, $host);

        if ($guidance === null) {
            return McpErrorResponse::error(
                'Unknown guidance topic. Allowed topics: '.implode(', ', ArtifactGuidance::TOPICS).'.',
                'invalid_request',
            );
        }

        // Where this person left off, so a set-up that stopped resumes and a
        // second run does not repeat finished steps. With no host the default
        // `portable` steps are tracked; only `unknown` (hybrid) has none yet.
        if ($topic === 'onboarding' && ($guidance['mode'] ?? 'hybrid') !== 'hybrid') {
            $actorId = McpContext::actor();
            $actor = ctype_digit($actorId) ? User::query()->find((int) $actorId) : null;

            if ($actor !== null) {
                $guidance = [...$guidance, ...$checklist->report($actor, McpContext::team(), $guidance['mode'])];
            }
        }

        if ($intentPayload !== null) {
            $guidance = [
                ...$guidance,
                'intent' => $intentPayload['intent'],
                'recommended_topics' => $intentPayload['recommended_topics'],
                'routing_rules' => $intentPayload['routing_rules'],
                'preferred_templates' => $intentPayload['preferred_templates'],
                'templates' => $intentPayload['templates'],
            ];
        }

        return Response::structured($guidance);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'topic' => $schema->string()->enum(ArtifactGuidance::TOPICS)->description(implode(', ', ArtifactGuidance::TOPICS).'.')->nullable(),
            'intent' => $schema->string()->enum(ArtifactGuidance::INTENTS)->description('Authoring intent for one-call routing and inline templates: '.implode(', ', ArtifactGuidance::INTENTS).'.')->nullable(),
            'host' => $schema->string()->enum(array_keys(ArtifactGuidance::HOST_MODES))->description('Only for onboarding: the app you run in. Use portable, or leave it out, if you are not sure.')->nullable(),
        ];
    }
}
