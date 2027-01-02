<?php

namespace App\Mcp\Servers;

use App\Mcp\Methods\ChatGptCallTool;
use App\Mcp\Methods\ChatGptListTools;
use App\Mcp\Methods\ListToolsWithAnnotationTitles;
use App\Mcp\Methods\ReviewNoticeCallTool;
use App\Mcp\Resources\ArtifactCard;
use App\Mcp\Resources\LibraryBrowser;
use App\Mcp\Resources\ReviewCard;
use App\Mcp\Support\ArtifactGuidance;
use App\Mcp\Tools\AddArtifactCommentTool;
use App\Mcp\Tools\AddCollectionArtifactTool;
use App\Mcp\Tools\BrowseLibraryTool;
use App\Mcp\Tools\CreateCollectionTool;
use App\Mcp\Tools\DbBatchTool;
use App\Mcp\Tools\DbDeleteTool;
use App\Mcp\Tools\DbGetTool;
use App\Mcp\Tools\DbListTool;
use App\Mcp\Tools\DbSchemaTool;
use App\Mcp\Tools\DbSetTool;
use App\Mcp\Tools\DbUpdateTool;
use App\Mcp\Tools\DeleteArtifactTool;
use App\Mcp\Tools\DeleteCollectionTool;
use App\Mcp\Tools\DeployArtifactTool;
use App\Mcp\Tools\EditArtifactTool;
use App\Mcp\Tools\GetArtifactTool;
use App\Mcp\Tools\GetConnectionTool;
use App\Mcp\Tools\GetGuidanceTool;
use App\Mcp\Tools\GetUsageTool;
use App\Mcp\Tools\HandoffClaimTool;
use App\Mcp\Tools\HandoffCompleteTool;
use App\Mcp\Tools\HandoffOpenTool;
use App\Mcp\Tools\HandoffReleaseTool;
use App\Mcp\Tools\HandoffRenewTool;
use App\Mcp\Tools\HandoffTakeoverTool;
use App\Mcp\Tools\ListArtifactCommentsTool;
use App\Mcp\Tools\ListArtifactsTool;
use App\Mcp\Tools\ListCollectionsTool;
use App\Mcp\Tools\ListEventsTool;
use App\Mcp\Tools\ListTemplatesTool;
use App\Mcp\Tools\PullTemplateTool;
use App\Mcp\Tools\ReadArtifactTool;
use App\Mcp\Tools\ReadPluginSettingsTool;
use App\Mcp\Tools\RecordOnboardingStepTool;
use App\Mcp\Tools\RemoveCollectionArtifactTool;
use App\Mcp\Tools\ResolveArtifactCommentTool;
use App\Mcp\Tools\ReviewCloseTool;
use App\Mcp\Tools\ReviewJoinTool;
use App\Mcp\Tools\ReviewStartTool;
use App\Mcp\Tools\ReviewStatusTool;
use App\Mcp\Tools\ReviewSubmitTool;
use App\Mcp\Tools\SearchArtifactMentionsTool;
use App\Mcp\Tools\SearchArtifactsTool;
use App\Mcp\Tools\SetAvatarTool;
use App\Mcp\Tools\SetPreferenceTool;
use App\Mcp\Tools\UpdatePluginSettingsTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('artfct')]
#[Version('1.3.1')]
#[Instructions(ArtifactGuidance::INSTRUCTIONS)]
final class ArtfctServer extends Server
{
    /**
     * Advertise only capabilities that this server actually implements.
     */
    protected array $capabilities = [
        self::CAPABILITY_RESOURCES => ['listChanged' => false],
        self::CAPABILITY_TOOLS => [
            'listChanged' => false,
        ],
    ];

    /**
     * One page holds the whole catalog: clients that ignore nextCursor would
     * otherwise silently lose the tools past the default 15.
     */
    public int $defaultPaginationLength = 50;

    protected array $tools = [
        DeployArtifactTool::class,
        EditArtifactTool::class,
        SearchArtifactsTool::class,
        GetConnectionTool::class,
        GetGuidanceTool::class,
        ListArtifactsTool::class,
        GetUsageTool::class,
        GetArtifactTool::class,
        ReadArtifactTool::class,
        ListArtifactCommentsTool::class,
        AddArtifactCommentTool::class,
        ResolveArtifactCommentTool::class,
        ListCollectionsTool::class,
        CreateCollectionTool::class,
        AddCollectionArtifactTool::class,
        RemoveCollectionArtifactTool::class,
        DeleteCollectionTool::class,
        DeleteArtifactTool::class,
        ListTemplatesTool::class,
        PullTemplateTool::class,
        SetAvatarTool::class,
        SetPreferenceTool::class,
        RecordOnboardingStepTool::class,
        BrowseLibraryTool::class,
        ReadPluginSettingsTool::class,
        UpdatePluginSettingsTool::class,
        SearchArtifactMentionsTool::class,
        ListEventsTool::class,
        ReviewStartTool::class,
        ReviewJoinTool::class,
        ReviewSubmitTool::class,
        ReviewStatusTool::class,
        ReviewCloseTool::class,
        // Released per team through the `artifact-db` feature; see DatabaseTool.
        DbSchemaTool::class,
        DbGetTool::class,
        DbListTool::class,
        DbSetTool::class,
        DbUpdateTool::class,
        DbDeleteTool::class,
        DbBatchTool::class,
        // Protected handoffs tools (RFC D2), gated on `artifact-db`.
        HandoffOpenTool::class,
        HandoffClaimTool::class,
        HandoffRenewTool::class,
        HandoffReleaseTool::class,
        HandoffCompleteTool::class,
        HandoffTakeoverTool::class,
    ];

    protected function boot(): void
    {
        $this->addMethod('tools/list', ListToolsWithAnnotationTitles::class);
        $this->addMethod('tools/call', ReviewNoticeCallTool::class);

        if (request()->is('mcp/chatgpt')) {
            $this->addMethod('tools/list', ChatGptListTools::class);
            $this->addMethod('tools/call', ChatGptCallTool::class);
        }
    }

    protected function detectUiCapability(): void
    {
        $this->capabilities['extensions'] = (object) [
            'io.modelcontextprotocol/ui' => ['mimeTypes' => ['text/html;profile=mcp-app']],
            'openai/mentions' => ['searchTool' => 'search_artifact_mentions'],
            'openai/settings' => ['readTool' => 'read_plugin_settings', 'updateTool' => 'update_plugin_settings'],
        ];
    }

    protected array $resources = [
        ArtifactCard::class,
        LibraryBrowser::class,
        ReviewCard::class,
    ];

    protected array $prompts = [
        //
    ];
}
