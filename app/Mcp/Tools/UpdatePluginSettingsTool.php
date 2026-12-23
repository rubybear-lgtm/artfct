<?php

namespace App\Mcp\Tools;

use App\Enums\PreferenceKey;
use App\Mcp\Support\McpContext;
use App\Services\Governance\AuditLogger;
use App\Services\Preferences\PreferenceStore;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('update_plugin_settings')]
#[Title('Update Artfct settings')]
#[Description('Use when the person changes their own save preference in the Artfct plugin settings.')]
#[IsReadOnly(false)]
#[IsIdempotent]
#[IsDestructive]
#[IsOpenWorld(false)]
final class UpdatePluginSettingsTool extends OpenAiUiTool
{
    public function handle(Request $request, SetPreferenceTool $setPreference, PreferenceStore $preferences, AuditLogger $audit): Response|ResponseFactory
    {
        McpContext::requireScope('artifacts:read', 'update_plugin_settings');
        $key = PreferenceKey::SaveToArtfct;
        $validated = $request->validate([
            'set' => ['required', 'array:'.$key->value],
            'set.'.$key->value => ['required', 'string', Rule::in([ReadPluginSettingsTool::WORKSPACE_DEFAULT, ...array_keys($key->retiredValues()), ...$key->values()])],
        ]);
        $value = $validated['set'][$key->value];
        $update = $setPreference->handle(new Request([
            'key' => $key->value,
            'value' => $value,
            'clear' => $value === ReadPluginSettingsTool::WORKSPACE_DEFAULT,
        ]), $preferences, $audit);

        if ($update instanceof Response || $update->getStructuredContent() === null) {
            return $update;
        }

        return Response::structured([
            'values' => [$key->value => $key->canonical($value)],
            ...array_filter(['notice' => $key->retiredNotice($value)]),
        ]);
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        $key = PreferenceKey::SaveToArtfct;

        return [
            'set' => $schema->object([
                $key->value => $schema->string()->enum([ReadPluginSettingsTool::WORKSPACE_DEFAULT, ...array_keys($key->retiredValues()), ...$key->values()])->description('The earlier value `always` is accepted from older plugins and works as `ask`.')->required(),
            ])->required(),
        ];
    }

    /** @return array<string, mixed> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'values' => $schema->object()->required(),
            'notice' => $schema->string()->description('Set when the chosen value was replaced by another one, with the reason.'),
        ];
    }
}
