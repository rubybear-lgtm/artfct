<?php

namespace App\Mcp\Tools;

use App\Enums\PreferenceKey;
use App\Mcp\Support\McpContext;
use App\Models\User;
use App\Services\Preferences\PreferenceStore;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('read_plugin_settings')]
#[Title('Read Artfct settings')]
#[Description('Use when the host opens the Artfct plugin settings.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
final class ReadPluginSettingsTool extends OpenAiUiTool
{
    public const WORKSPACE_DEFAULT = 'workspace default';

    public function handle(PreferenceStore $preferences): ResponseFactory
    {
        McpContext::requireScope('artifacts:read', 'read_plugin_settings');
        $actor = McpContext::actor();
        $user = ctype_digit($actor) ? User::query()->find((int) $actor) : null;
        $key = PreferenceKey::SaveToArtfct;
        $effective = $preferences->effective($user, McpContext::team())[$key->value];

        return Response::structured([
            'schema' => [
                'type' => 'object',
                'properties' => [
                    $key->value => [
                        'type' => 'string',
                        'title' => 'Save reusable work to Artfct',
                        'description' => 'Choose whether your AI may offer to save work you did not ask to publish. The current workspace default applies when you have no personal choice.',
                        'enum' => [self::WORKSPACE_DEFAULT, ...$key->values()],
                    ],
                ],
            ],
            'values' => [
                $key->value => $effective['source'] === 'user' ? $effective['value'] : self::WORKSPACE_DEFAULT,
            ],
        ]);
    }

    /** @return array<string, mixed> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'schema' => $schema->object()->required(),
            'values' => $schema->object()->required(),
        ];
    }
}
