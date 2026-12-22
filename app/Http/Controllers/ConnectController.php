<?php

namespace App\Http\Controllers;

use App\Support\AiToolSetup;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The /connect hub and one page per connectable AI tool (spec 12's
 * programmatic surface, redesigned in RUB-502). Both read AiToolSetup, the
 * same source as the docs page and /llms-full.txt, so a setup step or the
 * setup prompt cannot drift between them.
 */
class ConnectController extends Controller
{
    public function index(): Response
    {
        $setup = AiToolSetup::forCurrentEnvironment();

        return Inertia::render('connect-index', [
            'meta' => [
                'title' => 'Agent setup: connect Claude, ChatGPT, Codex and Cursor to Artfct',
                'description' => 'Install the Artfct plugin or hosted MCP server in Claude Code, ChatGPT, Codex, Cursor, and Antigravity. One browser sign-in, no API keys.',
            ],
            'guides' => array_map($this->card(...), $setup->guides()),
            'prompt' => $setup->agentSetupPrompt(),
            'pluginRepoUrl' => $setup->pluginRepoUrl(),
        ]);
    }

    public function show(string $tool): Response
    {
        $setup = AiToolSetup::forCurrentEnvironment();
        $guides = collect($setup->guides());
        $guide = $guides->firstWhere('id', $tool);

        abort_if($guide === null, 404);

        $title = $guide['id'] === 'connect-other'
            ? 'Connect any other agent to Artfct'
            : "Connect {$guide['label']} to Artfct";

        $description = match (true) {
            $guide['id'] === 'connect-other' => "Install the Artfct plugin from {$setup->pluginRepo()} or connect any remote MCP client with browser OAuth to share and search your team's workspace.",
            str_starts_with($guide['method'], 'Plugin') => "Install the Artfct plugin in {$guide['label']} from {$setup->pluginRepo()} with one browser sign-in so it can publish to and search your team's workspace.",
            default => "Step-by-step guide to connect {$guide['label']} to Artfct ({$guide['method']}) with browser OAuth so it can search and publish to your team's workspace.",
        };

        return Inertia::render('connect-show', [
            'meta' => [
                'title' => $title,
                'description' => $description,
            ],
            'guide' => $guide,
            'mcpUrl' => $setup->mcpUrl(),
            'prompt' => $setup->agentSetupPrompt(),
            'reading' => $this->readingFor($guide),
            'related' => $guides
                ->reject(fn (array $candidate): bool => $candidate['id'] === $tool)
                ->map($this->card(...))
                ->values()
                ->all(),
            'troubleshooting' => $this->troubleshootingFor($setup, $guide['label']),
        ]);
    }

    /**
     * What the hub and the "Other agents" list need from a guide.
     *
     * @param  array<string, mixed>  $guide
     * @return array{id: string, label: string, kind: string, method: string, summary: string, maker: ?string, icon: ?string}
     */
    private function card(array $guide): array
    {
        return [
            'id' => $guide['id'],
            'label' => $guide['label'],
            'kind' => $guide['kind'],
            'method' => $guide['method'],
            'summary' => $guide['summary'],
            'maker' => $guide['maker'] ?? null,
            'icon' => $guide['icon'] ?? null,
        ];
    }

    /**
     * Tool-matched blog guides shown in <main> on each /connect/{tool} page.
     *
     * @param  array<string, mixed>  $guide
     * @return list<array{slug: string, title: string, summary: string}>
     */
    private function readingFor(array $guide): array
    {
        $catalog = [
            'share-claude-code-codex-output-with-team' => [
                'slug' => 'share-claude-code-codex-output-with-team',
                'title' => 'Share Claude Code or Codex output with your team',
                'summary' => 'When session exports are enough, and how to publish finished reports, specs and proofs on one team link.',
            ],
            'share-github-copilot-output-with-team' => [
                'slug' => 'share-github-copilot-output-with-team',
                'title' => 'Share GitHub Copilot output with your team',
                'summary' => 'Publish finished output from GitHub Copilot, VS Code and Antigravity so any teammate or agent can open it.',
            ],
            'artfct-plugin-v1-5' => [
                'slug' => 'artfct-plugin-v1-5',
                'title' => 'The Artfct plugin: when your AI tools share work',
                'summary' => 'How the Artfct plugin brings MCP Apps, the Librarian and 14 skills to Claude, Codex, Cursor, VS Code, Copilot and Antigravity.',
            ],
            'what-is-an-ai-artifact' => [
                'slug' => 'what-is-an-ai-artifact',
                'title' => 'What is an AI artifact? Definition and examples',
                'summary' => 'What counts as an AI artifact, how teams keep finished work findable, and how Artfct versions it.',
            ],
            'artfct-vs-your-ai-tools-own-sharing' => [
                'slug' => 'artfct-vs-your-ai-tools-own-sharing',
                'title' => 'Artfct vs your AI tool’s own sharing',
                'summary' => 'How cross-tool sharing in Artfct compares with vendor-specific sharing like Claude Artifacts and ChatGPT Sites.',
            ],
        ];

        $slugs = match (true) {
            in_array($guide['id'], ['connect-claude-code', 'connect-codex'], true) => [
                'share-claude-code-codex-output-with-team',
                'artfct-plugin-v1-5',
                'what-is-an-ai-artifact',
            ],
            in_array($guide['id'], ['connect-copilot', 'connect-vscode', 'connect-antigravity'], true) => [
                'share-github-copilot-output-with-team',
                'artfct-plugin-v1-5',
                'what-is-an-ai-artifact',
            ],
            $guide['id'] === 'connect-cursor' => [
                'artfct-plugin-v1-5',
                'what-is-an-ai-artifact',
            ],
            $guide['id'] === 'connect-claude' => [
                'artfct-plugin-v1-5',
                'artfct-vs-your-ai-tools-own-sharing',
                'what-is-an-ai-artifact',
            ],
            $guide['id'] === 'connect-chatgpt' => [
                'what-is-an-ai-artifact',
                'artfct-vs-your-ai-tools-own-sharing',
            ],
            str_starts_with($guide['method'], 'Plugin') => [
                'artfct-plugin-v1-5',
                'what-is-an-ai-artifact',
            ],
            default => [
                'what-is-an-ai-artifact',
            ],
        };

        return array_map(fn (string $slug): array => $catalog[$slug], $slugs);
    }

    /**
     * The troubleshooting entries, each narrowed to this tool's sentence when
     * the note names tools ("Codex: run ...").
     *
     * @return list<array{name: string, type: string, note: string}>
     */
    private function troubleshootingFor(AiToolSetup $setup, string $label): array
    {
        return array_map(function (array $item) use ($label): array {
            $mine = array_values(array_filter(
                preg_split('/(?<=\.)\s+/', $item['note']) ?: [],
                fn (string $sentence): bool => str_starts_with($sentence, "{$label}:"),
            ));

            return $mine === [] ? $item : [...$item, 'note' => implode(' ', $mine)];
        }, $setup->troubleshooting());
    }
}
